<?php

declare(strict_types=1);

namespace App\Domain\Reservations;

use App\Models\Hotel;
use App\Services\Finance\BookingTaxChargeActivation;
use App\Services\Finance\GatewayReceiptPostingService;
use App\Services\PlatformHotelAccess;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class PublicReservationService
{
    public function __construct(private PublicBookingCatalogService $catalog, private ReservationBookingService $bookings)
    {
    }

    private function lockHold(Hotel $hotel, string $id, ?string $secret = null): object
    {
        $hold = DB::table('online_booking_holds')->where('hotel_id', $hotel->id)->where('id', $id)->first();
        abort_unless($hold !== null && ($secret === null || hash_equals($hold->checkout_secret_hash, hash('sha256', $secret))), 404);
        DB::table('room_types')->where('hotel_id', $hotel->id)->where('id', $hold->room_type_id)->lockForUpdate()->firstOrFail();
        return DB::table('online_booking_holds')->where('hotel_id', $hotel->id)->where('id', $id)->lockForUpdate()->firstOrFail();
    }

    private function live(object $hold): bool
    {
        return $hold->status === 'held' && \Carbon\CarbonImmutable::parse($hold->expires_at, config('app.timezone', 'UTC'))->isFuture();
    }

    private function gate(Hotel $hotel): void
    {
        abort_unless(config('booking.public_reservations_enabled', false) && config('booking.public_holds_enabled', false), 404);
        $slug = DB::table('hotel_public_profiles')->where('hotel_id', $hotel->id)->value('slug');
        abort_unless(is_string($slug) && (int) $this->catalog->resolve($slug)->id === (int) $hotel->id, 404);
        PlatformHotelAccess::requireNewBooking($hotel);
    }

    private function snapshot(object $hold): array
    {
        $data = json_decode($hold->quote_snapshot, true, 512, JSON_THROW_ON_ERROR);
        abort_unless(($data['purpose'] ?? null) === 'public_quote' && ($data['hotelId'] ?? null) === (string) $hold->hotel_id
            && ($data['quote']['roomTypeId'] ?? null) === (string) $hold->room_type_id
            && ($data['quote']['checkIn'] ?? null) === $hold->check_in && ($data['quote']['checkOut'] ?? null) === $hold->check_out, 409, 'Invalid hold snapshot.');
        return $data;
    }

    private function paymentReceipt(Hotel $hotel, object $hold, array $snapshot): ?object
    {
        if ($snapshot['quote']['paymentChoice'] === 'hotel') {
            abort_unless($snapshot['quote']['advanceMinor'] === 0, 409, 'Unverified advance is not permitted.');
            return null;
        }
        abort_unless($snapshot['quote']['paymentChoice'] === 'online', 409, 'Unsupported payment option.');
        return app(GatewayReceiptPostingService::class)->lockVerifiedReceipt($hotel, $hold, $snapshot);
    }

    private function assertTaxReady(Hotel $hotel): void
    {
        $tax = app(BookingTaxChargeActivation::class);
        abort_unless(config('booking.dynamic_pricing_enabled', false) && $tax->requested((int) $hotel->id) && $tax->ready(), 409, 'Website tax-aware booking is not configured.');
    }

    private function actor(Hotel $hotel): int
    {
        foreach (explode(',', (string) config('booking.public_actor_map', '')) as $entry) {
            $parts = explode(':', trim($entry));
            if (count($parts) !== 2 || $parts[0] !== (string) $hotel->id || !ctype_digit($parts[1])) continue;
            $id = (int) $parts[1];
            if (DB::table('hotel_memberships')->join('users', 'users.id', '=', 'hotel_memberships.user_id')
                ->where('hotel_memberships.hotel_id', $hotel->id)->where('hotel_memberships.user_id', $id)
                ->where('hotel_memberships.role', 'admin')->where('hotel_memberships.is_active', true)
                ->where('users.is_active', true)->exists()) return $id;
        }
        abort(409, 'Automatic website confirmation actor is not configured.');
    }

    public function submit(string $slug, string $holdId, string $secret, array $guest): array
    {
        abort_unless(config('booking.public_reservations_enabled', false), 404);
        $hotel = $this->catalog->resolve($slug);
        $guest = ['firstName' => trim($guest['firstName']), 'lastName' => trim($guest['lastName']),
            'email' => mb_strtolower(trim($guest['email'])), 'phone' => trim($guest['phone'])];
        $fingerprint = hash_hmac('sha256', json_encode($guest, JSON_THROW_ON_ERROR), (string) config('app.key'));
        return DB::transaction(function () use ($hotel, $slug, $holdId, $secret, $guest, $fingerprint): array {
            $hotel = PlatformHotelAccess::lock((int) $hotel->id);
            $hold = $this->lockHold($hotel, $holdId, $secret);
            $existing = $this->request($hotel, $holdId);
            if ($existing !== null) {
                abort_unless(hash_equals($existing->guest_fingerprint, $fingerprint), 409, 'Checkout already submitted with different guest details.');
                return [...$this->present($existing, $hold), 'idempotentReplay' => true];
            }
            $this->gate($hotel);
            abort_unless((int) $this->catalog->resolve($slug)->id === (int) $hotel->id && $this->live($hold), 409, 'Hold expired or released.');
            $snapshot = $this->snapshot($hold);
            $this->assertTaxReady($hotel);
            $this->paymentReceipt($hotel, $hold, $snapshot);
            DB::table('online_booking_requests')->insert(['hold_id' => $holdId, 'hotel_id' => $hotel->id,
                'status' => 'pending', 'guest_fingerprint' => $fingerprint,
                'guest_payload' => Crypt::encryptString(json_encode($guest, JSON_THROW_ON_ERROR)), 'created_at' => now(), 'updated_at' => now()]);
            $row = $this->request($hotel, $holdId);
            if ($snapshot['quote']['confirmationMode'] === 'automatic') {
                return [...$this->convert($hotel, $hold, $row, $this->actor($hotel)), 'idempotentReplay' => false];
            }
            // Manual requests retain the original hold deadline. No guest or booking is created yet.
            return [...$this->present($row, $hold), 'idempotentReplay' => false];
        }, 3);
    }

    private function request(Hotel $hotel, string $id): ?object
    {
        return DB::table('online_booking_requests')->where('hotel_id', $hotel->id)->where('hold_id', $id)->first();
    }

    private function comparable(array $data): array
    {
        unset($data['expiresAt'], $data['quote']['expiresAt']);
        // Native JSON columns can reorder object keys (notably MySQL).
        // Preserve list order, scalar types and every value while ignoring object key order.
        return $this->canonicalQuote($data);
    }

    private function canonicalQuote(array $data): array
    {
        if (!array_is_list($data)) ksort($data,SORT_STRING);
        foreach ($data as $key=>$value) {
            if (is_array($value)) $data[$key]=$this->canonicalQuote($value);
        }
        return $data;
    }

    private function convert(Hotel $hotel, object $hold, object $row, int $actor): array
    {
        $this->gate($hotel);
        abort_unless($row->status === 'pending' && $this->live($hold), 409, 'Request is no longer confirmable.');
        $snapshot = $this->snapshot($hold);
        $this->assertTaxReady($hotel);
        $receipt = $this->paymentReceipt($hotel, $hold, $snapshot);
        // Remove only our own hold from consumption inside the same transaction.
        // Any error rolls back the status change and all guest, reservation and folio writes.
        DB::table('online_booking_holds')->where('id', $hold->id)->update(['status' => 'converting', 'updated_at' => now()]);
        $input = array_intersect_key($snapshot['quote'], array_flip(['roomTypeId', 'checkIn', 'checkOut', 'adults', 'children', 'paymentChoice', 'websitePromoCode']));
        $fresh = $this->catalog->quote($hotel, $input, false, $hold->id);
        $current = json_decode(Crypt::decryptString($fresh['quoteToken']), true, 512, JSON_THROW_ON_ERROR);
        abort_unless($this->comparable($snapshot) === $this->comparable($current), 409, 'Booking terms changed. Request a new quote.');
        abort_unless($this->live($hold), 409, 'Hold expired.');
        $guest = json_decode(Crypt::decryptString($row->guest_payload), true, 512, JSON_THROW_ON_ERROR);
        // Contact details are unverified. Never attach a public request to an existing
        // guest identity or overwrite its private information on email/phone alone.
        $guestId = $hotel->guests()->create(['first_name' => $guest['firstName'], 'last_name' => $guest['lastName'],
            'email' => $guest['email'], 'phone' => $guest['phone']])->id;
        $booking = $this->bookings->createFromWebsite($hotel, $actor, [
            'idempotencyKey' => 'website-'.$hold->id, 'guestId' => $guestId, 'roomTypeId' => $hold->room_type_id,
            'checkIn' => $hold->check_in, 'checkOut' => $hold->check_out, 'ratePlanId' => $snapshot['ratePlanId'],
            'dynamicQuoteToken' => $snapshot['dynamicQuoteToken'], 'taxReviewToken' => $snapshot['taxReviewToken'],
            ...(!isset($snapshot['quote']['websitePromoCode']) ? [] : ['websitePromoCode' => $snapshot['quote']['websitePromoCode'], 'websitePromotionHold' => $hold->id]),
            'paymentPlan' => ['advanceMinor' => $receipt === null ? 0 : (int) $receipt->gross_minor,
                'advanceTiming' => $receipt === null ? 'check_in' : 'after_booking', 'securityMinor' => $snapshot['quote']['securityDepositMinor']],
        ]);
        if ($receipt !== null) {
            app(GatewayReceiptPostingService::class)->postForBooking($hotel, $hold, $snapshot, $receipt, (int) $booking['id'], $actor);
        }
        abort_unless($this->live($hold), 409, 'Hold expired during confirmation.');
        DB::table('online_booking_holds')->where('id', $hold->id)->update(['status' => 'converted', 'updated_at' => now()]);
        DB::table('online_booking_requests')->where('hold_id', $hold->id)->update(['status' => 'confirmed',
            'reservation_record_id' => $booking['id'], 'resolved_by' => $actor, 'guest_payload' => null, 'updated_at' => now()]);
        $hold->status = 'converted';
        // Durable outbox in the same transaction; never send mail during conversion.
        app(GuestBookingLookupService::class)->bind($hotel,(int)$booking['id'],(int)$guestId,$hold->id,$guest['email']);
        app(GuestLifecycleEmailService::class)->bind($hotel,(int)$booking['id'],(int)$guestId,$guest['email']);
        app(GuestConfirmationEmailService::class)->enqueue($hotel,$hold,(int)$booking['id'],$guest['email'],$snapshot['quote']);
        return $this->present($this->request($hotel, $hold->id), $hold);
    }

    public function decide(Hotel $hotel, string $id, int $actor, bool $confirm): array
    {
        return DB::transaction(function () use ($hotel, $id, $actor, $confirm): array {
            $hotel = PlatformHotelAccess::lock((int) $hotel->id);
            $hold = $this->lockHold($hotel, $id);
            $row = $this->request($hotel, $id);
            abort_unless($row !== null, 404);
            if ($row->status === ($confirm ? 'confirmed' : 'rejected')) return $this->present($row, $hold);
            abort_unless($row->status === 'pending', 409, 'Request already resolved.');
            if ($confirm) return $this->convert($hotel, $hold, $row, $actor);
            if ($hold->status === 'held') {
                $hold->status = $this->live($hold) ? 'released' : 'expired';
                DB::table('online_booking_holds')->where('id', $id)->update(['status' => $hold->status, 'updated_at' => now()]);
            }
            app(GuestLifecycleEmailService::class)->rejected($hotel,$hold,$row);
            DB::table('online_booking_requests')->where('hold_id', $id)->update(['status' => 'rejected', 'resolved_by' => $actor, 'guest_payload' => null, 'updated_at' => now()]);
            return $this->present($this->request($hotel, $id), $hold);
        }, 3);
    }

    private function present(object $row, object $hold): array
    {
        $status = $row->status;
        if ($status === 'pending' && !$this->live($hold)) $status = $hold->status === 'released' ? 'released' : 'expired';
        $reference = $row->reservation_record_id === null ? null : DB::table('reservation_records')->where('hotel_id', $row->hotel_id)->where('id', $row->reservation_record_id)->value('reference');
        return ['holdId' => $hold->id, 'status' => $status, 'reference' => $reference,
            'checkIn' => $hold->check_in, 'checkOut' => $hold->check_out, 'roomTypeId' => (string) $hold->room_type_id,
            'expiresAt' => \Carbon\CarbonImmutable::parse($hold->expires_at, config('app.timezone', 'UTC'))->toIso8601String()];
    }

    public function status(string $slug, string $id, string $secret): array
    {
        $hotelId = DB::table('hotel_public_profiles')->where('slug', $slug)->value('hotel_id');
        abort_unless($hotelId !== null, 404);
        $hotel = Hotel::findOrFail($hotelId);
        $hold = DB::table('online_booking_holds')->where('hotel_id', $hotel->id)->where('id', $id)->first();
        abort_unless($hold !== null && hash_equals($hold->checkout_secret_hash, hash('sha256', $secret)), 404);
        $row = $this->request($hotel, $id);
        abort_unless($row !== null, 404);
        return $this->present($row, $hold);
    }

    public function list(Hotel $hotel): array
    {
        return DB::table('online_booking_requests')->where('hotel_id', $hotel->id)
            ->orderByRaw("CASE WHEN status = 'pending' AND hold_id IN (SELECT id FROM online_booking_holds WHERE hotel_id = ? AND status = 'held' AND expires_at > ?) THEN 0 ELSE 1 END",[$hotel->id,now()])->orderByDesc('created_at')->orderByDesc('hold_id')->limit(100)->get()->map(function ($row) use ($hotel): array {
                $hold = DB::table('online_booking_holds')->where('hotel_id', $hotel->id)->where('id', $row->hold_id)->firstOrFail();
                $result = $this->present($row, $hold);
                $guest = $result['status'] === 'pending' && $row->guest_payload !== null
                    ? json_decode(Crypt::decryptString($row->guest_payload), true, 512, JSON_THROW_ON_ERROR) : null;
                $quote = $this->snapshot($hold)['quote'];
                return [...$result, 'guest' => $guest, 'roomTotalMinor' => $quote['roomTotalMinor'], 'currency' => $quote['currency'],
                    'reservationId' => $row->reservation_record_id === null ? null : (string) $row->reservation_record_id];
            })->all();
    }
}
