<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Reservations\ReservationBookingService;
use App\Domain\Reservations\BookingSource;
use Illuminate\Validation\Rule;
use App\Domain\Reservations\ReservationStayLifecycleService;
use App\Models\Hotel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;

final class ReservationBookingController
{
    public function store(Request $request, Hotel $hotel, ReservationBookingService $bookings): JsonResponse
    {
        $data = Validator::make($request->all(), [
            'idempotencyKey' => ['required', 'string', 'min:8', 'max:100'],
            'bookingSource' => ['sometimes', 'required', 'string', Rule::in(BookingSource::STAFF)],
            'complimentary' => ['sometimes', 'required', 'array:reason,remarks'],
            'complimentary.reason' => ['required_with:complimentary', 'string', 'max:120'],
            'complimentary.remarks' => ['nullable', 'string', 'max:1000'],
            'guestId' => ['required', 'integer', 'min:1'],
            'roomTypeId' => ['required', 'integer', 'min:1'],
            'assignedRoomId' => ['sometimes', 'required', 'integer', 'min:1'],
            'ratePlanId' => ['sometimes', 'integer', 'min:1'],
            'taxReviewToken' => ['sometimes', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'dynamicQuoteToken' => ['sometimes', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'corporateCode' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/', 'prohibits:promoCode'],
            'promoCode' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/', 'prohibits:corporateCode'],
            'paymentPlan' => ['sometimes', 'array:advanceMinor,advanceTiming,securityMinor', 'required_array_keys:advanceMinor,advanceTiming,securityMinor'],
            'paymentPlan.advanceMinor' => ['required_with:paymentPlan', 'integer', 'min:0', 'max:100000000'],
            'paymentPlan.advanceTiming' => ['required_with:paymentPlan', 'in:after_booking,check_in'],
            'paymentPlan.securityMinor' => ['required_with:paymentPlan', 'integer', 'min:0', 'max:100000000'],
            'checkIn' => ['required', 'date_format:Y-m-d'],
            'checkOut' => ['required', 'date_format:Y-m-d', 'after:checkIn'],
        ])->validate();

        abort_if((isset($data['corporateCode']) || isset($data['promoCode'])) && ! isset($data['dynamicQuoteToken']), 422, 'Review a dynamic quote before using an eligibility code.');
        $create = function () use ($bookings, $hotel, $request, $data): JsonResponse {
            $result = $bookings->create($hotel, (int) $request->user()->id, $data);
            return response()->json(['data' => $result], $result['idempotentReplay'] ? 200 : 201);
        };

        if (isset($data['assignedRoomId'])) {
            return app(\App\Http\Middleware\EnsureHotelPermission::class)->handle(
                $request, $create, 'booking.assign_room'
            );
        }

        return $create();
    }

    public function checkIn(Request $request, Hotel $hotel, string $booking, ReservationStayLifecycleService $lifecycle): JsonResponse
    {
        return response()->json(['data' => $this->transitionBooking(
            $hotel, (int) $request->user()->id, (int) $booking, 'check_in', $lifecycle
        )]);
    }

    public function checkOut(Request $request, Hotel $hotel, string $booking, ReservationStayLifecycleService $lifecycle): JsonResponse
    {
        $input = $request->validate(['confirmedDepartureAt' => ['nullable', 'date_format:Y-m-d\TH:i']]);
        return response()->json(['data' => $this->transitionBooking(
            $hotel, (int) $request->user()->id, (int) $booking, 'check_out', $lifecycle,
            $input['confirmedDepartureAt'] ?? null
        )]);
    }

    /**
     * A front-desk lifecycle action applies to the whole linked booking.
     * Each room still runs the existing inventory, settlement and audit rules.
     */
    private function transitionBooking(Hotel $hotel, int $actor, int $booking, string $operation, ReservationStayLifecycleService $lifecycle, ?string $departure = null): array
    {
        return DB::transaction(function () use ($hotel, $actor, $booking, $operation, $lifecycle, $departure): array {
            \App\Services\PlatformHotelAccess::requireWritable(\App\Services\PlatformHotelAccess::lock((int) $hotel->id));
            DB::table('hotels')->where('id', $hotel->id)->lockForUpdate()->firstOrFail();
            $group = DB::table('group_reservation_members')->where('hotel_id', $hotel->id)
                ->where('reservation_record_id', $booking)->value('group_reservation_id');
            if ($group === null) {
                return $lifecycle->transition($hotel, $actor, $booking, $operation, confirmedDepartureAt: $departure);
            }
            $ids = DB::table('group_reservation_members')->where('hotel_id', $hotel->id)
                ->where('group_reservation_id', $group)->orderBy('reservation_record_id')->pluck('reservation_record_id');
            $records = DB::table('reservation_records')->where('hotel_id', $hotel->id)
                ->whereIn('id', $ids)->orderBy('id')->get();
            abort_unless($records->count() === $ids->count() && $records->contains(fn ($row) => (int) $row->id === $booking), 409, 'Linked booking records need reconciliation.');
            $expected = $operation === 'check_in' ? 'confirmed' : 'checked_in';
            $next = $operation === 'check_in' ? 'checked_in' : 'checked_out';
            abort_unless($records->every(fn ($row) => in_array($row->lifecycle_state, [$expected, $next], true)), 409,
                'All linked rooms must be eligible for this booking action.');
            abort_unless($records->contains(fn ($row) => $row->lifecycle_state === $expected), 409, 'The booking is already in the requested state.');
            if ($operation === 'check_out') {
                // Preflight every room before any lifecycle, keycard or turnover mutation.
                $consolidated = app(\App\Domain\Reservations\ConsolidatedCheckoutPolicy::class);
                $simplified = app(\App\Domain\Reservations\SimplifiedCashCheckoutPolicy::class);
                foreach ($records as $row) {
                    try {
                        // Match the room lifecycle's policy selection. Legacy drawer
                        // receipts may qualify for operational checkout before shift
                        // reconciliation, even at a property requiring independent
                        // review for final financial settlement.
                        if (!$consolidated->hasConsolidatedCollection($hotel, (int) $row->id)
                            && $simplified->enabled()) {
                            $simplified->requireEligible($hotel, (int) $row->id);
                        } else {
                            $consolidated->requirePaid($hotel, (int) $row->id);
                        }
                    } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
                        abort($exception->getStatusCode(), $row->reference.': '.$exception->getMessage());
                    }
                }
            }
            $selected = null;
            $results = [];
            foreach ($records as $row) {
                $result = $row->lifecycle_state === $next
                    ? ['id' => (string) $row->id, 'reference' => $row->reference, 'status' => $next,
                        'assignedRoomId' => $row->assigned_room_id === null ? null : (string) $row->assigned_room_id,
                        'earlyDeparture' => false]
                    : $lifecycle->transition($hotel, $actor, (int) $row->id, $operation, confirmedDepartureAt: $departure);
                $results[] = $result;
                if ((int) $row->id === $booking) $selected = $result;
            }
            return [...$selected, 'groupId' => (string) $group, 'rooms' => $results];
        }, 3);
    }

    public function noShow(Request $request, Hotel $hotel, string $booking, ReservationBookingService $bookings): JsonResponse
    {
        return response()->json(['data' => $this->releaseBooking(
            $hotel, (int) $request->user()->id, (int) $booking, $bookings, 'no_show'
        )]);
    }

    public function cancelDirect(Request $request, Hotel $hotel, string $booking, ReservationBookingService $bookings): JsonResponse
    {
        return response()->json(['data' => $this->releaseBooking(
            $hotel, (int) $request->user()->id, (int) $booking, $bookings, 'cancelled', true
        )]);
    }

    public function cancel(Request $request, Hotel $hotel, string $booking, ReservationBookingService $bookings): JsonResponse
    {
        return response()->json(['data' => $this->releaseBooking(
            $hotel, (int) $request->user()->id, (int) $booking, $bookings, 'cancelled'
        )]);
    }

    /**
     * Release all linked rooms in one transaction, without bypassing
     * per-room cancellation, no-show or financial disposition guards.
     */
    private function releaseBooking(Hotel $hotel, int $actor, int $booking, ReservationBookingService $bookings, string $target, bool $direct = false): array
    {
        return DB::transaction(function () use ($hotel, $actor, $booking, $bookings, $target, $direct): array {
            app(\App\Domain\Reservations\ReadinessWriteGuard::class)->lockHotel($hotel);
            $group = DB::table('group_reservation_members')->where('hotel_id', $hotel->id)
                ->where('reservation_record_id', $booking)->value('group_reservation_id');
            $ids = $group === null ? collect([$booking]) : DB::table('group_reservation_members')
                ->where('hotel_id', $hotel->id)->where('group_reservation_id', $group)
                ->orderBy('reservation_record_id')->pluck('reservation_record_id');
            $records = DB::table('reservation_records')->where('hotel_id', $hotel->id)
                ->whereIn('id', $ids)->orderBy('id')->get();
            abort_unless($records->contains(fn ($row) => (int) $row->id === $booking), 404);
            abort_unless($records->count() === $ids->count(), 409, 'Linked booking records need reconciliation.');
            abort_unless($records->every(fn ($row) => in_array($row->lifecycle_state, ['confirmed', $target], true)),
                409, 'All linked rooms must be confirmed or already in the requested state.');
            // Preserve strict retry behavior for the original non-direct endpoints.
            abort_if(!$direct && !$records->contains(fn ($row) => $row->lifecycle_state === 'confirmed'),
                409, 'The booking is already in the requested state.');

            $selected = null;
            $results = [];
            foreach ($records as $row) {
                $id = (int) $row->id;
                $priced = DB::table('reservation_folios')->where('hotel_id', $hotel->id)
                    ->where('reservation_record_id', $id)->exists();
                if ($row->lifecycle_state === $target) {
                    $result = ['id' => (string) $id, 'status' => $target];
                    if ($target === 'cancelled') $result['alreadyCancelled'] = true;
                    if ($target === 'no_show') $result['financialReviewRequired'] = $priced;
                } elseif ($direct && $priced) {
                    $result = app(\App\Domain\Reservations\FolioAccountingService::class)->cancelUnpaidPriced($hotel, $id, $actor);
                } else {
                    $result = $bookings->cancel($hotel, $actor, $id, $target === 'no_show');
                }
                $results[] = $result;
                if ($id === $booking) $selected = $result;
            }
            if ($group === null) return $selected;
            $result = [...$selected, 'groupId' => (string) $group, 'rooms' => $results];
            if ($target === 'no_show') {
                $result['financialReviewRequired'] = collect($results)->contains(fn ($room) => $room['financialReviewRequired'] ?? false);
            }
            return $result;
        }, 3);
    }
}
