<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Reservations\PublicBookingCatalogService;
use App\Domain\Reservations\WebsitePromotionService;
use App\Models\Hotel;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class WebsitePromotionController
{
    public function __construct(private WebsitePromotionService $promotions) {}

    public function index(Request $request, Hotel $hotel): JsonResponse
    {
        $data = $request->validate(['from' => ['required','date_format:Y-m-d'], 'to' => ['required','date_format:Y-m-d','after_or_equal:from']]);
        if (CarbonImmutable::parse($data['to'], 'UTC')->gt(CarbonImmutable::parse($data['from'], 'UTC')->addDays(365))) {
            throw ValidationException::withMessages(['to' => ['Select at most 366 days.']]);
        }
        return response()->json(['data' => $this->promotions->report($hotel, $data['from'], $data['to'])])->header('Cache-Control','private, no-store');
    }

    public function store(Request $request, Hotel $hotel): JsonResponse
    {
        $input = $request->validate([
            'code' => ['required','string','regex:/^[A-Za-z0-9_-]{3,32}$/D'],
            'name' => ['required','string','max:100'], 'kind' => ['required','in:percent,fixed'],
            'value' => ['required','integer','min:1','max:100000000'],
            'startsOn' => ['required','date_format:Y-m-d'], 'endsOn' => ['required','date_format:Y-m-d','after_or_equal:startsOn'],
            'minimumNights' => ['required','integer','min:1','max:31'], 'maxRedemptions' => ['nullable','integer','min:1','max:100000'],
            'roomTypeIds' => ['present','array','max:100'], 'roomTypeIds.*' => ['integer','min:1','distinct'],
            'publicOffer' => ['required','boolean'],
        ]);
        if ($input['kind'] === 'percent' && $input['value'] > 9000) {
            throw ValidationException::withMessages(['value' => ['Percentage discounts cannot exceed 90%.']]);
        }
        $this->promotions->create($hotel, (int) $request->user()->id, $input);
        return response()->json(['data' => ['saved' => true]], 201);
    }

    public function retire(Request $request, Hotel $hotel, string $promotion): JsonResponse
    {
        $this->promotions->retire($hotel, (int) $request->user()->id, (int) $promotion);
        return response()->json(['data' => ['saved' => true]]);
    }

    public function offers(string $slug, PublicBookingCatalogService $catalog): JsonResponse
    {
        $hotel = $catalog->resolve($slug);
        return response()->json(['data' => $this->promotions->offers($hotel)])->header('Cache-Control','no-store');
    }
}
