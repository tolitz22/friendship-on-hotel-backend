<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Reservations\FolioAccountingService;
use App\Domain\Reservations\ConsolidatedPaymentCollectionService;
use App\Domain\Reservations\ConsolidatedPaymentPlanner;
use App\Models\Hotel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ConsolidatedPaymentController
{
    public function __invoke(Request $request, Hotel $hotel, string $booking, FolioAccountingService $accounting, ConsolidatedPaymentPlanner $planner, ConsolidatedPaymentCollectionService $collection): JsonResponse
    {
        abort_unless(config('financial_accounting.consolidated_collection_enabled', false), 403, 'Consolidated collection is not enabled.');
        $input = $request->validate([
            'requestKey' => ['required', 'string', 'min:8', 'max:100'],
            'method' => ['required', 'in:bank_transfer,cash'],
            'shiftId' => ['sometimes', 'prohibited_unless:method,cash', 'integer', 'min:1'],
            'cashTenderedMinor' => ['sometimes', 'prohibited_unless:method,cash', 'required_with:changeGivenMinor', 'integer', 'min:1', 'max:100000000000'],
            'changeGivenMinor' => ['sometimes', 'prohibited_unless:method,cash', 'required_with:cashTenderedMinor', 'integer', 'min:0', 'max:100000000000'],
            'reference' => ['required', 'string', 'min:3', 'max:120', 'regex:/\\S/u'],
            'amountMinor' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/'],
            'previewFingerprint' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
        ]);
        $receipt = $collection->collect($hotel, $booking, (int) $request->user()->id, $accounting, $planner, $input);

        return response()->json(['data' => $receipt], $receipt['replayed'] ? 200 : 201);
    }
}
