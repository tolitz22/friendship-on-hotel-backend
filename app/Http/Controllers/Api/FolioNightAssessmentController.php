<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Reservations\ActiveFolioEntryScope;
use App\Models\Hotel;
use App\Services\Finance\FolioNightAssessmentService;
use App\Services\Finance\BookingTaxChargeActivation;
use Illuminate\Support\Facades\Schema;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class FolioNightAssessmentController
{
    public function nights(Hotel $hotel, string $booking): JsonResponse
    {
        $folio = DB::table('reservation_folios')->where('hotel_id', $hotel->id)
            ->where('reservation_record_id', (int) $booking)->first();
        abort_unless($folio !== null, 404);
        $entries = ActiveFolioEntryScope::apply(DB::table('folio_entries'))->where('hotel_id', $hotel->id)
            ->where('folio_id', $folio->id)->where('entry_type', 'room_night')
            ->orderBy('stay_date')->get(['id', 'stay_date', 'amount_minor']);
        $proof = Schema::hasTable('folio_night_tax_charge_evidence')
            ? DB::table('folio_night_tax_charge_evidence')->where('hotel_id', $hotel->id)
                ->where('reservation_record_id', (int) $booking)->where('folio_id', $folio->id)
                ->whereIn('folio_entry_id', $entries->pluck('id'))->get()->keyBy('folio_entry_id')
            : collect();
        $activation = app(BookingTaxChargeActivation::class);
        $enabled = config('financial_accounting.enable_verified_tax_assessment', false)
            && $activation->requested((int) $hotel->id) && $activation->ready();
        $clock = $enabled ? DB::table('financial_business_clocks')->where('hotel_id', $hotel->id)->first() : null;
        $occupied = $enabled && DB::table('reservation_records')->where('hotel_id', $hotel->id)
            ->where('id', (int) $booking)->whereIn('lifecycle_state', ['checked_in', 'checked_out'])->exists();
        return response()->json(['data' => $entries->map(function ($entry) use ($proof, $clock, $occupied) {
            $evidence = $proof->get($entry->id);
            $eligible = $evidence !== null && $occupied && $clock?->status === 'open'
                && (string) $clock->business_date === (string) $entry->stay_date;
            return [
            'id' => (string) $entry->id,
            'stayDate' => $entry->stay_date,
            'amountMinor' => (int) $entry->amount_minor,
            'verifiedPreparationAvailable' => $eligible,
            'recordedTaxEvidence' => $evidence === null ? null : [
                'taxPolicyId' => (string) $evidence->tax_policy_id,
                'baseMinor' => (int) $evidence->base_minor,
                'vatMinor' => (int) $evidence->tax_minor,
                'grossMinor' => (int) $evidence->gross_minor,
            ],
            ];
        })->values()]);
    }

    public function index(Hotel $hotel, string $booking, FolioNightAssessmentService $service): JsonResponse
    {
        $folio = DB::table('reservation_folios')->where('hotel_id', $hotel->id)
            ->where('reservation_record_id', (int) $booking)->first();
        abort_unless($folio !== null, 404);
        return response()->json(['data' => $service->listing((int) $hotel->id, (int) $folio->id)]);
    }

    public function prepare(Request $request, Hotel $hotel, string $booking,
        FolioNightAssessmentService $service): JsonResponse
    {
        $data = $request->validate([
            'folioEntryId' => ['required', 'integer', 'min:1'],
            'taxPolicyId' => ['required', 'integer', 'min:1'],
            'benefitKind' => ['required', 'in:none,senior,pwd'],
            'eligibleGrossMinor' => ['required', 'integer', 'min:0', 'max:1000000000000'],
            'evidenceReference' => ['nullable', 'string', 'min:6', 'max:160'],
        ]);
        // Verify the folio entry belongs to the hotel AND requested reservation.
        abort_unless(ActiveFolioEntryScope::apply(DB::table('folio_entries as e'), 'e')
            ->join('reservation_folios as f', 'f.id', '=', 'e.folio_id')
            ->where('e.hotel_id', $hotel->id)->where('f.hotel_id', $hotel->id)
            ->where('f.reservation_record_id', (int) $booking)
            ->where('e.id', $data['folioEntryId'])->exists(), 404);
        return response()->json(['data' => $service->prepare(
            (int) $hotel->id, (int) $data['folioEntryId'], (int) $data['taxPolicyId'],
            (int) $request->user()->id, $data['benefitKind'],
            (int) $data['eligibleGrossMinor'], $data['evidenceReference'] ?? null,
        )], 201);
    }

    public function prepareVerified(Request $request, Hotel $hotel, string $booking,
        FolioNightAssessmentService $service): JsonResponse
    {
        $data = $request->validate([
            'folioEntryId' => ['required', 'integer', 'min:1'],
            'standardTreatmentAcknowledged' => ['required', 'accepted'],
        ]);
        return response()->json(['data' => $service->prepareVerified(
            (int) $hotel->id, (int) $booking, (int) $data['folioEntryId'], (int) $request->user()->id
        )], 201);
    }

    public function approve(Request $request, Hotel $hotel, string $booking, string $assessment,
        FolioNightAssessmentService $service): JsonResponse
    {
        $request->validate(['acknowledged' => ['required', 'accepted']]);
        abort_unless(DB::table('financial_folio_night_assessments')
            ->where('hotel_id', $hotel->id)->where('reservation_record_id', (int) $booking)
            ->where('id', (int) $assessment)->exists(), 404);
        return response()->json(['data' => $service->approve(
            (int) $hotel->id, (int) $assessment, (int) $request->user()->id,
        )]);
    }

    public function recognize(Request $request, Hotel $hotel, string $booking, string $assessment,
        FolioNightAssessmentService $service): JsonResponse
    {
        $request->validate(['acknowledged' => ['required', 'accepted']]);
        abort_unless(DB::table('financial_folio_night_assessments')
            ->where('hotel_id', $hotel->id)->where('reservation_record_id', (int) $booking)
            ->where('id', (int) $assessment)->exists(), 404);
        $journalId = $service->recognize((int) $hotel->id, (int) $assessment, (int) $request->user()->id);
        return response()->json(['data' => ['journalId' => (string) $journalId]]);
    }
}
