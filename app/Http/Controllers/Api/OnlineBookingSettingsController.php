<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Reservations\OnlineBookingPolicyService;
use App\Models\Hotel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class OnlineBookingSettingsController
{
    public function show(Hotel $hotel, OnlineBookingPolicyService $policies): JsonResponse
    {
        return response()->json(['data' => $policies->present($hotel)])->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, Hotel $hotel, OnlineBookingPolicyService $policies): JsonResponse
    {
        $input = $request->validate([
            'revision' => ['required', 'integer', 'min:0'],
            'activationRequested' => ['required', 'boolean'],
            'confirmationMode' => ['required', 'in:manual,automatic'],
            'paymentMode' => ['required', 'in:pay_at_hotel,online_required,guest_choice'],
            'advanceKind' => ['required', 'in:rate_plan,fixed,percent,first_night,full'],
            'advanceValue' => ['required', 'integer', 'min:0', 'max:100000000'],
            'securityDepositMinor' => ['required', 'integer', 'min:0', 'max:100000000'],
            'minimumLeadDays' => ['required', 'integer', 'min:0', 'max:365'],
            'maximumLeadDays' => ['required', 'integer', 'min:0', 'max:730'],
            'minimumNights' => ['required', 'integer', 'min:1', 'max:365'],
            'maximumNights' => ['required', 'integer', 'min:1', 'max:365'],
            'paymentHoldMinutes' => ['required', 'integer', 'min:5', 'max:60'],
            'cancellationMode' => ['required', 'in:staff_only,request,within_free_window'],
            'notifyStaff' => ['required', 'boolean'],
        ]);

        return response()->json(['data' => $policies->save($hotel, (int) $request->user()->id, $input)])
            ->header('Cache-Control', 'private, no-store');
    }
}
