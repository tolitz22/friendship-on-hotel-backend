<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Domain\Reservations\ActiveFolioEntryScope;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class GroupRoomTaxSummary
{
    public function forFolio(object $folio, int $roomSubtotalMinor): array
    {
        $guard = new TaxAwareDispositionGuard();
        if (!$guard->applies($folio)) return ['status' => 'legacy_or_estimate'];
        try {
            $guard->assertIntact($folio);
        } catch (HttpException $e) {
            return ['status' => 'requires_review'];
        }
        $entries = ActiveFolioEntryScope::apply(DB::table('folio_entries'))
            ->where('hotel_id', $folio->hotel_id)->where('folio_id', $folio->id)
            ->where('entry_type', 'room_night')->pluck('id');
        $rows = DB::table('folio_night_tax_charge_evidence')->where('hotel_id', $folio->hotel_id)
            ->where('folio_id', $folio->id)->where('reservation_record_id', $folio->reservation_record_id)
            ->whereIn('folio_entry_id', $entries)->get();
        return self::summarize($rows, $entries->count(), $roomSubtotalMinor);
    }

    public static function summarize(iterable $rows, int $expectedCount, int $roomSubtotalMinor): array
    {
        $gross = $net = $vat = 0;
        $ids = [];
        foreach ($rows as $row) {
            $g = (int) $row->gross_minor;
            $n = (int) $row->base_minor;
            $v = (int) $row->tax_minor;
            if (isset($ids[$row->folio_entry_id]) || min($g, $n, $v) < 0 || $g !== $n + $v
                || $gross > PHP_INT_MAX - $g) return ['status' => 'requires_review'];
            $ids[$row->folio_entry_id] = true;
            $gross += $g; $net += $n; $vat += $v;
        }
        if ($expectedCount < 1 || count($ids) !== $expectedCount || $gross !== $roomSubtotalMinor) {
            return ['status' => 'requires_review'];
        }
        return ['status' => 'recorded', 'grossMinor' => $gross, 'netMinor' => $net, 'vatMinor' => $vat,
            'nightCount' => $expectedCount];
    }
}
