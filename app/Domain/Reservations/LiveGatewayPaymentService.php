<?php
declare(strict_types=1);
namespace App\Domain\Reservations;

use App\Models\Hotel;
use App\Services\Finance\GatewayAccountingPlan;
use App\Services\PlatformHotelAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

final class LiveGatewayPaymentService
{
    public function __construct(private PublicBookingCatalogService $catalog, private LiveGatewayMerchant $merchants) {}

    private function client(array $merchant)
    {
        return Http::baseUrl('https://api.paymongo.com')->withBasicAuth($merchant['secretKey'], '')
            ->acceptJson()->asJson()->connectTimeout(4)->timeout(12)->withOptions(['allow_redirects' => false]);
    }

    private function active(object $hold): bool
    {
        return $hold->status === 'held' && CarbonImmutable::parse($hold->expires_at, config('app.timezone', 'UTC'))->isFuture();
    }

    private function hold(Hotel $hotel, string $id, ?string $secret = null): object
    {
        $hold = DB::table('online_booking_holds')->where('hotel_id', $hotel->id)->where('id', $id)->first();
        abort_unless($hold !== null && ($secret === null || hash_equals($hold->checkout_secret_hash, hash('sha256', $secret))), 404);
        return $hold;
    }

    private function row(Hotel $hotel, string $id): ?object
    {
        return DB::table('online_booking_live_sessions')->where('hotel_id', $hotel->id)->where('hold_id', $id)->first();
    }

