<?php

declare(strict_types=1);

namespace App\Domain\Reservations;

use App\Models\Hotel;
use App\Services\Finance\GatewayAccountingPlan;
use App\Services\PlatformHotelAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class SandboxGatewayAccountingService
{
    private function eligible(object $payment): bool
    {
        return in_array($payment->status, ['test_paid', 'late_test_payment'], true)
            && is_string($payment->provider_payment_id) && str_starts_with($payment->provider_payment_id, 'pay_')
            && $payment->currency === 'PHP';
    }

    private function amounts(object $payment): array
    {
        abort_unless($this->eligible($payment), 409, 'Only independently retrieved sandbox payments are eligible.');
        abort_unless($payment->provider_fee_minor !== null && $payment->provider_net_minor !== null, 409, 'Provider fee and net evidence are required.');
        $gross = (int) $payment->amount_minor;
        $fee = (int) $payment->provider_fee_minor;
        $net = (int) $payment->provider_net_minor;
        try { GatewayAccountingPlan::validate($gross, $fee, $net); }
        catch (InvalidArgumentException) { throw ValidationException::withMessages(['payments' => ['Provider gross, fee and net do not reconcile.']]); }
        return [$gross, $fee, $net];
    }

    private function gate(Hotel $hotel): void
    {
        abort_unless(config('online_payments.sandbox_enabled', false) && (int) config('online_payments.hotel_id') === (int) $hotel->id, 409, 'Sandbox accounting is not enabled for this hotel.');
    }

    private function payoutQuery(Hotel $hotel)
    {
        return DB::table('sandbox_gateway_payouts')->where('hotel_id', $hotel->id);
    }

    private function bookedInPayout(Hotel $hotel, string $holdId): bool
    {
        return DB::table('sandbox_gateway_payout_items as item')->join('sandbox_gateway_payouts as batch', 'batch.id', '=', 'item.payout_id')
            ->where('batch.hotel_id', $hotel->id)->where('item.hold_id', $holdId)
            ->whereIn('batch.status', ['pending', 'matched'])->exists();
    }

    private function paymentPreview(Hotel $hotel, object $row): array
    {
        $hold = DB::table('online_booking_holds')->where('hotel_id', $hotel->id)->where('id', $row->hold_id)->firstOrFail();
        $active = $hold->status === 'held' && \Carbon\CarbonImmutable::parse($hold->expires_at, config('app.timezone', 'UTC'))->isFuture();
        $result = [
            'holdId' => $row->hold_id, 'paymentId' => $row->provider_payment_id, 'status' => $row->status,
            'grossMinor' => (int) $row->amount_minor, 'feeMinor' => $row->provider_fee_minor === null ? null : (int) $row->provider_fee_minor,
            'netMinor' => $row->provider_net_minor === null ? null : (int) $row->provider_net_minor,
            'holdActive' => $active, 'inPayout' => $this->bookedInPayout($hotel, $row->hold_id),
            'receiptLines' => [], 'allocationPreview' => null, 'blocker' => null,
            'requiresRefundReview' => !$active || $row->status === 'late_test_payment',
        ];
        try { [$gross, $fee, $net] = $this->amounts($row); }
        catch (\Symfony\Component\HttpKernel\Exception\HttpException|ValidationException $e) {
            $result['blocker'] = 'missing_or_unreconciled_provider_amounts';
            return $result;
        }
        $result['receiptLines'] = GatewayAccountingPlan::receipt($gross, $fee, $net);
        if ($active && $row->status === 'test_paid') {
            $quote = json_decode($hold->quote_snapshot, true, 512, JSON_THROW_ON_ERROR)['quote'] ?? [];
            if (($quote['advanceMinor'] ?? null) === $gross && ($quote['currency'] ?? null) === 'PHP'
                && ($quote['paymentChoice'] ?? null) === 'online' && is_int($quote['roomTotalMinor'] ?? null)) {
                try { $result['allocationPreview'] = GatewayAccountingPlan::allocate($gross, $quote['roomTotalMinor']); }
                catch (InvalidArgumentException) { $result['blocker'] = 'invalid_room_balance'; }
            } else {
                $result['blocker'] = 'quote_amount_mismatch';
            }
        }
        return $result;
    }

    public function index(Hotel $hotel): array
    {
        $payments = DB::table('online_booking_payments')->where('hotel_id', $hotel->id)
            ->whereIn('status', ['test_paid', 'late_test_payment'])->orderByDesc('created_at')->limit(100)->get()
            ->map(fn ($row) => $this->paymentPreview($hotel, $row))->all();
        $payouts = $this->payoutQuery($hotel)->orderByDesc('created_at')->limit(100)->get()
            ->map(fn ($row) => $this->present($row))->all();
        return ['hotelId' => (string) $hotel->id, 'mode' => 'test', 'ledgerPosted' => false,
            'payments' => $payments, 'payouts' => $payouts];
    }

    public function prepare(Hotel $hotel, int $actor, array $input): array
    {
        return DB::transaction(function () use ($hotel, $actor, $input): array {
            $hotel = PlatformHotelAccess::lock((int) $hotel->id);
            $this->gate($hotel);
            $ids = array_values($input['holdIds']);
            sort($ids, SORT_STRING);
            $reference = trim($input['reference']);
            $evidence = trim($input['evidenceReference']);
            $amount = (int) $input['netMinor'];
            $hash = hash('sha256', json_encode([$ids, $reference, $evidence, $amount], JSON_THROW_ON_ERROR));
            $existing = $this->payoutQuery($hotel)->where('reference', $reference)->first();
            if ($existing !== null) {
                abort_unless(hash_equals($existing->payload_hash, $hash), 409, 'Payout reference already used with different evidence.');
                return $this->present($existing);
            }
            abort_if($this->payoutQuery($hotel)->where('evidence_reference', $evidence)->exists(), 409, 'Evidence already assigned to another payout.');
            $items = []; $gross = 0; $fee = 0; $net = 0;
            foreach ($ids as $id) {
                $payment = DB::table('online_booking_payments')->where('hotel_id', $hotel->id)->where('hold_id', $id)->lockForUpdate()->first();
                abort_unless($payment !== null, 404);
                abort_if($this->bookedInPayout($hotel, $id), 409, 'Payment already assigned to an active payout batch.');
                [$g, $f, $n] = $this->amounts($payment);
                $gross += $g; $fee += $f; $net += $n;
                $items[] = ['hold_id' => $id, 'provider_payment_id' => $payment->provider_payment_id,
                    'gross_minor' => $g, 'fee_minor' => $f, 'net_minor' => $n];
            }
            abort_unless($net === $amount && $net > 0 && $gross <= GatewayAccountingPlan::MAX_MINOR, 422, 'Statement net must equal the selected provider net amounts.');
            $id = (string) Str::uuid();
            DB::table('sandbox_gateway_payouts')->insert(['id' => $id, 'hotel_id' => $hotel->id, 'reference' => $reference,
                'evidence_reference' => $evidence, 'payload_hash' => $hash, 'gross_minor' => $gross, 'fee_minor' => $fee,
                'net_minor' => $net, 'status' => 'pending', 'prepared_by' => $actor, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('sandbox_gateway_payout_items')->insert(array_map(fn ($item) => ['payout_id' => $id, ...$item], $items));
            return $this->present($this->payoutQuery($hotel)->where('id', $id)->firstOrFail());
        }, 3);
    }

    public function review(Hotel $hotel, int $actor, string $id, string $decision, string $note): array
    {
        return DB::transaction(function () use ($hotel, $actor, $id, $decision, $note): array {
            $hotel = PlatformHotelAccess::lock((int) $hotel->id);
            $this->gate($hotel);
            $row = $this->payoutQuery($hotel)->where('id', $id)->lockForUpdate()->firstOrFail();
            abort_if((int) $row->prepared_by === $actor, 403, 'A different administrator must review payout evidence.');
            $target = $decision === 'match' ? 'matched' : 'rejected';
            if ($row->status === $target) return $this->present($row);
            abort_unless($row->status === 'pending', 409, 'Payout already reviewed.');
            if ($target === 'matched') {
                foreach (DB::table('sandbox_gateway_payout_items')->where('payout_id', $id)->get() as $item) {
                    $payment = DB::table('online_booking_payments')->where('hotel_id', $hotel->id)->where('hold_id', $item->hold_id)->lockForUpdate()->firstOrFail();
                    [$g, $f, $n] = $this->amounts($payment);
                    abort_unless($payment->provider_payment_id === $item->provider_payment_id && $g === (int) $item->gross_minor
                        && $f === (int) $item->fee_minor && $n === (int) $item->net_minor, 409, 'Payment evidence changed; reject and prepare a new batch.');
                }
            }
            $this->payoutQuery($hotel)->where('id', $id)->update(['status' => $target, 'reviewed_by' => $actor,
                'review_note' => trim($note), 'updated_at' => now()]);
            return $this->present($this->payoutQuery($hotel)->where('id', $id)->firstOrFail());
        }, 3);
    }

    private function present(object $row): array
    {
        return ['id' => $row->id, 'reference' => $row->reference, 'evidenceReference' => $row->evidence_reference,
            'grossMinor' => (int) $row->gross_minor, 'feeMinor' => (int) $row->fee_minor, 'netMinor' => (int) $row->net_minor,
            'status' => $row->status, 'preparedBy' => (string) $row->prepared_by,
            'reviewedBy' => $row->reviewed_by === null ? null : (string) $row->reviewed_by, 'reviewNote' => $row->review_note,
            'holdIds' => DB::table('sandbox_gateway_payout_items')->where('payout_id', $row->id)->orderBy('hold_id')->pluck('hold_id')->all(),
            'lines' => GatewayAccountingPlan::payout((int) $row->net_minor), 'ledgerPosted' => false];
    }
}
