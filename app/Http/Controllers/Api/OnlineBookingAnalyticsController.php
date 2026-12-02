<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Reservations\OnlineBookingAnalyticsService;
use App\Domain\Reservations\PublicBookingCatalogService;
use App\Models\Hotel;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class OnlineBookingAnalyticsController
{
    public function __construct(private OnlineBookingAnalyticsService $analytics)
    {
    }

    private function publicHotel(string $slug, PublicBookingCatalogService $catalog): Hotel
    {
        abort_unless(config('booking.public_analytics_enabled', false), 404);
        $hotel = $catalog->resolve($slug);
        abort_unless(OnlineBookingAnalyticsService::enabled($hotel), 404);
        return $hotel;
    }

    private function tokenRules(): array
    {
        return ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'];
    }

    public function start(Request $request, string $slug, PublicBookingCatalogService $catalog): JsonResponse
    {
        $hotel = $this->publicHotel($slug, $catalog);
        $input = $request->validate([
            'sessionToken' => $this->tokenRules(),
            'consent' => ['required', 'accepted'],
            'source' => ['sometimes', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/D'],
            'medium' => ['sometimes', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/D'],
            'campaign' => ['sometimes', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/D'],
        ]);
        $this->analytics->start($hotel, $input);
        return response()->json(['data' => ['accepted' => true]])->header('Cache-Control', 'private, no-store');
    }

    public function event(Request $request, string $slug, PublicBookingCatalogService $catalog): JsonResponse
    {
        $hotel = $this->publicHotel($slug, $catalog);
        $input = $request->validate([
            'sessionToken' => $this->tokenRules(),
            'event' => ['required', 'in:availability_search,room_selection'],
        ]);
        $this->analytics->event($hotel, $input['sessionToken'], $input['event']);
        return response()->json(['data' => ['accepted' => true]])->header('Cache-Control', 'private, no-store');
    }

    public function link(Request $request, string $slug, PublicBookingCatalogService $catalog): JsonResponse
    {
        $hotel = $this->publicHotel($slug, $catalog);
        $input = $request->validate([
            'sessionToken' => $this->tokenRules(), 'holdId' => ['required', 'uuid'],
            'checkoutSecret' => $this->tokenRules(),
        ]);
        $this->analytics->linkHold($hotel, $input['sessionToken'], $input['holdId'], $input['checkoutSecret']);
        return response()->json(['data' => ['accepted' => true]])->header('Cache-Control', 'private, no-store');
    }

    public function forget(Request $request, string $slug): JsonResponse
    {
        // A visitor may withdraw even after tracking or publication is disabled.
        $input = $request->validate(['sessionToken' => $this->tokenRules()]);
        $id = \Illuminate\Support\Facades\DB::table('hotel_public_profiles')->where('slug', $slug)->value('hotel_id');
        if ($id !== null && ($hotel = Hotel::find($id)) !== null) {
            $this->analytics->forget($hotel, $input['sessionToken']);
        }
        return response()->json(['data' => ['accepted' => true]])->header('Cache-Control', 'private, no-store');
    }

    public function report(Request $request, Hotel $hotel): JsonResponse
    {
        $input = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $start = CarbonImmutable::parse($input['from'], 'UTC');
        if (CarbonImmutable::parse($input['to'], 'UTC')->gt($start->addDays(365))) {
            throw ValidationException::withMessages(['to' => ['Select at most 366 calendar days.']]);
        }
        return response()->json(['data' => $this->analytics->report($hotel, $input['from'], $input['to'])])
            ->header('Cache-Control', 'private, no-store');
    }
}