    public function create(string $slug, string $id, string $secret): array
    {
        abort_unless(config('online_payments.live_checkout_enabled', false) && config('online_payments.live_retrieval_enabled', false)
            && config('online_payments.live_conversion_enabled', false) && config('booking.public_holds_enabled', false)
            && config('booking.public_reservations_enabled', false) && config('financial_accounting.enable_verified_settlement', false), 404);
        $hotel = $this->catalog->resolve($slug);
        abort_unless(\App\Services\Finance\OnlinePaymentReleaseReadiness::authorized($hotel, 'checkout'),404);
        $merchant = $this->merchants->forHotel($hotel);
        [$session, $created] = DB::transaction(function () use ($hotel, $slug, $id, $secret, $merchant): array {
            $hotel = PlatformHotelAccess::lock((int) $hotel->id);
            PlatformHotelAccess::requireNewBooking($hotel);
            abort_unless(\App\Services\Finance\OnlinePaymentReleaseReadiness::authorized($hotel, 'checkout'),404);
            abort_unless((int) $this->catalog->resolve($slug)->id === (int) $hotel->id, 404);
            $hold = $this->hold($hotel, $id, $secret);
            DB::table('room_types')->where('hotel_id', $hotel->id)->where('id', $hold->room_type_id)->lockForUpdate()->firstOrFail();
            $hold = DB::table('online_booking_holds')->where('hotel_id', $hotel->id)->where('id', $id)->lockForUpdate()->firstOrFail();
            abort_if(DB::table('online_booking_payments')->where('hold_id', $id)->exists(), 409, 'Checkout is assigned to sandbox.');
            $previous = $this->row($hotel, $id);
            if ($previous !== null) return [$previous, false];
            abort_unless($this->active($hold), 409, 'Inventory hold expired.');
            $snapshot = json_decode($hold->quote_snapshot, true, 512, JSON_THROW_ON_ERROR);
            $quote = $snapshot['quote'];
            abort_unless($snapshot['purpose'] === 'public_quote' && $snapshot['hotelId'] === (string) $hotel->id
                && $quote['paymentChoice'] === 'online' && $quote['currency'] === 'PHP'
                && is_int($quote['advanceMinor']) && $quote['advanceMinor'] >= 100
                && $quote['advanceMinor'] <= 100000000 && $quote['advanceMinor'] <= $quote['roomTotalMinor'], 422, 'Invalid online advance.');
            // Do not open a live checkout if the booking/tax/accounting prerequisites are absent.
            $tax = app(\App\Services\Finance\BookingTaxChargeActivation::class);
            abort_unless(config('booking.dynamic_pricing_enabled', false) && $tax->requested((int) $hotel->id) && $tax->ready(), 409, 'Tax-aware booking unavailable.');
            $clock = DB::table('financial_business_clocks')->where('hotel_id', $hotel->id)->lockForUpdate()->first();
            $today = now($hotel->timezone ?: 'Asia/Manila')->toDateString();
            abort_unless($clock !== null && $clock->status === 'open' && $clock->business_date === $today
                && !DB::table('financial_day_closes')->where('hotel_id', $hotel->id)->where('business_date', $today)->exists()
                && DB::table('financial_accounting_periods')->where('hotel_id', $hotel->id)->where('status', 'open')
                    ->whereDate('starts_on', '<=', $today)->whereDate('ends_on', '>=', $today)->count() === 1, 409, 'Financial date or period unavailable.');
            DB::table('online_booking_live_sessions')->insert(['hold_id' => $id, 'hotel_id' => $hotel->id,
                'merchant_id' => $merchant['merchantId'], 'credential_fingerprint' => $merchant['fingerprint'],
                'reference' => 'PMS-LIVE-'.$id, 'amount_minor' => $quote['advanceMinor'], 'status' => 'creating',
                'created_at' => now(), 'updated_at' => now()]);
            return [$this->row($hotel, $id), true];
        }, 3);
        if ($created) {
            // No retries for an ambiguous creation attempt; the durable row prevents duplicate charges.
            try {
                $data = $this->client($merchant)->post('/v2/checkout_sessions', ['data' => ['attributes' => [
                    'line_items' => [['name' => 'Hotel booking advance', 'amount' => (int) $session->amount_minor, 'currency' => 'PHP', 'quantity' => 1]],
                    'reference_number' => $session->reference, 'payment_method_types' => $merchant['methods'],
                    'success_url' => $merchant['returnUrl'], 'cancel_url' => $merchant['returnUrl'],
                    'pass_on_fees' => false, 'send_email_receipt' => false,
                ]]] )->throw()->json('data');
                $providerId = $data['id'] ?? null;
                $attrs = $data['attributes'] ?? [];
                if (!is_string($providerId) || !preg_match('/^cs_[A-Za-z0-9]+$/D', $providerId)) throw new \RuntimeException('Invalid provider session.');
                DB::transaction(function () use ($hotel,$id,$providerId): void {
                    PlatformHotelAccess::lock((int)$hotel->id);
                    $current=DB::table('online_booking_live_sessions')->where('hold_id',$id)->where('status','creating')->lockForUpdate()->first();
                    abort_unless($current!==null && GatewayProviderIdentity::claim('session',$providerId,'single_live',$id,(int)$hotel->id),409,'Provider session already claimed.');
                    DB::table('online_booking_live_sessions')->where('hold_id',$id)->update(['provider_session_id'=>$providerId,'updated_at'=>now()]);
                },3);
                $url = $attrs['checkout_url'] ?? null;
                if (($attrs['livemode'] ?? null) !== true || ($attrs['reference_number'] ?? null) !== $session->reference
                    || !is_string($url) || parse_url($url, PHP_URL_SCHEME) !== 'https' || parse_url($url, PHP_URL_HOST) !== 'checkout.paymongo.com'
                    || parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_PASS) !== null) throw new \RuntimeException('Invalid checkout response.');
                DB::table('online_booking_live_sessions')->where('hold_id', $id)->where('status', 'creating')->update([
                    'status' => 'active', 'checkout_url_encrypted' => Crypt::encryptString($url), 'updated_at' => now()]);
            } catch (\Throwable) {
                DB::table('online_booking_live_sessions')->where('hold_id', $id)->where('status', 'creating')->update([
                    'status' => 'creation_unknown', 'exception_code' => 'provider_creation_requires_review', 'updated_at' => now()]);
                Log::warning('Live checkout creation requires review.', ['hold_id' => $id]);
            }
        }
        return $this->present($hotel, $this->row($hotel, $id), $this->hold($hotel, $id, $secret), true);
    }

    public function status(string $slug, string $id, string $secret): array
    {
        $hotelId = DB::table('hotel_public_profiles')->where('slug', $slug)->value('hotel_id');
        abort_unless($hotelId !== null, 404);
        $hotel = Hotel::findOrFail($hotelId);
        $hold = $this->hold($hotel, $id, $secret);
        $row = $this->row($hotel, $id);
        abort_unless($row !== null, 404);
        return $this->present($hotel, $row, $hold, true);
    }

    /** Provider responses alone never confirm reservations. */
    public function reconcile(Hotel $hotel, string $id, bool $paidNotification = false): array
    {
        abort_unless(config('online_payments.live_retrieval_enabled', false), 409, 'Live retrieval is disabled.');
        $merchant = $this->merchants->forHotel($hotel);
        $row = $this->row($hotel, $id);
        abort_unless($row !== null, 404);
        $hold = $this->hold($hotel, $id);
        abort_unless($row->merchant_id === $merchant['merchantId'] && hash_equals($row->credential_fingerprint, $merchant['fingerprint']), 409, 'Merchant credentials changed; reconcile through finance.');
        if ($row->provider_session_id === null || in_array($row->status, ['verified','late_payment','mismatch'], true) || ($row->status === 'expired' && !$paidNotification)) return $this->present($hotel, $row, $hold);
        $session = $row->provider_session_id;
        abort_unless(preg_match('/^cs_[A-Za-z0-9]+$/D', $session), 409);
        try {
            $data = $this->client($merchant)->get('/v1/checkout_sessions/'.$session)->throw()->json('data');
            $a = $data['attributes'] ?? [];
            $payments = $a['payments'] ?? null;
            if (($data['id'] ?? null) !== $session || ($a['livemode'] ?? null) !== true || ($a['reference_number'] ?? null) !== $row->reference || !is_array($payments)) {
                $outcome = ['status' => 'mismatch', 'exception_code' => 'provider_session_mismatch'];
                $evidence = null;
            } else {
                $paid = array_values(array_filter($payments, fn ($p) => ($p['attributes']['status'] ?? null) === 'paid'));
                $evidence = null;
                if (count($paid) > 0) {
                    try {
                        if (count($paid) !== 1) throw new \InvalidArgumentException('Multiple paid records.');
                        $p = $paid[0]; $v = $p['attributes']; $pid = $p['id'] ?? null;
                        if (!is_string($pid) || !preg_match('/^pay_[A-Za-z0-9]+$/D', $pid)
                            || ($v['livemode'] ?? null) !== true || ($v['currency'] ?? null) !== 'PHP'
                            || ($v['amount'] ?? null) !== (int) $row->amount_minor || !is_int($v['fee'] ?? null)
                            || !is_int($v['net_amount'] ?? null) || !is_int($v['paid_at'] ?? null) || $v['paid_at'] <= 0
                            || $v['paid_at'] > now()->timestamp) throw new \InvalidArgumentException('Invalid paid evidence.');
                        GatewayAccountingPlan::validate($v['amount'], $v['fee'], $v['net_amount']);
                        $evidence = ['provider_payment_id' => $pid, 'gross_minor' => $v['amount'], 'fee_minor' => $v['fee'],
                            'net_minor' => $v['net_amount'], 'provider_paid_at' => CarbonImmutable::createFromTimestamp($v['paid_at'], config('app.timezone','UTC'))];
                        $evidence['evidence_sha256'] = hash('sha256', json_encode([$row->merchant_id,$session,$pid,$v['amount'],$v['fee'],$v['net_amount'],$v['paid_at']], JSON_THROW_ON_ERROR));
                        $outcome = ['status' => 'verified', 'exception_code' => null];
                    } catch (\InvalidArgumentException) {
                        $outcome = ['status' => 'mismatch', 'exception_code' => 'provider_payment_mismatch'];
                    }
                } elseif ($row->status === 'expired' || ($a['status'] ?? null) === 'expired') {
                    $outcome = ['status' => 'expired', 'exception_code' => null];
                } elseif (!$this->active($hold)) {
                    $expired = $this->client($merchant)->post('/v1/checkout_sessions/'.$session.'/expire');
                    // A 400 can indicate a pending or paid payment; retry retrieval, never assume expired.
                    $outcome = $expired->successful() && $expired->json('data.id') === $session && $expired->json('data.attributes.status') === 'expired'
                        ? ['status' => 'expired', 'exception_code' => null] : ['status' => 'expiry_pending', 'exception_code' => 'provider_expiry_unconfirmed'];
                } else {
                    $outcome = ['status' => $row->status === 'creation_unknown' ? 'creation_unknown' : 'active', 'exception_code' => $row->exception_code];
                }
            }
        } catch (\Throwable) {
            DB::table('online_booking_live_sessions')->where('hold_id', $id)->update(['last_checked_at' => now()]);
            abort(503, 'Provider reconciliation temporarily unavailable.');
        }
        return DB::transaction(function () use ($hotel, $id, $session, $merchant, $outcome, $evidence, $paidNotification): array {
            $hotel = PlatformHotelAccess::lock((int) $hotel->id);
            $hold = DB::table('online_booking_holds')->where('hotel_id', $hotel->id)->where('id', $id)->lockForUpdate()->firstOrFail();
            $current = DB::table('online_booking_live_sessions')->where('hotel_id', $hotel->id)->where('hold_id', $id)->lockForUpdate()->firstOrFail();
            abort_unless($current->provider_session_id === $session && $current->merchant_id === $merchant['merchantId']
                && hash_equals($current->credential_fingerprint, $merchant['fingerprint']), 409);
            if (in_array($current->status, ['verified','late_payment','mismatch'], true)) return $this->present($hotel, $current, $hold);
            if ($current->status === 'expired' && (!$paidNotification || $evidence === null)) {
                DB::table('online_booking_live_sessions')->where('hold_id',$id)->update(['last_checked_at'=>now()]);
                return $this->present($hotel, $current, $hold);
            }
            if ($evidence !== null) {
                $duplicate = DB::table('online_booking_live_receipts')->where('provider_payment_id', $evidence['provider_payment_id'])->exists()
                    || DB::table('multi_room_gateway_receipts')->where('provider_payment_id',$evidence['provider_payment_id'])->exists()
                    || DB::table('multi_room_gateway_attempts')->where('provider_session_id',$session)->exists()
                    || DB::table('online_booking_payments')->where('hold_id', $id)->orWhere('provider_payment_id', $evidence['provider_payment_id'])
                        ->orWhere('provider_session_id', $session)->exists();
                if ($duplicate || !GatewayProviderIdentity::claim('session',$session,'single_live',$id,(int)$hotel->id)
                    || !GatewayProviderIdentity::claim('payment',$evidence['provider_payment_id'],'single_live',$id,(int)$hotel->id)) {
                    $outcome = ['status' => 'mismatch', 'exception_code' => 'duplicate_or_sandbox_evidence'];
                } else {
                    $late = !$this->active($hold) || $evidence['provider_paid_at']->lessThan(CarbonImmutable::parse($hold->created_at, config('app.timezone','UTC')))
                        || $evidence['provider_paid_at']->greaterThanOrEqualTo(CarbonImmutable::parse($hold->expires_at, config('app.timezone','UTC')));
                    DB::table('online_booking_live_receipts')->insert(['hold_id' => $id, 'hotel_id' => $hotel->id,
                        'merchant_id' => $merchant['merchantId'], 'provider_session_id' => $session, 'mode' => 'live',
                        'currency' => 'PHP', 'status' => 'verified', 'verified_at' => now(), ...$evidence,
                        'created_at' => now(), 'updated_at' => now()]);
                    if ($late) $outcome = ['status' => 'late_payment', 'exception_code' => 'paid_hold_unavailable'];
                }
            }
            if (in_array($outcome['status'], ['verified','late_payment','expired','mismatch'], true)) $outcome['checkout_url_encrypted'] = null;
            DB::table('online_booking_live_sessions')->where('hold_id', $id)->update([...$outcome, 'last_checked_at' => now(), 'updated_at' => now()]);
            return $this->present($hotel, $this->row($hotel, $id), $hold);
        }, 3);
    }

    public function sweep(): int
    {
        if (!config('online_payments.live_retrieval_enabled', false)) return 0;
        DB::table('online_booking_live_sessions')->where('status','creating')->where('updated_at','<',now()->subMinutes(2))
            ->update(['status'=>'creation_unknown','exception_code'=>'provider_creation_requires_review','updated_at'=>now()]);
        $rows = DB::table('online_booking_live_sessions')->whereNotNull('provider_session_id')
            ->whereIn('status',['active','creation_unknown','expiry_pending'])->orderByRaw('CASE WHEN last_checked_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('last_checked_at')->limit(20)->get();
        $count = 0;
        foreach ($rows as $row) {
            try { $this->reconcile(Hotel::findOrFail($row->hotel_id), $row->hold_id); $count++; }
            catch (\Throwable) { Log::warning('Live gateway reconciliation needs review.', ['hold_id'=>$row->hold_id]); }
        }
        return $count;
    }

    public function index(Hotel $hotel): array
    {
        $configured = false;
        try { $this->merchants->forHotel($hotel); $configured = true; } catch (\Throwable) {}
        return ['hotelId'=>(string)$hotel->id,'merchantConfigured'=>$configured,
            'checkoutEnabled'=>$configured && (bool)config('online_payments.live_checkout_enabled',false) && \App\Services\Finance\OnlinePaymentReleaseReadiness::authorized($hotel,'checkout'),
            'retrievalEnabled'=>$configured && (bool)config('online_payments.live_retrieval_enabled',false),
            'sessions'=>DB::table('online_booking_live_sessions')->where('hotel_id',$hotel->id)->orderByDesc('created_at')->limit(100)->get()
                ->map(fn($r)=>$this->present($hotel,$r,$this->hold($hotel,$r->hold_id)))->all()];
    }

    private function present(Hotel $hotel, object $row, object $hold, bool $guest = false): array
    {
        $receipt = DB::table('online_booking_live_receipts')->where('hotel_id',$hotel->id)->where('hold_id',$hold->id)->first();
        $result = ['holdId'=>$row->hold_id,'status'=>$row->status,'amountMinor'=>(int)$row->amount_minor,'currency'=>'PHP',
            'holdActive'=>$this->active($hold),'verified'=>$receipt !== null,'bookingConfirmed'=>$receipt?->status === 'converted',
            'exceptionCode'=>$row->exception_code];
        if ($guest) {
            $result['checkoutUrl'] = $row->status === 'active' && $this->active($hold) && config('online_payments.live_checkout_enabled',false)
                && \App\Services\Finance\OnlinePaymentReleaseReadiness::authorized($hotel,'checkout')
                && $row->checkout_url_encrypted !== null ? Crypt::decryptString($row->checkout_url_encrypted) : null;
        } else {
            $result['reference']=$row->reference; $result['providerSessionId']=$row->provider_session_id;
            $result['providerPaymentId']=$receipt?->provider_payment_id;
            $result['feeMinor']=$receipt === null ? null : (int)$receipt->fee_minor;
            $result['netMinor']=$receipt === null ? null : (int)$receipt->net_minor;
        }
        return $result;
    }
}
