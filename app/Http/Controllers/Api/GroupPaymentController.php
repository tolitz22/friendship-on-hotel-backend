<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Reservations\GroupPaymentService;
use App\Models\Hotel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class GroupPaymentController
{
    public function __invoke(Request $request, Hotel $hotel, string $group, GroupPaymentService $service): JsonResponse
    {
        $data = $request->validate([
            'requestKey' => ['required', 'string', 'min:8', 'max:100'],
            'reference' => ['required', 'string', 'min:3', 'max:120', 'regex:/\\S/u'],
            'method' => ['required', 'in:cash,bank_transfer'],
            'amountMinor' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'shiftId' => ['required_if:method,cash', 'prohibited_unless:method,cash', 'integer', 'min:1'],
            'cashTenderedMinor' => ['required_with:changeGivenMinor', 'prohibited_unless:method,cash', 'integer', 'min:1', 'max:100000000000'],
            'changeGivenMinor' => ['required_with:cashTenderedMinor', 'prohibited_unless:method,cash', 'integer', 'min:0', 'max:100000000000'],
        ]);
        // Preserve the existing administrator restriction on bank evidence writes.
        if ($data['method'] === 'bank_transfer') {
            abort_unless($request->user()->tokenCan('hotel:write') && $request->user()->memberships()->where('hotel_id', $hotel->id)->where('role', 'admin')->where('is_active', true)->exists(), 403);
        }
        $result = $service->record($hotel, (int) $group, (int) $request->user()->id, $data);
        return response()->json(['data' => $result], $result['replayed'] ? 200 : 201);
    }
}
