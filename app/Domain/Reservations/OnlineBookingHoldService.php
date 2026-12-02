<?php

declare(strict_types=1);

namespace App\Domain\Reservations;

use App\Models\Hotel;
use App\Services\PlatformHotelAccess;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Validation\ValidationException;

final class OnlineBookingHoldService
{
    public function __construct(private PublicBookingCatalogService $catalog, private OnlineBookingPolicyService $policies)
    {
    }

    public function create(string $slug, string $token, string $secret): array
    {
        abort_unless(config('booking.public_holds_enabled', false), 404);
        $hotel = $this->catalog->resolve($slug);
        $secretHash = hash('sha256', $secret);
        $tokenHash = hash('sha256', $token);

        return DB::transaction(function () use ($hotel, $slug, $token, $secretHash, $tokenHash): array {
            $hotel = PlatformHotelAccess::lock((int) $hotel->id);
            PlatformHotelAccess::requireNewBooking($hotel);
            abort_unless(config('booking.public_holds_enabled', false) && (int) $this->catalog->resolve($slug)->id === (int) $hotel->id, 404);
            $previous = DB::table('online_booking_holds')->where('hotel_id', $hotel->id)->where('checkout_secret_hash', $secretHash)->first();
            if ($previous !== null) {
                abort_unless(hash_equals($previous->quote_token_hash, $tokenHash), 409, 'Checkout key was already used for another quote.');
                return [...$this->present($previous), 'idempotentReplay' => true];
            }
            abort_if(DB::table('online_booking_holds')->where('hotel_id', $hotel->id)->where('quote_token_hash', $tokenHash)->exists(), 409, 'Quote has already been used. Request a new quote.');
            $original = $this->decode($token);
            abort_unless($original['purpose'] === 'public_quote' && $original['hotelId'] === (string) $hotel->id, 422, 'Quote is not valid for this checkout.');
            abort_unless($original['expiresAt'] > now()->getTimestamp(), 409, 'Quote expired. Request a new quote.');
            $input = array_intersect_key($original['quote'], array_flip(['roomTypeId', 'checkIn', 'checkOut', 'adults', 'children', 'paymentChoice', 'websitePromoCode']));
            DB::table('room_types')->where('hotel_id', $hotel->id)->where('id', $input['roomTypeId'])->lockForUpdate()->firstOrFail();
            // Recalculate inside the same hotel/type lock used for staff booking.
            // The quote service rechecks inventory, publication, current rate and tax.
            $fresh = $this->catalog->quote($hotel, $input, false);
            $recomputed = $this->decode($fresh['quoteToken']);
            abort_unless($this->comparable($original) === $this->comparable($recomputed), 409, 'Quote details changed. Request a new quote.');
            abort_unless($original['expiresAt'] > now()->getTimestamp(), 409, 'Quote expired. Request a new quote.');
            $policy = $this->policies->current($hotel);
            // A conservative pilot ceiling limits anonymous holds per property.
            abort_if(DB::table('online_booking_holds')->where('hotel_id', $hotel->id)->where('status', 'held')->where('expires_at', '>', now())->count() + WebsiteMultiRoomService::activeRooms((int) $hotel->id) >= 10, 429, 'Too many active online checkouts. Please retry later.');
            $id = (string) Str::uuid();
            DB::table('online_booking_holds')->insert([
                'id' => $id, 'hotel_id' => $hotel->id, 'room_type_id' => $input['roomTypeId'],
                'check_in' => $input['checkIn'], 'check_out' => $input['checkOut'],
                'status' => 'held', 'expires_at' => now()->addMinutes($policy['paymentHoldMinutes']),
                'checkout_secret_hash' => $secretHash, 'quote_token_hash' => $tokenHash,
                'quote_snapshot' => json_encode($original, JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            app(WebsitePromotionService::class)->reserve($hotel, $id, $original['quote']);
            $row = DB::table('online_booking_holds')->where('id', $id)->first();
            return [...$this->present($row), 'idempotentReplay' => false];
        }, 3);
    }

    private function decode(string $token): array
    {
        try {
            $data = json_decode(Crypt::decryptString($token), true, 512, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            throw ValidationException::withMessages(['quoteToken' => ['Invalid quote token.']]);
        }
        abort_unless(is_array($data) && ($data['version'] ?? null) === 1
            && is_string($data['purpose'] ?? null) && is_string($data['hotelId'] ?? null)
            && is_int($data['expiresAt'] ?? null) && is_array($data['quote'] ?? null), 422, 'Invalid quote token.');
        return $data;
    }

    private function comparable(array $data): array
    {
        unset($data['expiresAt'], $data['quote']['expiresAt']);
        return $data;
    }

    public function access(string $slug, string $id, string $secret, bool $release = false): array
    {
        // Existing holds can be cancelled even if public access is switched off.
        $hotelId = DB::table('hotel_public_profiles')->where('slug', $slug)->value('hotel_id');
        abort_unless($hotelId !== null, 404);
        $hash = hash('sha256', $secret);
        return DB::transaction(function () use ($hotelId, $id, $hash, $release): array {
            PlatformHotelAccess::lock((int) $hotelId);
            $row = DB::table('online_booking_holds')->where('hotel_id', $hotelId)->where('id', $id)->first();
            abort_unless($row !== null && hash_equals($row->checkout_secret_hash, $hash), 404);
            DB::table('room_types')->where('hotel_id', $hotelId)->where('id', $row->room_type_id)->lockForUpdate()->firstOrFail();
            $row = DB::table('online_booking_holds')->where('hotel_id', $hotelId)->where('id', $id)->lockForUpdate()->firstOrFail();
            if ($release && $row->status === 'held') {
                $status = $this->status($row) === 'expired' ? 'expired' : 'released';
                DB::table('online_booking_holds')->where('id', $id)->update(['status' => $status, 'updated_at' => now()]);
                $row->status = $status;
            }
            return $this->present($row);
        }, 3);
    }

    public function expire(): int
    {
        // Conditional update cannot overwrite released/converted records.
        $count = DB::table('online_booking_holds')->where('status', 'held')->where('expires_at', '<=', now())
            ->update(['status' => 'expired', 'updated_at' => now()]);
        // Terminal holds cannot convert, so discard their unverified contact data.
        foreach (['expired', 'released'] as $status) {
            DB::table('online_booking_requests')->where('status', 'pending')
                ->whereIn('hold_id', DB::table('online_booking_holds')->where('status', $status)->select('id'))
                ->update(['status' => $status, 'guest_payload' => null, 'updated_at' => now()]);
        }
        return $count;
    }

    private function status(object $row): string
    {
        return $row->status === 'held' && \Carbon\CarbonImmutable::parse($row->expires_at, config('app.timezone', 'UTC'))->lessThanOrEqualTo(now())
            ? 'expired' : $row->status;
    }

    private function present(object $row): array
    {
        $status = $this->status($row);
        return ['id' => $row->id, 'roomTypeId' => (string) $row->room_type_id, 'checkIn' => $row->check_in,
            'checkOut' => $row->check_out, 'status' => $status,
            'expiresAt' => \Carbon\CarbonImmutable::parse($row->expires_at, config('app.timezone', 'UTC'))->toIso8601String(),
            'inventoryHeld' => $status === 'held', 'bookingEnabled' => false];
    }

    public function list(Hotel $hotel): array
    {
        return DB::table('online_booking_holds')->where('hotel_id', $hotel->id)->orderByDesc('created_at')->orderByDesc('id')->limit(100)->get()
            ->map(fn ($row) => $this->present($row))->all();
    }
}
