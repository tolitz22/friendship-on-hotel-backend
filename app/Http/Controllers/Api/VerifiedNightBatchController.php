<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Models\Hotel;
use App\Services\Finance\VerifiedNightBatchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class VerifiedNightBatchController
{
    public function index(Request $request, Hotel $hotel, VerifiedNightBatchService $service): JsonResponse
    {
        $input = $request->validate(['action' => ['required', 'in:prepare,approve,recognize'],
            'after' => ['sometimes', 'integer', 'min:0']]);
        return response()->json(['data' => $service->queue((int) $hotel->id,
            (int) $request->user()->id, $input['action'], (int) ($input['after'] ?? 0))]);
    }

    public function store(Request $request, Hotel $hotel, VerifiedNightBatchService $service): JsonResponse
    {
        $input = $request->validate([
            'action' => ['required', 'in:prepare,approve,recognize'],
            'businessDate' => ['required', 'date_format:Y-m-d'],
            'acknowledged' => ['required', 'accepted'],
            'items' => ['required', 'array', 'min:1', 'max:'.VerifiedNightBatchService::LIMIT],
            'items.*.entryId' => ['required', 'integer', 'min:1', 'distinct'],
            'items.*.reviewToken' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
        ]);
        return response()->json(['data' => $service->execute((int) $hotel->id,
            (int) $request->user()->id, $input['businessDate'], $input['action'], $input['items'])]);
    }
}
