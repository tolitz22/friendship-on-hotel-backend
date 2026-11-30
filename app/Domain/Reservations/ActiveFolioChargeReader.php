<?php

declare(strict_types=1);

namespace App\Domain\Reservations;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Read effective folio amounts without rewriting original charge history. */
final class ActiveFolioChargeReader
{
    /**
     * A single statement excludes revised folios before reading the base
     * entries. A caller must use amounts() for folios absent from the result.
     */
    public function unrevisedAmountsByFolio(int $hotelId, array $folioIds): Collection
    {
        $query = DB::table('reservation_folios as folio')
            ->leftJoin('folio_entries as entry', function ($join): void {
                $join->on('entry.folio_id', '=', 'folio.id')->on('entry.hotel_id', '=', 'folio.hotel_id');
            })
            ->where('folio.hotel_id', $hotelId)->whereIn('folio.id', $folioIds);
        if (Schema::hasTable('reservation_pricing_revisions')) {
            $query->whereNotExists(function ($revision): void {
                $revision->selectRaw('1')->from('reservation_pricing_revisions as revision')
                    ->whereColumn('revision.hotel_id', 'folio.hotel_id')
                    ->whereColumn('revision.folio_id', 'folio.id')
                    ->whereColumn('revision.reservation_record_id', 'folio.reservation_record_id');
            });
        }

        return $query->get(['folio.id as folio_id', 'entry.amount_minor'])
            ->groupBy('folio_id')
            ->map(static fn (Collection $entries): Collection => $entries->whereNotNull('amount_minor'));
    }

