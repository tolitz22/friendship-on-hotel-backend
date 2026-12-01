<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Reservations\PublicBookingCatalogService;
use App\Models\Hotel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class OnlineBookingPreviewController
{
    public function __construct(private PublicBookingCatalogService $catalog)
    {
    }

    private function response(mixed $data): JsonResponse
    {
        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }

    public function catalog(Hotel $hotel): JsonResponse
    {
        $types = $hotel->roomTypes()->orderBy('name')->get()->map(function ($room) use ($hotel): array {
            $rates = DB::table('room_rate_plans')->where('hotel_id', $hotel->id)->where('room_type_id', $room->id)
                ->where('is_active', true)->where('currency', $hotel->currency ?: 'PHP')->orderBy('id')->get(['id', 'name']);
            $selected = DB::table('online_booking_public_rates')->where('room_type_id', $room->id)->value('rate_plan_id');
            return ['id' => (string) $room->id, 'name' => $room->name,
                'visible' => (bool) DB::table('room_type_public_profiles')->where('room_type_id', $room->id)->value('visible'),
                'ratePlanId' => $selected === null ? null : (string) $selected,
                'rates' => $rates->map(fn ($rate) => ['id' => (string) $rate->id, 'name' => $rate->name])->all()];
        })->all();
        return $this->response(['hotelId' => (string) $hotel->id, 'types' => $types, 'profile' => $this->catalog->profile($hotel),
            'policy' => $this->catalog->policy($hotel)]);
    }

    public function rate(Request $request, Hotel $hotel, string $type): JsonResponse
    {
        $data = $request->validate(['ratePlanId' => ['present', 'nullable', 'integer', 'min:1']]);
        DB::transaction(function () use ($hotel, $type, $data, $request): void {
            $hotel = Hotel::whereKey($hotel->id)->lockForUpdate()->firstOrFail();
            $room = $hotel->roomTypes()->whereKey($type)->lockForUpdate()->firstOrFail();
            $before = DB::table('online_booking_public_rates')->where('room_type_id', $room->id)->value('rate_plan_id');
            if ($data['ratePlanId'] === null) {
                DB::table('online_booking_public_rates')->where('room_type_id', $room->id)->delete();
            } else {
                abort_unless(DB::table('room_rate_plans')->where('hotel_id', $hotel->id)->where('room_type_id', $room->id)
                    ->where('id', $data['ratePlanId'])->where('is_active', true)->where('currency', $hotel->currency ?: 'PHP')->exists(), 422, 'Select an active rate for this room.');
                DB::table('online_booking_public_rates')->updateOrInsert(['room_type_id' => $room->id],
                    ['rate_plan_id' => $data['ratePlanId'], 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('catalog_audit_logs')->insert(['hotel_id' => $hotel->id, 'actor_id' => $request->user()->id,
                'subject_type' => 'room_type', 'subject_id' => $room->id, 'changes_before' => json_encode(['websiteRatePlanId' => $before]),
                'changes_after' => json_encode(['websiteRatePlanId' => $data['ratePlanId']]), 'created_at' => now()]);
        }, 3);
        return $this->catalog($hotel);
    }

    public function availability(Request $request, Hotel $hotel): JsonResponse
    {
        return $this->response($this->catalog->availability($hotel, $request->validate(PublicBookingCatalogService::rules())));
    }

    public function quote(Request $request, Hotel $hotel): JsonResponse
    {
        return $this->response($this->catalog->quote($hotel, $request->validate(PublicBookingCatalogService::rules(true)), true));
    }
}
