<?php

declare(strict_types=1);

namespace App\Domain\Reservations;

use App\Models\Hotel;
use App\Services\Finance\BookingTaxChargeActivation;
use App\Services\Finance\BookingTaxPreviewService;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class ReservationExtensionService
{
    public function extend(Hotel $hotel, int $actor, int $bookingId, array $input): array
    {
        return DB::transaction(function () use ($hotel, $actor, $bookingId, $input): array {
            app(ReadinessWriteGuard::class)->lockHotel($hotel);
            $booking = $hotel->reservationRecords()->whereKey($bookingId)->lockForUpdate()->firstOrFail();
            $comp = (bool) ($booking->is_complimentary ?? false);
            if ($comp) {
                abort_unless(config('booking.complimentary_enabled', false), 403, 'Complimentary booking is not enabled.');
                abort_unless(DB::table('hotel_memberships')->where('hotel_id', $hotel->id)
                    ->where('user_id', $actor)->where('role', 'admin')->where('is_active', true)->exists(), 403,
                    'Only an active hotel administrator can authorize additional complimentary nights.');
                abort_if(app(BookingTaxChargeActivation::class)->requested((int) $hotel->id), 409,
                    'Complimentary extensions with live tax posting require accounting support.');
            }
            $today = now($hotel->timezone ?: 'Asia/Manila')->toDateString();
            $departure = $booking->check_out->toDateString();
            if ($booking->lifecycle_state !== 'checked_in' || $booking->assigned_room_id === null) {
                throw new HttpException(409, 'A checked-in booking with an assigned room is required.');
            }
            if ($input['expectedCheckOut'] !== $departure) {
                throw new HttpException(409, 'The departure date changed. Reload the booking and check the current dates.');
            }
            if ($input['checkOut'] <= max($departure, $today)) {
                throw new HttpException(422, 'Choose a new departure after today and the current departure date.');
            }

            DB::table('room_types')->where('hotel_id', $hotel->id)
                ->where('id', $booking->room_type_id)->lockForUpdate()->firstOrFail();
            $folioService = app(FolioAccountingService::class);
            $folio = $folioService->findFolio($hotel, $bookingId, true);
            $folioService->assertNotSigned($hotel, $folio);
            $firstOpenDate = DB::table('financial_business_clocks')->where('hotel_id', $hotel->id)
                ->lockForUpdate()->first()?->business_date;
            $closedNight = DB::table('financial_day_closes')->where('hotel_id', $hotel->id)
                ->where('status', 'completed')->where('business_date', '>=', $departure)
                ->where('business_date', '<', $input['checkOut'])->exists();
            if ($closedNight || ($firstOpenDate !== null && $departure < $firstOpenDate)) {
                throw new HttpException(409, 'The extension includes a closed business date. Ask finance to review the missed nights.');
            }

            $inventory = app(RoomInventoryService::class);
            $stay = $inventory->stay($departure, $input['checkOut']);
            if (! $inventory->availability($hotel, (int) $booking->room_type_id, $stay)['canBook']) {
                throw new HttpException(409, 'The room type has no inventory for one or more added nights.');
            }
            $roomConflict = DB::table('reservation_records')->where('hotel_id', $hotel->id)
                ->where('assigned_room_id', $booking->assigned_room_id)->where('id', '!=', $bookingId)
                ->where(function ($query) use ($stay): void {
                    $query->where('lifecycle_state', 'checked_in')
                        ->orWhere(function ($overlap) use ($stay): void {
                            $overlap->where('check_in', '<', $stay->departure)->where('check_out', '>', $stay->arrival)
                                ->where(fn ($status) => $status->whereNull('lifecycle_state')
                                    ->orWhereNotIn('lifecycle_state', config('booking.released_states', ['cancelled', 'checked_out', 'no_show'])));
                        });
                })->exists();
            $blocked = DB::table('room_inventory_blocks')->where('hotel_id', $hotel->id)
                ->where('room_id', $booking->assigned_room_id)->where('is_active', true)
                ->where('check_in', '<', $stay->departure)->where('check_out', '>', $stay->arrival)->exists();
            if ($roomConflict || $blocked) {
                throw new HttpException(409, 'The current room has a booking conflict or maintenance block on an added night.');
            }

            $rateId = $comp ? $booking->complimentary_rate_plan_id : ActiveFolioEntryScope::apply(DB::table('folio_entries'))->where('hotel_id', $hotel->id)->where('folio_id', $folio->id)
                ->where('entry_type', 'room_night')->where('stay_date', '<', $departure)
                ->orderByDesc('stay_date')->value('rate_plan_id');
            if ($rateId === null) {
                throw new HttpException(409, 'The folio has no existing room rate plan.');
            }
            $rate = app(RoomRateQuoteService::class)->quote($hotel, (int) $booking->room_type_id, (int) $rateId, $stay);
            $dynamic = config('booking.dynamic_pricing_enabled', false) && DB::table('booking_pricing_snapshots')
                ->where('hotel_id', $hotel->id)->where('reservation_record_id', $bookingId)->exists();
            if ($dynamic) {
                $rate = app(BookingDynamicQuoteService::class)->quote($hotel, (int) $booking->room_type_id, (int) $rateId, $stay);
            }
            if ($rate['currency'] !== $folio->currency) {
                throw new HttpException(409, 'The room rate currency differs from the guest folio currency.');
            }

            $activation = app(BookingTaxChargeActivation::class);
            $hasTaxEvidence = Schema::hasTable('folio_night_tax_charge_evidence')
                && DB::table('folio_night_tax_charge_evidence')->where('hotel_id', $hotel->id)
                    ->where('reservation_record_id', $bookingId)->exists();
            // Do not silently mix legacy and tax-aware charges on the same folio,
            // including after a rollout rollback.
            $taxRequired = $hasTaxEvidence || $activation->requested((int) $hotel->id);
            $taxState = null;
            if ($taxRequired) {
                abort_unless($hasTaxEvidence && $activation->requested((int) $hotel->id), 409,
                    'Tax-aware extension requires an active tax-aware booking and hotel activation. Ask finance to review.');
                $missingEvidence = ActiveFolioEntryScope::apply(DB::table('folio_entries'))
                    ->where('hotel_id', $hotel->id)->where('folio_id', $folio->id)->where('entry_type', 'room_night')
                    ->whereNotExists(function ($q) use ($hotel, $bookingId, $folio): void {
                        $q->selectRaw('1')->from('folio_night_tax_charge_evidence as tax')
                            ->where('tax.hotel_id', $hotel->id)->where('tax.reservation_record_id', $bookingId)
                            ->where('tax.folio_id', $folio->id)
                            ->whereColumn('tax.folio_entry_id', 'folio_entries.id')
                            ->whereColumn('tax.stay_date', 'folio_entries.stay_date')
                            ->whereColumn('tax.gross_minor', 'folio_entries.amount_minor');
                    })->exists();
                abort_if($missingEvidence, 409, 'Existing room nights have incomplete gross tax evidence. Ask finance to review.');
                $preview = app(BookingTaxPreviewService::class)->preview((int) $hotel->id, $rate);
                $taxState = $activation->describe((int) $hotel->id, $rate, $preview);
                abort_unless($taxState['writesEnabled'], 409, 'Tax charging is not ready for every added night.');
            }
            $waivedValue = $comp ? (int) $rate['roomSubtotalMinor'] : 0;
            $compToken = $comp ? hash('sha256', json_encode([(int) $hotel->id, $bookingId, $departure, $stay->departure, (int) $rateId, $rate['currency'], $waivedValue, $rate['nightlyRates'] ?? $rate['nightlyMinor']], JSON_THROW_ON_ERROR)) : null;
            $result = [
                'previousCheckOut' => $departure, 'checkOut' => $stay->departure,
                'nights' => count($rate['nights']), 'nightlyMinor' => $comp ? 0 : $rate['nightlyMinor'],
                'subtotalMinor' => $comp ? 0 : ($taxState['plan']['grossMinor'] ?? $rate['roomSubtotalMinor']), 'currency' => $rate['currency'],
                ...($taxState === null ? [] : ['taxChargePlan' => $taxState]),
                'saved' => isset($input['expectedNightlyMinor']) || isset($input['expectedQuoteToken']),
                ...($comp ? ['isComplimentary' => true, 'waivedRoomValueMinor' => $waivedValue, 'quoteToken' => $compToken] : ($dynamic ? ['quoteToken' => $rate['quoteToken'], 'nightlyRates' => $rate['nightlyRates']] : [])),
            ];
            if (! $result['saved']) {
                return $result;
            }
            if ($comp ? !hash_equals($compToken, $input['expectedQuoteToken'] ?? '') : ($dynamic ? ! hash_equals($rate['quoteToken'], $input['expectedQuoteToken'] ?? '')
                : (! isset($input['expectedNightlyMinor']) || (int) $input['expectedNightlyMinor'] !== $rate['nightlyMinor']))) {
                throw new HttpException(409, 'The room rate changed. Check availability and review the new amount.');
            }

            $taxCharge = $activation->reviewedPlan((int) $hotel->id, $rate, $input['taxReviewToken'] ?? null);
            abort_if(($taxCharge !== null) !== $taxRequired, 409, 'Tax activation changed. Review the extension again.');
            $timestamps = ['created_at' => now(), 'updated_at' => now()];
            foreach ($comp ? [] : $rate['nights'] as $index => $night) {
                $taxNight = $taxCharge['plan']['roomNightCharges'][$index] ?? null;
                abort_if($taxNight !== null && $taxNight['date'] !== $night, 422, 'Tax charge date does not match extension night.');
                $entryId = DB::table('folio_entries')->insertGetId([
                    ...$timestamps, 'hotel_id' => $hotel->id, 'folio_id' => $folio->id,
                    'entry_type' => 'room_night', 'description' => 'Stay extension · '.$night,
                    'stay_date' => $night, 'amount_minor' => $taxNight['amountMinor'] ?? ($dynamic ? $rate['nightlyRates'][$index]['amountMinor'] : $rate['nightlyMinor']),
                    'rate_plan_id' => $rateId, 'actor_id' => $actor,
                ]);
                if ($taxNight !== null) {
                    $activation->record((int) $hotel->id, $bookingId, (int) $folio->id, (int) $entryId, $taxNight, $input['taxReviewToken']);
                }
            }
            $updates = ['check_out' => $stay->departure];
            if ($comp) {
                $originalValue = (int) $booking->complimentary_room_value_minor;
                abort_if($originalValue > PHP_INT_MAX - $waivedValue, 422, 'Complimentary value exceeds supported limits.');
                $updates['complimentary_room_value_minor'] = $originalValue + $waivedValue;
            }
            $hotel->reservationRecords()->whereKey($bookingId)->update($updates);
            DB::table('reservation_date_amendments')->insert([
                ...$timestamps, 'hotel_id' => $hotel->id, 'reservation_record_id' => $bookingId,
                'actor_id' => $actor, 'old_check_in' => $booking->check_in->toDateString(),
                'new_check_in' => $booking->check_in->toDateString(),
                'old_check_out' => $departure, 'new_check_out' => $stay->departure,
            ]);
            DB::table('reservation_booking_events')->insert([
                ...$timestamps, 'hotel_id' => $hotel->id, 'reservation_record_id' => $bookingId,
                'actor_id' => $actor, 'event_type' => 'stay_extended', 'old_state' => 'checked_in',
                'new_state' => 'checked_in', 'note' => 'Departure changed from '.$departure.' to '.$stay->departure.'.'
                    .($comp ? ' Complimentary waiver authorized: '.$waivedValue.' minor units. Reviewed quote: '.$compToken : ($dynamic ? ' Reviewed extension quote: '.$rate['quoteToken'] : '')),
            ]);

            return $result;
        }, 3);
    }
}
