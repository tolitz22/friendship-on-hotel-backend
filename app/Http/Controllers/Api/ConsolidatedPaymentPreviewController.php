<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Reservations\FolioAccountingService;
use App\Models\Hotel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Domain\Reservations\ConsolidatedPaymentPlanner;

final class ConsolidatedPaymentPreviewController
{
    public function __invoke(Request $request, Hotel $hotel, string $booking, FolioAccountingService $accounting): JsonResponse
    {
        $input = $request->validate([
            'amountMinor' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/'],
        ]);
        return response()->json($this->plan($hotel, $booking, $accounting, $input))
            ->header('Cache-Control', 'private, no-store');
    }

    // Retain the existing callable boundary for legacy consumers.
    public function plan(Hotel $hotel, string $booking, FolioAccountingService $accounting, array $input): array
    {
        return app(ConsolidatedPaymentPlanner::class)->plan($hotel, $booking, $accounting, $input);
    }
}
