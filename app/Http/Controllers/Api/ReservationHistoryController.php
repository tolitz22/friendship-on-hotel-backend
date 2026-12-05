<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Reservations\ReservationHistoryReader;
use App\Models\Hotel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ReservationHistoryController
{
    public function __invoke(Request $request, Hotel $hotel, string $booking): JsonResponse
    {
        $input = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        return response()->json(app(ReservationHistoryReader::class)->read($hotel, $booking, (int) ($input['per_page'] ?? 20)));
    }
}
