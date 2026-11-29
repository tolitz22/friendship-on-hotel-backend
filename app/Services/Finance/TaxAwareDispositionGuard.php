<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Domain\Reservations\ActiveFolioEntryScope;
use App\Domain\Reservations\ActiveFolioChargeReader;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use InvalidArgumentException;

/** Evidence is immutable even when tax charge activation is later disabled. */
final class TaxAwareDispositionGuard
{
    public function applies(object $folio): bool
    {
        if (Schema::hasTable('folio_night_tax_charge_evidence')
            && DB::table('folio_night_tax_charge_evidence')->where('hotel_id', $folio->hotel_id)
                ->where('reservation_record_id', $folio->reservation_record_id)->exists()) return true;
        if (!Schema::hasTable('booking_tax_snapshots')) return false;
        $snapshot = DB::table('booking_tax_snapshots')->where('hotel_id', $folio->hotel_id)
            ->where('reservation_record_id', $folio->reservation_record_id)->value('snapshot');
        return $snapshot !== null && (json_decode((string) $snapshot, true)['chargeStatus'] ?? null) === 'gross_recorded';
    }

    public function assertIntact(object $folio): void
    {
        if (!$this->applies($folio)) return;
        if (!Schema::hasTable('folio_night_tax_charge_evidence') || $folio->currency !== 'PHP') {
            throw new HttpException(409, 'Original gross tax evidence is unavailable. Contact finance.');
        }
        app(ActiveFolioChargeReader::class)->amounts($folio);
        $entries = ActiveFolioEntryScope::apply(DB::table('folio_entries'))->where('hotel_id', $folio->hotel_id)
            ->where('folio_id', $folio->id)->where('entry_type', 'room_night')->orderBy('stay_date')->get();
        $proof = DB::table('folio_night_tax_charge_evidence')->where('hotel_id', $folio->hotel_id)
            ->where('reservation_record_id', $folio->reservation_record_id)->where('folio_id', $folio->id)->get()->keyBy('folio_entry_id');
        if ($entries->isEmpty() || $entries->pluck('stay_date')->unique()->count() !== $entries->count()) {
            throw new HttpException(409, 'Original room nights require financial review.');
        }
        foreach ($entries as $entry) {
            $entry->reservation_record_id = $folio->reservation_record_id;
            $evidence = $proof->get($entry->id);
            if ($evidence === null) throw new HttpException(409, 'Room night lacks recorded gross tax evidence.');
            $policy = (object) ['id' => $evidence->tax_policy_id, 'classification' => $evidence->classification,
                'price_mode' => $evidence->price_mode, 'rate_bps' => $evidence->rate_bps];
            try {
                (new FolioNightGrossTaxAllocation())->calculate($entry, $policy, $evidence);
            } catch (InvalidArgumentException $e) {
                throw new HttpException(409, 'Room-night tax evidence requires financial review: '.$e->getMessage());
            }
        }

        // Include inactive historical entries: a superseded source may not
        // silently disappear from the financial disposition.
        $allIds = DB::table('folio_entries')->where('hotel_id', $folio->hotel_id)
            ->where('folio_id', $folio->id)->where('entry_type', 'room_night')->pluck('id');
        $assessments = DB::table('financial_folio_night_assessments')->where('hotel_id', $folio->hotel_id)
            ->where('folio_id', $folio->id)->get()->keyBy('folio_entry_id');
        $references = $allIds->map(fn ($id) => 'folio-entry-'.$id)->all();
        $sources = DB::table('financial_posting_journals')->where('hotel_id', $folio->hotel_id)
            ->where('source_type', 'folio_deferred')->whereIn('source_reference', $references)->get();
        foreach ($sources as $source) {
            $entryId = substr($source->source_reference, strlen('folio-entry-'));
            $assessment = $assessments->get($entryId);
            if ($assessment === null || (int) $assessment->source_journal_id !== (int) $source->id
                || $assessment->status !== 'approved') {
                throw new HttpException(409, 'Unlinked room-night journal requires financial reconciliation.');
            }
        }
    }

    public function assertUnpaidCancellation(object $folio): void
    {
        if (!$this->applies($folio)) return;
        $clock = DB::table('financial_business_clocks')->where('hotel_id', $folio->hotel_id)->lockForUpdate()->first();
        if ($clock === null || $clock->status !== 'open' || DB::table('financial_day_closes')
            ->where('hotel_id', $folio->hotel_id)->where('business_date', $clock->business_date)->exists()) {
            throw new HttpException(409, 'An open financial business date is required for cancellation.');
        }
        $this->assertIntact($folio);
        if (DB::table('financial_folio_night_assessments')->where('hotel_id', $folio->hotel_id)
            ->where('folio_id', $folio->id)->exists()) {
            throw new HttpException(409, 'Tax assessments must be independently reversed before cancellation.');
        }
        foreach (['folio_settlement_allocations', 'folio_refund_requests', 'folio_settlement_verifications'] as $table) {
            if (DB::table($table)->where('hotel_id', $folio->hotel_id)->where('folio_id', $folio->id)->exists()) {
                throw new HttpException(409, 'Existing settlement or refund activity requires reviewed cancellation.');
            }
        }
    }

    public function assertRefundPath(object $folio, string $state): void
    {
        if (!$this->applies($folio)) return;
        $this->assertIntact($folio);
        // Existing independently cleared no-show deposit refund is the only
        // integrated tax-aware payout accounting path. Do not turn a refund
        // request into a reduction in accommodation output VAT.
        if ($state !== 'no_show' || !config('financial_accounting.enable_no_show_refund_posting', false)) {
            throw new HttpException(409, 'Tax-aware refunds require reviewed charge reversal or verified excess deposit reconciliation. The integrated no-show refund posting path is required.');
        }
    }
}
