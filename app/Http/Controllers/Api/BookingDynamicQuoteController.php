<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Reservations\BookingDynamicQuoteService;
use App\Domain\Reservations\StayPeriod;
use App\Models\Hotel;
use App\Services\Finance\BookingTaxPreviewService;
use App\Services\Finance\BookingTaxChargePlan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class BookingDynamicQuoteController
{
    public function quote(Request $request, Hotel $hotel, BookingDynamicQuoteService $service): JsonResponse
    {
        abort_unless(config('booking.dynamic_pricing_enabled', false), 404);
        $input = $request->validate([
            'roomTypeId' => ['required', 'integer', 'min:1'],
            'ratePlanId' => ['required', 'integer', 'min:1'],
            'checkIn' => ['required', 'date_format:Y-m-d'],
            'checkOut' => ['required', 'date_format:Y-m-d', 'after:checkIn'],
            'corporateCode' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/', 'prohibits:promoCode'],
            'promoCode' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/', 'prohibits:corporateCode'],
        ]);
        $quote = $service->quote($hotel, (int) $input['roomTypeId'], (int) $input['ratePlanId'],
            new StayPeriod($input['checkIn'], $input['checkOut']), $input['corporateCode'] ?? null, $input['promoCode'] ?? null);
        // Attach after token generation: preview is not a booked charge or a quote-token input.
        if ($request->boolean('includeTaxPreview')) {
            $quote['taxPreview'] = app(BookingTaxPreviewService::class)->preview((int) $hotel->id, $quote);
            if ($quote['taxPreview']['status'] === 'available') {
                try {
                    $planner = app(BookingTaxChargePlan::class);
                    $plan = $planner->build($quote, $quote['taxPreview']);
                    $quote['taxChargePlan'] = [
                        'activationStatus' => 'staged',
                        'writesEnabled' => false,
                        'reviewToken' => $planner->reviewToken((int) $hotel->id, $quote, $plan),
                        'plan' => $plan,
                    ];
                } catch (\InvalidArgumentException $exception) {
                    $quote['taxChargePlan'] = ['activationStatus' => 'blocked', 'writesEnabled' => false];
                }
            }
        }
        return response()->json(['data' => $quote]);
    }
}
