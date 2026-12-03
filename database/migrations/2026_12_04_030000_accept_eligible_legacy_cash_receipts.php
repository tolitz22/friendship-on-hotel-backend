<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        // A previously captured, internally consistent cash receipt is staff
        // attestation under the simplified routine-payment policy. Do not
        // fabricate tender details, bank evidence or independent verification.
        DB::table('folio_payment_records as p')
            ->join('reservation_folios as f', function ($join): void {
                $join->on('f.id', '=', 'p.folio_id')->on('f.hotel_id', '=', 'p.hotel_id');
            })
            ->join('reservation_records as b', function ($join): void {
                $join->on('b.id', '=', 'f.reservation_record_id')->on('b.hotel_id', '=', 'p.hotel_id');
            })
            ->join('hotels as h', 'h.id', '=', 'p.hotel_id')
            ->join('cashier_shift_receipts as r', function ($join): void {
                $join->on('r.payment_id', '=', 'p.id')->on('r.hotel_id', '=', 'p.hotel_id')->on('r.reservation_record_id', '=', 'b.id');
            })
            ->join('cashier_shifts as s', function ($join): void {
                $join->on('s.id', '=', 'r.shift_id')->on('s.hotel_id', '=', 'p.hotel_id');
            })
            ->where('h.require_independent_payment_review', false)
            ->whereIn('b.lifecycle_state', ['confirmed', 'checked_in'])
            ->whereIn('s.status', ['open', 'submitted', 'reconciled'])
            ->where('p.method', 'cash')->where('p.status', 'pending_review')
            ->whereNull('p.reviewed_by')
            ->whereColumn('s.cashier_id', 'p.recorded_by')
            ->whereColumn('s.currency', 'f.currency')
            ->whereColumn('r.amount_minor', 'p.amount_minor')
            ->whereColumn('r.net_receipt_minor', 'p.amount_minor')
            ->whereNotNull('r.cash_tendered_minor')->whereNotNull('r.change_given_minor')
            ->whereRaw('r.cash_tendered_minor - r.change_given_minor = p.amount_minor')
            ->whereNotExists(function ($q): void {
                $q->selectRaw('1')->from('folio_settlement_verifications as v')
                    ->whereColumn('v.hotel_id', 'p.hotel_id')->whereColumn('v.payment_record_id', 'p.id')->where('v.status', 'rejected');
            })
            ->whereNotExists(function ($q): void {
                $q->selectRaw('1')->from('folio_settlement_signoffs as x')
                    ->whereColumn('x.hotel_id', 'p.hotel_id')->whereColumn('x.folio_id', 'p.folio_id');
            })
            ->select(['p.id as id', 'p.hotel_id', 'p.recorded_by'])
            ->chunkById(100, function ($rows): void {
                foreach ($rows as $row) {
                    DB::table('folio_payment_records')->where('hotel_id', $row->hotel_id)
                        ->where('id', $row->id)->where('status', 'pending_review')->whereNull('reviewed_by')
                        ->update([
                            'status' => 'staff_confirmed',
                            'review_note' => 'Routine cash policy migration: matched existing cashier receipt and tender; no independent verification claimed.',
                            'updated_at' => now(),
                        ]);
                }
            }, 'p.id', 'id');
    }

    public function down(): void
    {
        // Do not revert accepted payments after subsequent checkout or reconciliation.
    }
};
