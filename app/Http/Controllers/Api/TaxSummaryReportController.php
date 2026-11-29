<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Models\Hotel;
use App\Services\Finance\TaxSummaryReportService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class TaxSummaryReportController
{
    public function __invoke(Request $request, Hotel $hotel, TaxSummaryReportService $service): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        abort_if(CarbonImmutable::parse($data['from'])->addDays(365)->toDateString() < $data['to'],
            422, 'Select a reporting period of at most 366 days.');
        return response()->json(['data' => $service->report((int) $hotel->id, $data['from'], $data['to'])]);
    }
}
