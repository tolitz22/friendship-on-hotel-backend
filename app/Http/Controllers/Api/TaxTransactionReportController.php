<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Models\Hotel;
use App\Services\Finance\TaxTransactionReportService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class TaxTransactionReportController
{
    private function filters(Request $request): array
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'kind' => ['required', 'in:sales,ledger'],
            'classification' => ['sometimes', 'in:vat_standard,vat_zero,vat_exempt,non_vat,statutory_benefit,unclassified'],
            'sourceType' => ['sometimes', 'string', 'max:64'],
            'date' => ['sometimes', 'date_format:Y-m-d'],
            'after' => ['sometimes', 'integer', 'min:0'],
            'export' => ['sometimes', 'boolean'],
        ]);
        abort_if(CarbonImmutable::parse($data['from'])->addDays(365)->toDateString() < $data['to'], 422, 'Select at most 366 days.');
        abort_if(($data['kind'] === 'sales' && (isset($data['sourceType']) || isset($data['date'])))
            || ($data['kind'] === 'ledger' && isset($data['classification'])), 422, 'Filter does not match report type.');
        abort_if(isset($data['date']) && ($data['date'] < $data['from'] || $data['date'] > $data['to']), 422, 'Date falls outside the report range.');
        return $data;
    }

    public function index(Request $request, Hotel $hotel, TaxTransactionReportService $service): JsonResponse
    {
        $filter = $this->filters($request);
        if ($request->boolean('export')) {
            $membership=$request->user()->memberships()->where('hotel_id',$hotel->id)->where('is_active',true)->first();
            abort_unless($membership && in_array('reports.export', \App\Http\Middleware\EnsureHotelPermission::effectiveForMembership($membership),true),403);
        }
        return response()->json(['data' => $service->rows((int) $hotel->id, $filter, $request->boolean('export'))]);
    }

    public function show(Request $request, Hotel $hotel, string $transaction, TaxTransactionReportService $service): JsonResponse
    {
        return response()->json(['data' => $service->detail((int) $hotel->id, $this->filters($request), (int) $transaction)]);
    }
}
