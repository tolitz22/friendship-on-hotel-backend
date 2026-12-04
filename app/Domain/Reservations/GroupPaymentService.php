<?php

declare(strict_types=1);

namespace App\Domain\Reservations;

use App\Models\Hotel;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class GroupPaymentService
{
    public function record(Hotel $hotel, int $group, int $actor, array $input): array
    {
        return DB::transaction(function () use ($hotel, $group, $actor, $input): array {
            app(ReadinessWriteGuard::class)->lockHotel($hotel);
            $reference = trim($input['reference']);
            $method = $input['method'];
            $amount = (int) $input['amountMinor'];
            $shift = $input['shiftId'] ?? null;
            abort_if($method === 'cash' && !config('financial_accounting.cashier_shifts_enabled', false), 409,
                'Cashier shifts are disabled. Collect cash using the consolidated booking payment endpoint.');
            abort_unless(in_array($method, ['cash', 'bank_transfer'], true), 422);
            abort_unless($method === 'cash' ? $shift !== null : $shift === null, 422, 'Cash requires an owning cashier shift.');
            $fingerprint = hash('sha256', json_encode([$group, $actor, $method, $reference, $amount, $shift, $input['cashTenderedMinor'] ?? null, $input['changeGivenMinor'] ?? null], JSON_THROW_ON_ERROR));
            $receipts = DB::table('group_payment_receipts')->where('hotel_id', $hotel->id);
            $previous = (clone $receipts)->where('request_key', $input['requestKey'])->first();
            if ($previous !== null) {
                abort_unless(hash_equals($previous->payload_sha256, $fingerprint), 409, 'Payment key belongs to different receipt details.');
                return ['id' => (string) $previous->id, 'allocations' => json_decode($previous->allocations, true, 512, JSON_THROW_ON_ERROR), 'replayed' => true];
            }
            abort_if((clone $receipts)->where('method', $method)->where('reference', $reference)->exists()
                || DB::table('folio_payment_records')->where('hotel_id', $hotel->id)->where('method', $method)->where('reference', $reference)->exists(),
                409, 'Payment reference already recorded.');
            abort_unless(DB::table('group_reservations')->where('hotel_id', $hotel->id)->where('id', $group)->exists(), 404);
            $ids = DB::table('group_reservation_members')->where('hotel_id', $hotel->id)->where('group_reservation_id', $group)->orderBy('reservation_record_id')->pluck('reservation_record_id');
            $accounting = app(FolioAccountingService::class);
            $balances = [];
            $currency = null;
            foreach ($ids as $id) {
                $state = DB::table('reservation_records')->where('hotel_id', $hotel->id)->where('id', $id)->value('lifecycle_state');
                if (!in_array($state, ['confirmed', 'checked_in'], true)) {
                    continue;
                }
                $folio = $accounting->findFolio($hotel, (int) $id, true);
                $summary = $accounting->summaryFor($folio);
                abort_if($summary['pendingReviewPaymentsMinor'] > 0, 409, 'Resolve existing pending payments before collecting another receipt.');
                $currency ??= $folio->currency;
                abort_unless($currency === $folio->currency, 409, 'Mixed currency payments are not supported.');
                $balances[(int) $id] = (int) $summary['provisionalDifferenceMinor'];
            }
            $plan = app(GroupPaymentAllocator::class)->allocate($balances, $amount);
            $tender = (int) ($input['cashTenderedMinor'] ?? $amount);
            $change = (int) ($input['changeGivenMinor'] ?? 0);
            abort_if($method === 'cash' && ($change < 0 || $tender - $change !== $amount), 422, 'Cash tender less change must equal the receipt amount.');
            $receiptId = DB::table('group_payment_receipts')->insertGetId([
                'hotel_id' => $hotel->id, 'group_reservation_id' => $group, 'actor_id' => $actor,
                'request_key' => $input['requestKey'], 'payload_sha256' => $fingerprint,
                'method' => $method, 'reference' => $reference, 'amount_minor' => $amount,
                'allocations' => '[]', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $allocations = [];
            foreach ($plan as $id => $part) {
                $child = [
                    'requestKey' => 'group-receipt-'.$receiptId.'-'.$id,
                    'reference' => 'GROUP-'.$receiptId.'-'.$id,
                    'method' => $method, 'amountMinor' => $part,
                ];
                if ($method === 'cash') {
                    // Attribute physical change once, not once per room.
                    $childChange = $allocations === [] ? $change : 0;
                    $result = app(CashierShiftService::class)->receive($hotel, $actor, (int) $shift, $id, [
                        ...$child, 'cashTenderedMinor' => $part + $childChange, 'changeGivenMinor' => $childChange,
                    ]);
                } else {
                    $result = $accounting->recordPayment($hotel, $id, $actor, $child);
                }
                abort_if($result['replayed'], 409, 'Unexpected existing room receipt; no new payment was posted.');
                $allocations[] = ['bookingId' => (string) $id, 'paymentId' => $result['paymentId'] ?? $result['id'], 'amountMinor' => $part, 'status' => $result['status']];
            }
            DB::table('group_payment_receipts')->where('id', $receiptId)->update(['allocations' => json_encode($allocations, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            return ['id' => (string) $receiptId, 'allocations' => $allocations, 'replayed' => false];
        }, 3);
    }
}
