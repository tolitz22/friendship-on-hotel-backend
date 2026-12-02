<?php

declare(strict_types=1);

namespace App\Domain\Reservations;

use App\Models\Hotel;
use App\Services\PlatformHotelAccess;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class OnlineBookingPaymentService
{
    public function __construct(private PublicBookingCatalogService $catalog) {}

    private function configuredHotel(): int
    {
        $key = config('online_payments.secret_key');
        $id = filter_var(config('online_payments.hotel_id'), FILTER_VALIDATE_INT);
        abort_unless(config('online_payments.sandbox_enabled', false) && $id && $id > 0
            && is_string($key) && str_starts_with($key, 'sk_test_')
            && config('paymongo_sandbox.enabled', false) && (int) config('paymongo_sandbox.hotel_id') === $id,
            503, 'Website payment sandbox is not configured.');
        return $id;
    }

    private function client()
    {
        $this->configuredHotel();
        return Http::baseUrl('https://api.paymongo.com')->withBasicAuth((string) config('online_payments.secret_key'), '')
            ->acceptJson()->asJson()->connectTimeout(4)->timeout(12)->withOptions(['allow_redirects' => false]);
    }

    private function hold(Hotel $hotel, string $id, string $secret): object
    {
        $row = DB::table('online_booking_holds')->where('hotel_id', $hotel->id)->where('id', $id)->first();
        abort_unless($row !== null && hash_equals($row->checkout_secret_hash, hash('sha256', $secret)), 404);
        return $row;
    }

    private function live(object $hold): bool
    {
        return $hold->status === 'held' && \Carbon\CarbonImmutable::parse($hold->expires_at, config('app.timezone', 'UTC'))->isFuture();
    }

    private function row(int $hotelId, string $id): ?object
    {
        return DB::table('online_booking_payments')->where('hotel_id', $hotelId)->where('hold_id', $id)->first();
    }

    public function create(string $slug, string $id, string $secret): array
    {
        abort_unless(config('online_payments.sandbox_enabled', false), 404);
        $hotel = $this->catalog->resolve($slug);
        abort_unless((int) $hotel->id === $this->configuredHotel() && config('booking.public_holds_enabled', false), 404);
        $return = config('online_payments.return_url');
        abort_unless(is_string($return) && filter_var($return, FILTER_VALIDATE_URL) && parse_url($return, PHP_URL_SCHEME) === 'https'
            && parse_url($return, PHP_URL_USER) === null && parse_url($return, PHP_URL_PASS) === null, 503, 'Sandbox return URL is not configured.');
        $methods = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) config('online_payments.methods'))))));
        abort_unless($methods !== [] && array_diff($methods, ['gcash', 'paymaya', 'card', 'qrph']) === [], 503, 'Invalid sandbox payment methods.');
        $result = DB::transaction(function () use ($hotel, $slug, $id, $secret): array {
            $hotel = PlatformHotelAccess::lock((int) $hotel->id);
            abort_unless((int) $this->catalog->resolve($slug)->id === (int) $hotel->id, 404);
            $hold = $this->hold($hotel, $id, $secret);
            DB::table('room_types')->where('hotel_id', $hotel->id)->where('id', $hold->room_type_id)->lockForUpdate()->firstOrFail();
            $hold = DB::table('online_booking_holds')->where('hotel_id', $hotel->id)->where('id', $id)->lockForUpdate()->firstOrFail();
            abort_if(DB::table('online_booking_live_sessions')->where('hold_id', $id)->exists(), 409, 'Checkout is assigned to the live gateway.');
            $previous = $this->row((int) $hotel->id, $id);
            if ($previous !== null) return [$previous, false, $hold];
            abort_unless($this->live($hold), 409, 'Hold expired or released.');
            $snapshot = json_decode($hold->quote_snapshot, true, 512, JSON_THROW_ON_ERROR);
            $quote = $snapshot['quote'];
            abort_unless($snapshot['purpose'] === 'public_quote' && $snapshot['hotelId'] === (string) $hotel->id
                && $quote['paymentChoice'] === 'online' && $quote['currency'] === 'PHP' && is_int($quote['advanceMinor'])
                && $quote['advanceMinor'] > 0 && $quote['advanceMinor'] <= 100000000, 422, 'A positive PHP online advance is required.');
            // Commit the attempt before contacting the provider. Ambiguous network
            // failures never create a second payable session for the same hold.
            DB::table('online_booking_payments')->insert([
                'hold_id' => $id, 'hotel_id' => $hotel->id, 'amount_minor' => $quote['advanceMinor'],
                'currency' => 'PHP', 'reference' => 'PMS-TEST-'.$id, 'status' => 'creating',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            return [$this->row((int) $hotel->id, $id), true, $hold];
        }, 3);
        [$payment, $created, $hold] = $result;
        if (! $created) return $this->present($payment, $hold, true);
        try {
            $response = $this->client()->post('/v2/checkout_sessions', ['data' => ['attributes' => [
                'line_items' => [['name' => 'Hotel booking advance (TEST)', 'amount' => (int) $payment->amount_minor, 'currency' => 'PHP', 'quantity' => 1]],
                'payment_method_types' => $methods, 'reference_number' => $payment->reference,
                'description' => 'PMS sandbox advance payment', 'success_url' => $return, 'cancel_url' => $return,
                'send_email_receipt' => false, 'show_description' => true, 'show_line_items' => true,
            ] ]])->throw()->json('data');
            $session = $response['id'] ?? null;
            $url = $response['attributes']['checkout_url'] ?? null;
            if (!is_string($session) || !preg_match('/^cs_[A-Za-z0-9]+$/D', $session)) throw new \RuntimeException('Invalid session ID.');
            // Preserve a valid provider identity even if the hosted URL is malformed.
            DB::transaction(function () use ($hotel,$id,$session): void {
                PlatformHotelAccess::lock((int)$hotel->id);
                $current=DB::table('online_booking_payments')->where('hold_id',$id)->where('status','creating')->lockForUpdate()->first();
                abort_unless($current!==null && GatewayProviderIdentity::claim('session',$session,'single_test',$id,(int)$hotel->id),409,'Provider session already claimed.');
                DB::table('online_booking_payments')->where('hold_id',$id)->update(['provider_session_id'=>$session,'updated_at'=>now()]);
            },3);
            if (!is_string($url) || parse_url($url, PHP_URL_SCHEME) !== 'https' || parse_url($url, PHP_URL_HOST) !== 'checkout.paymongo.com'
                || parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null
                || ($response['attributes']['livemode'] ?? false) !== false) throw new \RuntimeException('Unexpected checkout response.');
            DB::table('online_booking_payments')->where('hold_id', $id)->where('status', 'creating')->update([
                'status' => 'active', 'checkout_url_encrypted' => Crypt::encryptString($url), 'updated_at' => now(),
            ]);
        } catch (\Throwable) {
            DB::table('online_booking_payments')->where('hold_id', $id)->where('status', 'creating')->update([
                'status' => 'creation_unknown', 'exception_code' => 'provider_creation_requires_review', 'updated_at' => now(),
            ]);
            Log::warning('Sandbox checkout creation needs reconciliation.', ['hold_id' => $id]);
        }
        $hold = $this->hold($hotel, $id, $secret);
        return $this->present($this->row((int) $hotel->id, $id), $hold, true);
    }

    public function status(string $slug, string $id, string $secret): array
    {
        $hotelId = DB::table('hotel_public_profiles')->where('slug', $slug)->value('hotel_id');
        abort_unless($hotelId !== null, 404);
        $hotel = Hotel::findOrFail($hotelId);
        $hold = $this->hold($hotel, $id, $secret);
        $row = $this->row((int) $hotelId, $id);
        abort_unless($row !== null, 404);
        return $this->present($row, $hold, true);
    }

    public function observeEvent(int $eventId): void
    {
        if (!config('online_payments.sandbox_enabled', false)) return;
        $event = DB::table('paymongo_sandbox_events')->where('id', $eventId)->first();
        if ($event === null || $event->event_type !== 'checkout_session.payment.paid' || !$event->resource_id) return;
        $row = DB::table('online_booking_payments')->where('hotel_id', $event->hotel_id)->where('provider_session_id', $event->resource_id)->first();
        if ($row === null) return; // No reference-only mapping of unknown sessions.
        try {
            $this->reconcile((int) $row->hotel_id, $row->hold_id);
        } catch (\Throwable) {
            // Event already durably recorded. The scheduled reconciliation retries.
            Log::warning('Sandbox payment event requires reconciliation.', ['hold_id' => $row->hold_id]);
        }
    }

    public function reconcile(int $hotelId, string $id): array
    {
        abort_unless($hotelId === $this->configuredHotel(), 404);
        $row = $this->row($hotelId, $id);
        abort_unless($row !== null, 404);
        $hold = DB::table('online_booking_holds')->where('hotel_id', $hotelId)->where('id', $id)->firstOrFail();
        if ($row->provider_session_id === null || in_array($row->status, ['test_paid', 'late_test_payment', 'expired', 'mismatch'], true)) return $this->present($row, $hold);
        $session = $row->provider_session_id;
        abort_unless(preg_match('/^cs_[A-Za-z0-9]+$/D', $session), 409, 'Invalid provider session.');
        try {
            $resource = $this->client()->get('/v1/checkout_sessions/'.$session)->throw()->json('data');
            $attrs = $resource['attributes'] ?? [];
            $paid = array_values(array_filter($attrs['payments'] ?? [], fn ($p) => ($p['attributes']['status'] ?? null) === 'paid'));
            if (($resource['id'] ?? null) !== $session || ($attrs['livemode'] ?? false) !== false || ($attrs['reference_number'] ?? null) !== $row->reference) {
                $values = ['status' => 'mismatch', 'exception_code' => 'session_identity_mismatch'];
            } elseif (count($paid) > 0) {
                $p = $paid[0]; $a = $p['attributes']; $pid = $p['id'] ?? null;
                if (count($paid) !== 1 || !is_string($pid) || !preg_match('/^pay_[A-Za-z0-9]+$/D', $pid)
                    || ($a['livemode'] ?? null) !== false || ($a['currency'] ?? null) !== $row->currency
                    || ($a['amount'] ?? null) !== (int) $row->amount_minor) {
                    $values = ['status' => 'mismatch', 'exception_code' => 'payment_identity_or_amount_mismatch'];
                } else {
                    $values = ['status' => 'test_paid', 'provider_payment_id' => $pid, 'observed_paid_at' => now(),
                        'provider_fee_minor' => is_int($a['fee'] ?? null) && $a['fee'] >= 0 ? $a['fee'] : null,
                        'provider_net_minor' => is_int($a['net_amount'] ?? null) && $a['net_amount'] >= 0 ? $a['net_amount'] : null,
                        'exception_code' => 'sandbox_no_financial_posting'];
                }
            } elseif (($attrs['status'] ?? null) === 'expired') {
                $values = ['status' => 'expired', 'exception_code' => null];
            } elseif (!$this->live($hold)) {
                $expired = $this->client()->post('/v1/checkout_sessions/'.$session.'/expire');
                $a = $expired->json('data.attributes');
                $values = $expired->successful() && $expired->json('data.id') === $session && ($a['status'] ?? null) === 'expired'
                    ? ['status' => 'expired', 'exception_code' => null]
                    : ['status' => 'expiry_pending', 'exception_code' => 'provider_expiry_not_confirmed'];
            } else {
                $values = ['status' => $row->status === 'creation_unknown' ? 'creation_unknown' : 'active', 'exception_code' => $row->exception_code];
            }
        } catch (\Throwable) {
            DB::table('online_booking_payments')->where('hold_id', $id)->update(['last_checked_at' => now()]);
            throw new HttpException(503, 'PayMongo reconciliation temporarily unavailable.');
        }
        return DB::transaction(function () use ($hotelId, $id, $values): array {
            PlatformHotelAccess::lock($hotelId);
            $hold = DB::table('online_booking_holds')->where('hotel_id', $hotelId)->where('id', $id)->lockForUpdate()->firstOrFail();
            $current = DB::table('online_booking_payments')->where('hotel_id', $hotelId)->where('hold_id', $id)->lockForUpdate()->firstOrFail();
            if (in_array($current->status, ['test_paid', 'late_test_payment', 'expired', 'mismatch'], true)) return $this->present($current, $hold);
            if ($values['status'] === 'test_paid' && !$this->live($hold)) {
                $values['status'] = 'late_test_payment';
                $values['exception_code'] = 'paid_after_hold_unavailable';
            }
            if (isset($values['provider_payment_id']) && (DB::table('online_booking_payments')->where('provider_payment_id', $values['provider_payment_id'])->where('hold_id', '!=', $id)->exists()
                || DB::table('multi_room_gateway_receipts')->where('provider_payment_id',$values['provider_payment_id'])->exists()
                || DB::table('multi_room_gateway_attempts')->where('provider_session_id',$current->provider_session_id)->exists()
                || !GatewayProviderIdentity::claim('session',$current->provider_session_id,'single_test',$id,$hotelId)
                || !GatewayProviderIdentity::claim('payment',$values['provider_payment_id'],'single_test',$id,$hotelId))) {
                $values = ['status' => 'mismatch', 'exception_code' => 'duplicate_provider_payment'];
            }
            if (in_array($values['status'], ['test_paid', 'late_test_payment', 'expired', 'mismatch'], true)) $values['checkout_url_encrypted'] = null;
            DB::table('online_booking_payments')->where('hold_id', $id)->update([...$values, 'last_checked_at' => now(), 'updated_at' => now()]);
            return $this->present($this->row($hotelId, $id), $hold);
        }, 3);
    }

    public function sweep(): int
    {
        if (!config('online_payments.sandbox_enabled', false)) return 0;
        $hotelId = $this->configuredHotel();
        // A terminated process must not leave creation attempts hidden forever.
        DB::table('online_booking_payments')->where('hotel_id', $hotelId)->where('status', 'creating')
            ->where('updated_at', '<', now()->subMinutes(2))->update(['status' => 'creation_unknown',
                'exception_code' => 'provider_creation_requires_review', 'updated_at' => now()]);
        $rows = DB::table('online_booking_payments')->where('hotel_id', $hotelId)
            ->whereNotNull('provider_session_id')->whereIn('status', ['active', 'creation_unknown', 'expiry_pending'])
            ->orderByRaw('CASE WHEN last_checked_at IS NULL THEN 0 ELSE 1 END')->orderBy('last_checked_at')->limit(20)->get(['hold_id']);
        $count = 0;
        foreach ($rows as $row) {
            try { $this->reconcile($hotelId, $row->hold_id); $count++; }
            catch (\Throwable) { Log::warning('Sandbox payment reconciliation needs retry.', ['hold_id' => $row->hold_id]); }
        }
        return $count;
    }

    public function index(Hotel $hotel): array
    {
        return DB::table('online_booking_payments')->where('hotel_id', $hotel->id)->orderByDesc('created_at')->limit(100)->get()
            ->map(fn ($row) => $this->present($row, DB::table('online_booking_holds')->where('id', $row->hold_id)->where('hotel_id', $hotel->id)->firstOrFail()))->all();
    }

    private function present(object $row, object $hold, bool $guest = false): array
    {
        $result = ['holdId' => $row->hold_id, 'reference' => $row->reference, 'status' => $row->status,
            'amountMinor' => (int) $row->amount_minor, 'currency' => $row->currency, 'mode' => 'test',
            'holdActive' => $this->live($hold), 'exceptionCode' => $row->exception_code,
            'gatewayVerified' => in_array($row->status, ['test_paid', 'late_test_payment'], true),
            'bookingConfirmed' => false, 'ledgerPosted' => false];
        if (!$guest) {
            $result['providerSessionId'] = $row->provider_session_id;
            $result['providerPaymentId'] = $row->provider_payment_id;
            $result['feeMinor'] = $row->provider_fee_minor === null ? null : (int) $row->provider_fee_minor;
            $result['netMinor'] = $row->provider_net_minor === null ? null : (int) $row->provider_net_minor;
        } else {
            $result['checkoutUrl'] = $row->status === 'active' && $this->live($hold) && config('online_payments.sandbox_enabled', false) && $row->checkout_url_encrypted !== null
                ? Crypt::decryptString($row->checkout_url_encrypted) : null;
        }
        return $result;
    }
}
