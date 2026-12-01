<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Models\Hotel;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class PublicHotelProfileController
{
    private const RESERVED_SLUGS = ['admin', 'api', 'auth', 'bookings', 'hotels', 'login', 'public', 'settings', 'www'];

    public function show(Hotel $hotel): JsonResponse
    {
        return response()->json(['data' => $this->present($hotel, $this->row($hotel))])
            ->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, Hotel $hotel): JsonResponse
    {
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:0'],
            'slug' => ['present', 'nullable', 'string', 'min:3', 'max:80',
                'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', Rule::notIn(self::RESERVED_SLUGS),
                Rule::unique('hotel_public_profiles', 'slug')->ignore($hotel->id, 'hotel_id')],
            'publicName' => ['present', 'nullable', 'string', 'min:2', 'max:120'],
            'description' => ['present', 'nullable', 'string', 'max:5000'],
            'address' => ['present', 'nullable', 'string', 'max:300'],
            'contactEmail' => ['present', 'nullable', 'email', 'max:255'],
            'contactPhone' => ['present', 'nullable', 'string', 'max:40'],
            'checkInTime' => ['required', 'date_format:H:i'],
            'checkOutTime' => ['required', 'date_format:H:i'],
            'publicationReady' => ['required', 'boolean'],
        ]);

        if ($data['publicationReady']) {
            foreach (['slug', 'publicName', 'description', 'address'] as $field) {
                if (trim((string) $data[$field]) === '') {
                    throw ValidationException::withMessages([$field => ['Complete this field before marking the profile ready.']]);
                }
            }
            if (trim((string) $data['contactEmail']) === '' && trim((string) $data['contactPhone']) === '') {
                throw ValidationException::withMessages(['contactEmail' => ['Provide a public email address or phone number.']]);
            }
        }

        try {
            DB::transaction(function () use ($request, $hotel, $data): void {
                Hotel::whereKey($hotel->id)->lockForUpdate()->firstOrFail();
                $row = $this->row($hotel);
                $before = $this->present($hotel, $row);
                abort_unless((int) $data['revision'] === $before['revision'], 409,
                    'This profile was changed by another session. Reload before saving.');
                $values = [
                    'slug' => $data['slug'],
                    'public_name' => $data['publicName'],
                    'description' => $data['description'],
                    'address' => $data['address'],
                    'contact_email' => $data['contactEmail'],
                    'contact_phone' => $data['contactPhone'],
                    'check_in_time' => $data['checkInTime'],
                    'check_out_time' => $data['checkOutTime'],
                    'publication_ready' => (bool) $data['publicationReady'],
                    'revision' => $before['revision'] + 1,
                    'updated_at' => now(),
                ];
                if ($row === null) {
                    DB::table('hotel_public_profiles')->insert(['hotel_id' => $hotel->id, 'created_at' => now(), ...$values]);
                } else {
                    DB::table('hotel_public_profiles')->where('hotel_id', $hotel->id)->update($values);
                }
                $after = $this->present($hotel, $this->row($hotel));
                DB::table('catalog_audit_logs')->insert([
                    'hotel_id' => $hotel->id,
                    'actor_id' => $request->user()->id,
                    'subject_type' => 'hotel',
                    'subject_id' => $hotel->id,
                    'changes_before' => json_encode(['publicProfile' => $before], JSON_THROW_ON_ERROR),
                    'changes_after' => json_encode(['publicProfile' => $after], JSON_THROW_ON_ERROR),
                    'created_at' => now(),
                ]);
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            // The database is the final arbiter when two properties save the same slug.
            if ($data['slug'] !== null && DB::table('hotel_public_profiles')->where('slug', $data['slug'])->where('hotel_id', '!=', $hotel->id)->exists()) {
                throw ValidationException::withMessages(['slug' => ['This website slug is already in use.']]);
            }
            throw $e;
        }

        return $this->show($hotel);
    }

    private function row(Hotel $hotel): ?object
    {
        return DB::table('hotel_public_profiles')->where('hotel_id', $hotel->id)->first();
    }

    private function present(Hotel $hotel, ?object $row): array
    {
        return [
            'hotelId' => (string) $hotel->id,
            'slug' => $row?->slug,
            'publicName' => $row?->public_name,
            'description' => $row?->description,
            'address' => $row?->address,
            'contactEmail' => $row?->contact_email,
            'contactPhone' => $row?->contact_phone,
            'checkInTime' => $row?->check_in_time ?? '14:00',
            'checkOutTime' => $row?->check_out_time ?? '12:00',
            'publicationReady' => (bool) ($row?->publication_ready ?? false),
            // Readiness is an editorial flag, not permission to expose public routes.
            'publicAccessEnabled' => false,
            'revision' => (int) ($row?->revision ?? 0),
        ];
    }
}
