<?php

namespace App\Http\Controllers\Api;

use App\Models\Hotel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class HotelController
{
    public function index(Request $request): JsonResponse
    {
        $hotels = $request->user()->memberships()
            ->where('is_active', true)
            ->with('hotel:id,name,timezone,currency')
            ->get()
            ->map(fn ($membership): array => [
                'id' => (string) $membership->hotel_id,
                'name' => $membership->hotel->name,
                'timeZone' => $membership->hotel->timezone,
                'currency' => $membership->hotel->currency,
                'role' => $membership->role,
            ])->values();

        return response()->json(['data' => $hotels]);
    }

    public function update(Request $request, Hotel $hotel): JsonResponse
    {
        $attributes = Validator::make($request->all(), [
            'name' => ['sometimes', 'required', 'string', 'min:2', 'max:120'],
            'address' => ['sometimes', 'nullable', 'string', 'max:300'],
            'contactEmail' => ['sometimes', 'nullable', 'email', 'max:255'],
            'contactPhone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'requireIndependentPaymentReview' => ['sometimes', 'boolean'],
        ])->validate();

        DB::transaction(function () use ($request, $hotel, $attributes): void {
            $locked = Hotel::whereKey($hotel->id)->lockForUpdate()->firstOrFail();
            $before = [
                'name' => $locked->name,
                'address' => $locked->address,
                'contactEmail' => $locked->contact_email,
                'contactPhone' => $locked->contact_phone,
                'requireIndependentPaymentReview' => (bool) $locked->require_independent_payment_review,
            ];
            $values = [];
            foreach (['name', 'address', 'contactEmail', 'contactPhone'] as $field) {
                if (!array_key_exists($field, $attributes)) continue;
                $value = is_string($attributes[$field]) ? trim($attributes[$field]) : null;
                if ($field === 'name' && ($value === null || strlen($value) < 2)) {
                    throw ValidationException::withMessages(['name' => ['Enter a hotel name with at least two characters.']]);
                }
                $values[$field] = $value === '' ? null : $value;
            }
            if (array_key_exists('requireIndependentPaymentReview', $attributes)) {
                $values['requireIndependentPaymentReview'] = (bool) $attributes['requireIndependentPaymentReview'];
            }
            $after = [...$before, ...$values];
            if ($before === $after) return;

            $locked->name = $after['name'];
            $locked->address = $after['address'];
            $locked->contact_email = $after['contactEmail'];
            $locked->contact_phone = $after['contactPhone'];
            $locked->require_independent_payment_review = $after['requireIndependentPaymentReview'];
            $locked->save();

            DB::table('catalog_audit_logs')->insert([
                'hotel_id' => $hotel->id,
                'actor_id' => $request->user()->id,
                'subject_type' => 'hotel',
                'subject_id' => $hotel->id,
                'changes_before' => json_encode($before, JSON_THROW_ON_ERROR),
                'changes_after' => json_encode($after, JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
        }, 3);

        return $this->show($hotel->refresh());
    }

    public function logo(Request $request, Hotel $hotel): JsonResponse
    {
        return response()->json(['data' => $hotel->logo_data]);
    }

    public function updateLogo(Request $request, Hotel $hotel): JsonResponse
    {
        $validated = $request->validate(['logo' => ['present', 'nullable', 'string', 'max:699100']]);
        $logo = $validated['logo'];
        if ($logo !== null) {
            if (!preg_match('~^data:image/(png|jpeg|webp);base64,([A-Za-z0-9+/=]+)$~D', $logo, $matches)) {
                throw ValidationException::withMessages(['logo' => ['Choose a PNG, JPEG or WebP image.']]);
            }
            $bytes = base64_decode($matches[2], true);
            $info = $bytes === false ? false : @getimagesizefromstring($bytes);
            if (!$info || strlen($bytes) > 524288 || $info['mime'] !== 'image/'.$matches[1] || $info[0] > 2048 || $info[1] > 2048) {
                throw ValidationException::withMessages(['logo' => ['Logo must be a valid image up to 512 KB and 2048 pixels per side.']]);
            }
            $logo = 'data:'.$info['mime'].';base64,'.base64_encode($bytes);
        }
        DB::transaction(function () use ($request, $hotel, $logo): void {
            $locked = Hotel::whereKey($hotel->id)->lockForUpdate()->firstOrFail();
            if ($locked->logo_data === $logo) return;
            $before = $locked->logo_data === null ? null : hash('sha256', $locked->logo_data);
            $locked->logo_data = $logo;
            $locked->save();
            DB::table('catalog_audit_logs')->insert([
                'hotel_id' => $hotel->id, 'actor_id' => $request->user()->id,
                'subject_type' => 'hotel', 'subject_id' => $hotel->id,
                'changes_before' => json_encode(['logoHash' => $before], JSON_THROW_ON_ERROR),
                'changes_after' => json_encode(['logoHash' => $logo === null ? null : hash('sha256', $logo)], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
        }, 3);
        return response()->json(['data' => $logo]);
    }

    public function show(Hotel $hotel): JsonResponse
    {
        return response()->json(['data' => [
            'id' => (string) $hotel->id,
            'name' => $hotel->name,
            'timeZone' => $hotel->timezone,
            'currency' => $hotel->currency,
            'address' => $hotel->address,
            'contactEmail' => $hotel->contact_email,
            'contactPhone' => $hotel->contact_phone,
            'requireIndependentPaymentReview' => (bool) $hotel->require_independent_payment_review,
        ]]);
    }
}
