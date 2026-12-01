<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Reservations\SandboxGatewayAccountingService;
use App\Models\Hotel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class GatewayAccountingPreviewController
{
    public function __construct(private SandboxGatewayAccountingService $service) {}

    private function response(array $data): JsonResponse
    {
        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }

    public function index(Hotel $hotel): JsonResponse
    {
        return $this->response($this->service->index($hotel));
    }

    public function store(Request $request, Hotel $hotel): JsonResponse
    {
        $data = $request->validate([
            'holdIds' => ['required', 'array', 'min:1', 'max:100'], 'holdIds.*' => ['required', 'uuid', 'distinct'],
            'reference' => ['required', 'string', 'min:6', 'max:120', 'regex:/\S/u'],
            'evidenceReference' => ['required', 'string', 'min:6', 'max:160', 'regex:/\S/u'],
            'netMinor' => ['required', 'integer', 'min:1', 'max:100000000000'],
        ]);
        return $this->response($this->service->prepare($hotel, (int) $request->user()->id, $data));
    }

    public function review(Request $request, Hotel $hotel, string $payout): JsonResponse
    {
        $data = $request->validate(['decision' => ['required', 'in:match,reject'], 'note' => ['required', 'string', 'min:8', 'max:500', 'regex:/\S/u']]);
        return $this->response($this->service->review($hotel, (int) $request->user()->id, $payout, $data['decision'], $data['note']));
    }
}
