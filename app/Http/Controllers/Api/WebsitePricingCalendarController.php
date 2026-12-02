<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Reservations\PublicBookingCatalogService;
use App\Domain\Reservations\WebsitePricingCalendarService;
use App\Models\Hotel;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class WebsitePricingCalendarController
{
    public function __construct(private WebsitePricingCalendarService $calendar) {}

    private function input(Request $request, Hotel $hotel): array
    {
        $data = $request->validate([
            'from' => ['required','date_format:Y-m-d'], 'to' => ['required','date_format:Y-m-d','after_or_equal:from'],
            'roomTypeId' => ['required','integer','min:1'], 'nights' => ['required','integer','min:1','max:31'],
            'adults' => ['required','integer','min:1','max:65535'], 'children' => ['required','integer','min:0','max:65535'],
            'websitePromoCode' => ['sometimes','string','regex:/^[A-Za-z0-9_-]{3,32}$/D'],
        ]);
        $zone = $hotel->timezone ?: 'Asia/Manila';
        $from = CarbonImmutable::parse($data['from'], $zone);
        $to = CarbonImmutable::parse($data['to'], $zone);
        $today = CarbonImmutable::today($zone);
        if ($to->gt($from->addDays(30)) || $from->lt($today->subDays(31)) || $to->gt($today->addDays(730))) {
            throw ValidationException::withMessages(['to' => ['Choose up to 31 dates within the supported calendar horizon.']]);
        }
        return $data;
    }

    public function publicCalendar(Request $request, string $slug, PublicBookingCatalogService $catalog): JsonResponse
    {
        $hotel = $catalog->resolve($slug);
        return response()->json(['data' => $this->calendar->calendar($hotel, $this->input($request, $hotel))])
            ->header('Cache-Control', 'private, no-store');
    }

    public function staffCalendar(Request $request, Hotel $hotel): JsonResponse
    {
        return response()->json(['data' => ['hotelId' => (string) $hotel->id, ...$this->calendar->calendar($hotel, $this->input($request, $hotel))]])
            ->header('Cache-Control', 'private, no-store');
    }
}
