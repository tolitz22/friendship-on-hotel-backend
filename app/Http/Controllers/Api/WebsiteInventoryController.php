<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Reservations\WebsiteInventoryService;
use App\Models\Hotel;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class WebsiteInventoryController
{
    public function __construct(private WebsiteInventoryService $inventory) {}

    private function range(Request $request, array $extra = []): array
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            ...$extra,
        ]);
        if (CarbonImmutable::parse($data['to'])->gt(CarbonImmutable::parse($data['from'])->addDays(30))) {
            throw ValidationException::withMessages(['to' => ['Select at most 31 calendar dates.']]);
        }
        return $data;
    }

    public function index(Request $request, Hotel $hotel, string $type): JsonResponse
    {
        $data = $this->range($request);
        return response()->json(['data' => $this->inventory->calendar($hotel, (int) $type, $data['from'], $data['to'])])
            ->header('Cache-Control', 'private, no-store');
    }

    public function save(Request $request, Hotel $hotel, string $type): JsonResponse
    {
        $data = $this->range($request, [
            'expectedRevisions' => ['required', 'array', 'max:31'], 'expectedRevisions.*' => ['required', 'integer', 'min:0', 'max:2147483646'],
            'rules' => ['required', 'array:websiteLimit,staffReserve,stopSell,closedArrival,closedDeparture,minNights,maxNights,sameDayCutoff'],
            'rules.websiteLimit' => ['present','nullable','integer','min:0','max:65535'],
            'rules.staffReserve' => ['required','integer','min:0','max:65535'],
            'rules.stopSell' => ['required','boolean'], 'rules.closedArrival' => ['required','boolean'], 'rules.closedDeparture' => ['required','boolean'],
            'rules.minNights' => ['present','nullable','integer','min:1','max:31'],
            'rules.maxNights' => ['present','nullable','integer','min:1','max:31'],
            'rules.sameDayCutoff' => ['present','nullable','date_format:H:i'],
        ]);
        $rules = $data['rules'];
        if ($rules['minNights'] !== null && $rules['maxNights'] !== null && $rules['minNights'] > $rules['maxNights']) {
            throw ValidationException::withMessages(['rules.maxNights' => ['Maximum nights must not be less than minimum nights.']]);
        }
        return response()->json(['data' => $this->inventory->save($hotel, (int) $request->user()->id, (int) $type, $data)])
            ->header('Cache-Control', 'private, no-store');
    }
}