    public function amounts(object $folio): Collection
    {
        $base = DB::table('folio_entries')->where('hotel_id', $folio->hotel_id)
            ->where('folio_id', $folio->id);

        if (!Schema::hasTable('reservation_pricing_revisions')) {
            return $base->get(['amount_minor']);
        }

        $revision = DB::table('reservation_pricing_revisions')
            ->where('hotel_id', $folio->hotel_id)->where('folio_id', $folio->id)
            ->where('reservation_record_id', $folio->reservation_record_id)
            ->orderByDesc('id')->first();
        if ($revision === null) {
            return $base->get(['amount_minor']);
        }

        $mode = $revision->revision_mode ?? 'full';
        if (!in_array($mode, ['full', 'tax_delta'], true)) {
            throw new HttpException(409, 'Unknown pricing revision mode.');
        }
        $delta = $mode === 'tax_delta';
        $retained = $delta ? (int) $revision->retained_subtotal_minor : 0;
        if ($delta && !Schema::hasColumn('reservation_pricing_revision_nights', 'replacement_entry_id')) {
            throw new HttpException(409, 'Tax delta revision requires materialized replacement charges.');
        }

        $nights = DB::table('reservation_pricing_revision_nights')
            ->where('revision_id', $revision->id);
        $reversed = (clone $nights)->where('kind', 'reversal')
            ->whereNotNull('original_entry_id')->pluck('original_entry_id');
        $replacement = (clone $nights)->where('kind', 'replacement')
            ->get(['amount_minor']);
        $originalRows = (clone $base)->where('entry_type', 'room_night')
            ->whereIn('id', $reversed)->get(['amount_minor']);
        if ((!$delta && ($reversed->isEmpty() || $replacement->isEmpty()))
            || ($delta && $reversed->isEmpty() && $replacement->isEmpty())
            || $originalRows->count() !== $reversed->count()
            || (int) $originalRows->sum('amount_minor') + $retained !== (int) $revision->original_subtotal_minor
            || (int) $replacement->sum('amount_minor') + $retained !== (int) $revision->replacement_subtotal_minor) {
            throw new HttpException(409, 'Pricing revision records require financial review.');
        }

        if (!Schema::hasColumn('reservation_pricing_revision_nights', 'replacement_entry_id')) {
            return $base->whereNotIn('id', $reversed)->get(['amount_minor'])->concat($replacement);
        }

        // Materialized replacement nights already appear in the base ledger.
        // Validate their identity and amount before counting each charge once.
        $details = (clone $nights)->where('kind', 'replacement')->get();
        $materialized = $details->whereNotNull('replacement_entry_id');
        $ids = $materialized->pluck('replacement_entry_id');
        $canonical = (clone $base)->where('entry_type', 'room_night')
            ->whereIn('id', $ids)->get()->keyBy('id');
        foreach ($materialized as $detail) {
            $entry = $canonical->get($detail->replacement_entry_id);
            if ($entry === null || $reversed->contains($entry->id)
                || $entry->stay_date !== $detail->stay_date
                || (int) $entry->rate_plan_id !== (int) $detail->rate_plan_id
                || (int) $entry->amount_minor !== (int) $detail->amount_minor) {
                throw new HttpException(409, 'Replacement accounting entry does not match its revision.');
            }
        }

        if ($delta) {
            $reversalDetails = (clone $nights)->where('kind', 'reversal')->get();
            $removedById = (clone $base)->where('entry_type', 'room_night')->whereIn('id', $reversed)->get()->keyBy('id');
            if ($reversalDetails->count() !== $reversed->count()
                || $reversed->unique()->count() !== $reversed->count()
                || (clone $nights)->whereNotIn('kind', ['reversal', 'replacement'])->exists()) {
                throw new HttpException(409, 'Tax delta reversal identity is invalid.');
            }
            foreach ($reversalDetails as $detail) {
                $entry = $removedById->get($detail->original_entry_id);
                if ($entry === null || $entry->stay_date !== $detail->stay_date
                    || (int) $entry->rate_plan_id !== (int) $detail->rate_plan_id
                    || (int) $entry->amount_minor !== (int) $detail->amount_minor
                    || $detail->replacement_entry_id !== null) {
                    throw new HttpException(409, 'Reversed accounting entry does not match its revision.');
                }
            }
            if ($details->contains(fn ($detail) => $detail->original_entry_id !== null)) {
                throw new HttpException(409, 'Replacement entry must not identify an original charge.');
            }
            if ($materialized->count() !== $details->count() || $ids->unique()->count() !== $ids->count()) {
                throw new HttpException(409, 'Tax delta replacements must each have a unique materialized entry.');
            }
            $old = new StayPeriod($revision->old_check_in, $revision->old_check_out);
            $new = new StayPeriod($revision->new_check_in, $revision->new_check_out);
            $removed = (clone $base)->whereIn('id', $reversed)->get();
            $kept = (clone $base)->where('entry_type', 'room_night')
                ->whereNotIn('id', $reversed)->whereNotIn('id', $ids)
                ->where('stay_date', '>=', max($old->arrival, $new->arrival))
                ->where('stay_date', '<', min($old->departure, $new->departure))->get();
            $oldDates = $removed->pluck('stay_date')->concat($kept->pluck('stay_date'));
            $newDates = $canonical->pluck('stay_date')->concat($kept->pluck('stay_date'));
            if ($oldDates->count() !== $old->nights() || $oldDates->unique()->count() !== $oldDates->count()
                || $newDates->count() !== $new->nights() || $newDates->unique()->count() !== $newDates->count()
                || $removed->contains(fn ($e) => !$old->containsNight($e->stay_date) || $new->containsNight($e->stay_date))
                || $canonical->contains(fn ($e) => !$new->containsNight($e->stay_date) || $old->containsNight($e->stay_date))
                || (int) $kept->sum('amount_minor') !== $retained) {
                throw new HttpException(409, 'Tax delta retained, removed or added room nights do not reconcile.');
            }
        }

        return $base->whereNotIn('id', $reversed)->get(['amount_minor'])
            ->concat($details->whereNull('replacement_entry_id')->map(
                fn ($detail) => (object) ['amount_minor' => $detail->amount_minor]
            )->values());
    }
}
