<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Audit\BusinessAuditReader;
use App\Models\Hotel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class BusinessAuditController
{
    public function __invoke(Request $request, Hotel $hotel): JsonResponse
    {
        $reader = app(BusinessAuditReader::class);
        $categories = $reader->categories();
        $input = $request->validate([
            'category' => ['sometimes', Rule::in($categories)],
            'days' => ['sometimes', 'integer', 'min:1', 'max:90'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'cursor' => ['sometimes', 'string', 'max:1000'],
        ]);
        $result = $reader->read($hotel, $input);

        if ($result === null) {
            return response()->json([
                'message' => 'The selected audit sources are temporarily unavailable.',
                'code' => 'AUDIT_SOURCES_UNAVAILABLE',
            ], 503);
        }

        return response()->json($result);
    }
}
