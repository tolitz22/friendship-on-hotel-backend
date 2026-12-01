<?php

declare(strict_types=1);

namespace App\Domain\Reservations;

use App\Models\Hotel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class OnlineBookingPolicyService
{
    public const DEFAULTS = [
        'activationRequested' => false,
        'confirmationMode' => 'manual',
        'paymentMode' => 'pay_at_hotel',
        'advanceKind' => 'rate_plan',
        'advanceValue' => 0,
        'securityDepositMinor' => 0,
        'minimumLeadDays' => 0,
        'maximumLeadDays' => 365,
        'minimumNights' => 1,
        'maximumNights' => 31,
        'paymentHoldMinutes' => 15,
        'cancellationMode' => 'staff_only',
        'notifyStaff' => true,
    ];

    public function current(Hotel $hotel): array
    {
        $row = DB::table('online_booking_policy_versions')->where('hotel_id', $hotel->id)
            ->orderByDesc('revision')->first();

        return [
            ...self::DEFAULTS,
            ...($row === null ? [] : json_decode($row->settings, true, 512, JSON_THROW_ON_ERROR)),
            'revision' => (int) ($row?->revision ?? 0),
        ];
    }

    public function present(Hotel $hotel): array
    {
        return [
            ...$this->current($hotel),
            'hotelId' => (string) $hotel->id,
            'currency' => $hotel->currency ?: 'PHP',
            // Activation remains hard-disabled until the engine, payment and QA phases ship.
            'publicBookingEnabled' => false,
            'activationBlockers' => ['public_booking_engine_not_released'],
            'engineMaximumNights' => (int) config('booking.maximum_nights', 31),
        ];
    }

    public function save(Hotel $hotel, int $actor, array $input): array
    {
        return DB::transaction(function () use ($hotel, $actor, $input): array {
            $locked = Hotel::whereKey($hotel->id)->lockForUpdate()->firstOrFail();
            $before = $this->current($locked);
            abort_unless($before['revision'] === (int) $input['revision'], 409, 'Booking settings changed. Reload before saving.');
            $settings = array_intersect_key($input, self::DEFAULTS);
            foreach (['activationRequested', 'notifyStaff'] as $field) {
                $settings[$field] = (bool) $settings[$field];
            }
            foreach (['advanceValue', 'securityDepositMinor', 'minimumLeadDays', 'maximumLeadDays', 'minimumNights', 'maximumNights', 'paymentHoldMinutes'] as $field) {
                $settings[$field] = (int) $settings[$field];
            }

            $errors = [];
            if ($settings['maximumLeadDays'] < $settings['minimumLeadDays']) {
                $errors['maximumLeadDays'] = ['Maximum advance booking must be at least the minimum lead time.'];
            }
            if ($settings['maximumNights'] < $settings['minimumNights']
                || $settings['maximumNights'] > (int) config('booking.maximum_nights', 31)
                || $settings['minimumNights'] < (int) config('booking.minimum_nights', 1)) {
                $errors['maximumNights'] = ['Stay limits must fit the existing reservation engine limits.'];
            }
            $kind = $settings['advanceKind'];
            $value = $settings['advanceValue'];
            if (($kind === 'percent' && ($value < 1 || $value > 10000))
                || ($kind === 'fixed' && $value < 1)
                || (in_array($kind, ['rate_plan', 'first_night', 'full'], true) && $value !== 0)) {
                $errors['advanceValue'] = ['Enter a valid advance amount for the selected rule.'];
            }
            if ($settings['paymentMode'] === 'pay_at_hotel' && $kind !== 'rate_plan') {
                $errors['advanceKind'] = ['Pay at hotel uses the existing rate-plan policy, not an additional online advance.'];
            }
            if ($settings['paymentMode'] === 'online_required' && $kind === 'rate_plan') {
                $errors['advanceKind'] = ['Set a positive minimum advance rule when online payment is required.'];
            }
            if (($kind === 'fixed' || $settings['securityDepositMinor'] > 0) && ($locked->currency ?: 'PHP') !== 'PHP') {
                $errors['securityDepositMinor'] = ['Fixed collection amounts are currently supported only for PHP properties.'];
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }
            $revision = $before['revision'] + 1;
            DB::table('online_booking_policy_versions')->insert([
                'hotel_id' => $locked->id, 'revision' => $revision,
                'settings' => json_encode($settings, JSON_THROW_ON_ERROR),
                'created_by' => $actor, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('catalog_audit_logs')->insert([
                'hotel_id' => $locked->id, 'actor_id' => $actor, 'subject_type' => 'hotel', 'subject_id' => $locked->id,
                'changes_before' => json_encode(['onlineBookingPolicy' => json_encode($before, JSON_THROW_ON_ERROR)], JSON_THROW_ON_ERROR),
                'changes_after' => json_encode(['onlineBookingPolicy' => json_encode([...$settings, 'revision' => $revision], JSON_THROW_ON_ERROR)], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);

            return $this->present($locked);
        }, 3);
    }
}
