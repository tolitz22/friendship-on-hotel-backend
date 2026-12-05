<?php

declare(strict_types=1);

namespace App\Domain\Reservations;

use App\Models\Hotel;
use App\Services\Finance\BookingTaxChargeActivation;
use App\Services\Finance\BookingTaxChargePlan;
use App\Services\Finance\BookingTaxPreviewService;
use App\Services\Finance\TaxAwareAmendmentPlan;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Amend dates without changing the room type, guest, status or quoted price.
 * Every write to the same room type uses the shared inventory row lock.
 */
final class ReservationAmendmentService
{
    public function amend(Hotel $hotel, int $actor, int $bookingId, array $input, bool $preview = false): array
    {
        return $this->amendOne($hotel, $actor, $bookingId, $input, $preview);
    }

    /**
     * Move all confirmed linked rooms with the same original stay together.
     * Individual reviews are recomputed and committed under one hotel lock.
     */
    public function amendGroup(Hotel $hotel, int $actor, int $bookingId, array $input, bool $preview): array
    {
        return DB::transaction(function () use ($hotel, $actor, $bookingId, $input, $preview): array {
            app(ReadinessWriteGuard::class)->lockHotel($hotel);
            $groupId = DB::table('group_reservation_members')->where('hotel_id', $hotel->id)
                ->where('reservation_record_id', $bookingId)->value('group_reservation_id');
            abort_unless($groupId !== null, 404);
            $ids = DB::table('group_reservation_members')->where('hotel_id', $hotel->id)
                ->where('group_reservation_id', $groupId)->orderBy('reservation_record_id')->pluck('reservation_record_id');
            abort_unless($ids->count() >= 2 && $ids->count() <= 10, 409, 'Unsupported linked booking size.');
            $members = DB::table('reservation_records')->where('hotel_id', $hotel->id)
                ->whereIn('id', $ids)->orderBy('id')->get();
            abort_unless($members->count() === $ids->count(), 409);
            $source = $members->firstWhere('id', $bookingId);
            abort_unless($source !== null, 404);
            $stay = new StayPeriod($input['checkIn'], $input['checkOut']);
            $this->assertPastDateAccess($hotel, $actor, $stay);
            abort_if($stay->nights() > (int) config('booking.maximum_nights', 31), 422, 'Requested stay exceeds the maximum nights.');
            $original = new StayPeriod($source->check_in, $source->check_out);
            abort_if($stay->nights() !== $original->nights() || $stay->arrival === $original->arrival, 422, 'Choose different dates with the same stay length.');
            foreach ($members as $member) {
                abort_unless($member->lifecycle_state === 'confirmed' && $member->check_in === $original->arrival
                    && $member->check_out === $original->departure, 409, 'All linked rooms must be confirmed and share the same dates.');
            }
            DB::table('room_types')->where('hotel_id', $hotel->id)->whereIn('id', $members->pluck('room_type_id')->unique())
                ->orderBy('id')->lockForUpdate()->get();
            // Validate aggregate demand, excluding existing nights of this group.
            foreach ($members->groupBy('room_type_id') as $typeId => $rooms) {
                $inventory = app(RoomInventoryService::class)->availability($hotel, (int) $typeId, $stay);
                foreach ($inventory['nights'] as $night) {
                    $own = $original->containsNight($night['date']) ? $rooms->count() : 0;
                    abort_if($night['reserved'] + $night['blocked'] + $night['groupHeld'] + $night['websiteHeld']
                        - $own + $rooms->count() > $night['physicalRooms'], 409, 'Insufficient inventory for all linked rooms.');
                }
            }
            $reviews = [];
            $payloads = [];
            foreach ($members as $member) {
                $id = (int) $member->id;
                $payload = ['checkIn' => $stay->arrival, 'checkOut' => $stay->departure,
                    'pricingMode' => $input['pricingMode'] ?? 'reprice'];
                // This first group workflow retains all physical assignments.
                $review = $this->amendOne($hotel, $actor, $id, $payload, true, true);
                abort_unless($review['pricedSaveAvailable'] ?? false, 409, 'A linked room requires a separate financial correction.');
                $reviews[] = $review;
                $payloads[$id] = [...$payload, 'reviewFingerprint' => $review['reviewFingerprint']];
            }
            $fingerprint = hash_hmac('sha256', json_encode([
                'hotel' => (string) $hotel->id, 'actor' => $actor, 'group' => (string) $groupId,
                'reviews' => array_column($reviews, 'reviewFingerprint'),
            ], JSON_THROW_ON_ERROR), (string) config('app.key'));
            $result = ['groupId' => (string) $groupId, 'checkIn' => $stay->arrival, 'checkOut' => $stay->departure,
                'rooms' => $reviews, 'reviewFingerprint' => $fingerprint, 'saved' => false];
            if ($preview) {
                return $result;
            }
            abort_unless(is_string($input['reviewFingerprint'] ?? null) && hash_equals($fingerprint, $input['reviewFingerprint']),
                409, 'The linked booking review changed. Review all rooms again.');
            foreach ($payloads as $id => $payload) {
                $this->amendOne($hotel, $actor, $id, $payload, false, true);
            }
            return [...$result, 'saved' => true];
        }, 3);
    }

    private function assertPastDateAccess(Hotel $hotel, int $actor, StayPeriod $stay): void
    {
        if ($stay->arrival >= now($hotel->timezone ?: 'Asia/Manila')->toDateString()) {
            return;
        }

        $allowed = DB::table('hotel_memberships')->where('hotel_id', $hotel->id)
            ->where('user_id', $actor)->where('is_active', true)
            ->where(fn ($query) => $query->where('role', 'admin')->orWhere('is_owner', true))->exists();

        abort_unless($allowed, 403, 'Only hotel owners and administrators may move a reservation to a past date.');
    }

    private function amendOne(Hotel $hotel, int $actor, int $bookingId, array $input, bool $preview = false, bool $linked = false): array
    {
        $newStay = new StayPeriod($input['checkIn'], $input['checkOut']);
        $reviewFingerprint = $input['reviewFingerprint'] ?? null;
        $pricingMode = $input['pricingMode'] ?? 'reprice';
        abort_unless(in_array($pricingMode, ['reprice', 'keep_original'], true), 422, 'Invalid pricing mode.');
        $destinationRoomId = isset($input['roomId']) ? (int) $input['roomId'] : null;
        if ($newStay->nights() > (int) config('booking.maximum_nights', 31)) {
            throw new HttpException(422, 'Requested stay exceeds the maximum nights.');
        }

        return DB::transaction(function () use ($hotel, $actor, $bookingId, $newStay, $preview, $reviewFingerprint, $destinationRoomId, $pricingMode, $linked): array {
            app(ReadinessWriteGuard::class)->lockHotel($hotel);
            $this->assertPastDateAccess($hotel, $actor, $newStay);
            $snapshot = DB::table('reservation_records')->where('hotel_id', $hotel->id)->where('id', $bookingId)->first();
            abort_unless($snapshot !== null, 404);

            DB::table('room_types')->where('hotel_id', $hotel->id)
                ->where('id', $snapshot->room_type_id)->lockForUpdate()->firstOrFail();
            $booking = DB::table('reservation_records')->where('hotel_id', $hotel->id)
                ->where('id', $bookingId)->lockForUpdate()->first();
            abort_unless($booking !== null, 404);

            if ($booking->lifecycle_state !== 'confirmed') {
                throw new HttpException(409, 'Only confirmed reservations may change stay dates.');
            }

            // A linked reservation cannot be rescheduled independently of its booking.
            $groupId = DB::table('group_reservation_members')->where('hotel_id', $hotel->id)
                ->where('reservation_record_id', $bookingId)->value('group_reservation_id');
            if (!$linked && $groupId !== null && ($booking->check_in !== $newStay->arrival || $booking->check_out !== $newStay->departure)) {
                abort_if(DB::table('group_reservation_members')->where('hotel_id', $hotel->id)
                    ->where('group_reservation_id', $groupId)->count() > 1, 409,
                    'Linked booking dates must be moved together. Individual date changes are not supported.');
            }
            $targetRoomId = $destinationRoomId ?? $booking->assigned_room_id;
            if ($destinationRoomId !== null) {
                abort_unless(DB::table('rooms')->where('hotel_id', $hotel->id)->where('room_type_id', $booking->room_type_id)->where('id', $destinationRoomId)->exists(), 422, 'Choose a room in the same booked category.');
            }
            $roomChanged = (string) $targetRoomId !== (string) $booking->assigned_room_id;
            abort_if($roomChanged && $booking->check_in === $newStay->arrival && $booking->check_out === $newStay->departure, 422, 'Use room assignment for a room-only change.');
            $priced = DB::table('reservation_folios')->where('hotel_id', $hotel->id)
                ->where('reservation_record_id', $bookingId)->exists();
            $taxAware = $priced && Schema::hasTable('folio_night_tax_charge_evidence')
                && DB::table('folio_night_tax_charge_evidence')->where('hotel_id', $hotel->id)
                    ->where('reservation_record_id', $bookingId)->exists();
            $taxRequested = app(BookingTaxChargeActivation::class)->requested((int) $hotel->id);
            abort_if($priced && $taxRequested && !$taxAware, 409,
                'Tax-aware date amendments require a reviewed correction workflow that preserves original nightly tax evidence.');
            $taxDeltaEnabled = $taxAware && $taxRequested
                && app(BookingTaxChargeActivation::class)->ready()
                && config('booking.tax_delta_amendments_enabled', false)
                && Schema::hasColumn('reservation_pricing_revisions', 'revision_mode')
                && Schema::hasColumn('reservation_pricing_revisions', 'retained_subtotal_minor')
                && Schema::hasColumn('reservation_pricing_revision_nights', 'replacement_entry_id');
            $pricedCommit = ! $preview && $priced;
            abort_if($pricedCommit && $taxAware && !$taxDeltaEnabled, 409, 'Tax-aware date amendment writes are disabled.');
            $revisionId = null;
            if ($pricedCommit && (!config('booking.priced_amendments_enabled', false)
                || !is_string($reviewFingerprint) || !preg_match('/^[a-f0-9]{64}$/D', $reviewFingerprint))) {
                throw new HttpException(409, 'Priced reservations require an enabled, reviewed pricing amendment.');
            }
            if (! $preview && !$priced && $reviewFingerprint !== null) {
                throw new HttpException(409, 'This booking no longer has the reviewed priced folio.');
            }

            $today = now($hotel->timezone ?: 'Asia/Manila')->toDateString();
            if ($today >= $booking->check_in && $today < $booking->check_out) {
                throw new HttpException(409, 'A confirmed stay currently in its scheduled arrival window cannot be amended here.');
            }

            if (! $preview && !$pricedCommit && !$roomChanged && $booking->check_in === $newStay->arrival && $booking->check_out === $newStay->departure) {
                return ['id' => (string) $bookingId, 'checkIn' => $booking->check_in,
                    'checkOut' => $booking->check_out, 'unchanged' => true];
            }

            // The availability projection includes this reservation. Remove its
            // one nightly unit only on nights where the original stay overlaps.
            $inventory = app(RoomInventoryService::class)->availability(
                $hotel, (int) $booking->room_type_id, $newStay
            );
            $oldStay = new StayPeriod($booking->check_in, $booking->check_out);
            foreach ($inventory['nights'] as $night) {
                $ownUnit = $oldStay->containsNight($night['date']) ? 1 : 0;
                if ($night['reserved'] + $night['blocked'] + $night['groupHeld'] + $night['websiteHeld'] - $ownUnit >= $night['physicalRooms']) {
                    throw new HttpException(409, 'No room-type inventory for every amended night.');
                }
            }

            // An already assigned physical room cannot overlap another assigned
            // reservation or a room block in any of the newly requested nights.
            if ($targetRoomId !== null) {
                $blocked = DB::table('room_inventory_blocks')
                    ->where('hotel_id', $hotel->id)
                    ->where('room_id', $targetRoomId)
                    ->where('is_active', true)
                    ->where('check_in', '<', $newStay->departure)
                    ->where('check_out', '>', $newStay->arrival)->exists();
                $collision = DB::table('reservation_records')
                    ->where('hotel_id', $hotel->id)
                    ->where('assigned_room_id', $targetRoomId)
                    ->where('id', '!=', $bookingId)
                    ->where('check_in', '<', $newStay->departure)
                    ->where('check_out', '>', $newStay->arrival)
                    ->where(function ($query): void {
                        $query->whereNull('lifecycle_state')->orWhereNotIn(
                            'lifecycle_state', config('booking.released_states', ['cancelled', 'checked_out', 'no_show'])
                        );
                    })->exists();
                if ($blocked || $collision) {
                    throw new HttpException(409, 'Assigned physical room conflicts with amended nights.');
                }
            }

            if ($preview || $pricedCommit) {
                $folioService = app(FolioAccountingService::class);
                $folio = $folioService->findFolio($hotel, $bookingId, true);
                $folioService->assertNotSigned($hotel, $folio);
                // Hold the clock before recomputing new tax policies. The same
                // transaction holds the inventory, booking and folio locks.
                $taxClock = $taxAware ? DB::table('financial_business_clocks')->where('hotel_id', $hotel->id)->lockForUpdate()->first() : null;
                $taxFinancialActivity = $taxAware && (
                    DB::table('folio_payment_records')->where('hotel_id', $hotel->id)->where('folio_id', $folio->id)->exists()
                    || DB::table('folio_adjustments')->where('hotel_id', $hotel->id)->where('folio_id', $folio->id)->exists());

                $entries = ActiveFolioEntryScope::apply(DB::table('folio_entries'))->where('hotel_id', $hotel->id)->where('folio_id', $folio->id)
                    ->where('entry_type', 'room_night')->orderBy('stay_date')->orderBy('id')->get();
                $planIds = $entries->pluck('rate_plan_id')->unique()->values();
                abort_if($entries->isEmpty() || $planIds->count() !== 1 || $planIds->first() === null, 409, 'A single original rate plan is required for automatic repricing.');
                $snapshot = DB::table('booking_pricing_snapshots')->where('hotel_id', $hotel->id)->where('reservation_record_id', $bookingId)->first();
                $original = $snapshot === null ? [] : json_decode($snapshot->snapshot, true, 512, JSON_THROW_ON_ERROR);
                $keepOriginal = $pricingMode === 'keep_original';
                abort_if($keepOriginal && ($taxAware || $entries->count() !== $oldStay->nights() || $newStay->nights() !== $oldStay->nights()), 409, 'Keeping the original price requires an equal-length stay without nightly tax evidence.');
                if ($keepOriginal) {
                    $nightlyRates = [];
                    foreach ($entries as $index => $entry) {
                        $nightlyRates[] = ['date' => \Carbon\CarbonImmutable::parse($newStay->arrival)->addDays($index)->toDateString(), 'amountMinor' => (int) $entry->amount_minor, 'source' => 'original_rate'];
                    }
                    $rate = ['currency' => $folio->currency, 'roomSubtotalMinor' => (int) $entries->sum('amount_minor'), 'nightlyRates' => $nightlyRates];
                } else {
                    $rate = $snapshot !== null
                        ? app(BookingDynamicQuoteService::class)->quote($hotel, (int) $booking->room_type_id, (int) $planIds->first(), $newStay, $original['corporateCode'] ?? null, $original['promoCode'] ?? null)
                        : app(RoomRateQuoteService::class)->quote($hotel, (int) $booking->room_type_id, (int) $planIds->first(), $newStay);
                }
                abort_if($rate['currency'] !== $folio->currency, 409, 'The new rate currency differs from the guest folio.');
                $taxDelta = null;
                if ($taxAware) {
                    try {
                        $planner = new TaxAwareAmendmentPlan();
                        $addedQuote = $planner->addedQuote($oldStay, $rate);
                        $added = [];
                        if ($addedQuote['nightlyRates'] !== []) {
                            $taxPreview = app(BookingTaxPreviewService::class)->preview((int) $hotel->id, $addedQuote);
                            $added = (new BookingTaxChargePlan())->build($addedQuote, $taxPreview)['roomNightCharges'];
                        }
                        $proof = DB::table('folio_night_tax_charge_evidence')->where('hotel_id', $hotel->id)
                            ->where('reservation_record_id', $bookingId)->where('folio_id', $folio->id)->get();
                        $taxDelta = $planner->build($oldStay, $newStay, $entries->map(function ($entry) use ($bookingId) {
                            $entry->reservation_record_id = $bookingId;
                            return $entry;
                        }), $proof, $added);
                        $rate['roomSubtotalMinor'] = $taxDelta['proposedGrossMinor'];
                        $rate['nightlyRates'] = $taxDelta['nightlyRates'];
                    } catch (\InvalidArgumentException $e) {
                        throw new HttpException(409, $e->getMessage());
                    }
                }
                $oldSubtotal = (int) $entries->sum('amount_minor');
                $summary = $folioService->summaryFor($folio);
                $clock = DB::table('financial_business_clocks')->where('hotel_id', $hotel->id)->first();
                $earliest = min($booking->check_in, $newStay->arrival);
                $latest = max($booking->check_out, $newStay->departure);
                $closed = ($clock !== null && $earliest < $clock->business_date) || DB::table('financial_day_closes')->where('hotel_id', $hotel->id)
                    ->where('status', 'completed')->where('business_date', '>=', $earliest)->where('business_date', '<', $latest)->exists();
                $assessed = DB::table('financial_folio_night_assessments')
                    ->where('hotel_id', $hotel->id)->where('folio_id', $folio->id)->exists();
                $taxBlocked = $taxAware && (!$taxDeltaEnabled || $taxFinancialActivity || $taxClock === null || $taxClock->status !== 'open');
                $review = [
                    'id' => (string) $bookingId, 'oldCheckIn' => $booking->check_in, 'oldCheckOut' => $booking->check_out,
                    'checkIn' => $newStay->arrival, 'checkOut' => $newStay->departure, 'currency' => $folio->currency,
                    'originalRoomSubtotalMinor' => $oldSubtotal, 'proposedRoomSubtotalMinor' => $rate['roomSubtotalMinor'],
                    'differenceMinor' => $rate['roomSubtotalMinor'] - $oldSubtotal,
                    'nightlyRates' => $rate['nightlyRates'] ?? array_map(fn ($date) => ['date' => $date, 'amountMinor' => $rate['nightlyMinor'], 'source' => 'base', 'ruleId' => null], $rate['nights']),
                    'policyTerms' => $rate['policyTerms'] ?? null, 'currentFolioSummary' => $summary,
                    'closedPeriodAffected' => $closed,
                    'accountingAlreadyAssessed' => $assessed,
                    'requiresFinancialCorrection' => $closed || $assessed || $taxFinancialActivity,
                    ...($taxDelta === null ? [] : ['taxAmendmentPlan' => $taxDelta, 'taxAmendmentWriteBlocked' => $taxBlocked]),
                    'pricedSaveAvailable' => (bool) config('booking.priced_amendments_enabled', false)
                        && !$closed && !$assessed && !$taxBlocked
                        && \Illuminate\Support\Facades\Schema::hasTable('reservation_pricing_revisions')
                        && !DB::table('reservation_pricing_revisions')
                            ->where('hotel_id', $hotel->id)->where('reservation_record_id', $bookingId)->exists(),
                    'destinationRoomId' => $targetRoomId === null ? null : (string) $targetRoomId,
                    'pricingMode' => $pricingMode,
                    'keepOriginalAvailable' => !$taxAware && $entries->count() === $oldStay->nights() && $newStay->nights() === $oldStay->nights(),
                    'previewOnly' => true, 'saved' => false,
                ];

                // Bind the review to the property, actor, dates, pricing and current folio.
                // The future commit path must recompute this under the same locks.
                $review['reviewFingerprint'] = hash_hmac('sha256', json_encode([
                    'hotelId' => (string) $hotel->id, 'actorId' => (string) $actor,
                    'bookingVersion' => (string) $booking->updated_at,
                    'destinationRoomId' => $targetRoomId === null ? null : (string) $targetRoomId,
                    'folioId' => (string) $folio->id, 'review' => $review,
                ], JSON_THROW_ON_ERROR), (string) config('app.key'));

                if ($reviewFingerprint !== null && (! is_string($reviewFingerprint)
                    || ! hash_equals($review['reviewFingerprint'], $reviewFingerprint))) {
                    throw new HttpException(409, 'The reviewed stay pricing has changed. Review the dates again.');
                }

                if ($preview) {
                    return $review;
                }
                if (!$roomChanged && $booking->check_in === $newStay->arrival && $booking->check_out === $newStay->departure) {
                    return ['id' => (string) $bookingId, 'checkIn' => $newStay->arrival,
                        'checkOut' => $newStay->departure, 'unchanged' => true, 'saved' => false];
                }
                abort_unless($review['pricedSaveAvailable'], 409, 'This pricing revision requires financial review or activation.');
                $revisionId = app(ReservationPricingRevisionService::class)->record($hotel, $actor, $bookingId, $review);
            }

            DB::table('reservation_records')->where('hotel_id', $hotel->id)->where('id', $bookingId)->update([
                'check_in' => $newStay->arrival, 'check_out' => $newStay->departure, 'assigned_room_id' => $targetRoomId, 'updated_at' => now(),
            ]);
            if ($roomChanged) {
                DB::table('reservation_booking_events')->insert([
                    'hotel_id' => $hotel->id, 'reservation_record_id' => $bookingId, 'actor_id' => $actor,
                    'event_type' => 'room_assigned', 'old_state' => 'confirmed', 'new_state' => 'confirmed',
                    'note' => 'Calendar room change: '.($booking->assigned_room_id ?? 'unassigned').' to '.$targetRoomId,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            DB::table('reservation_date_amendments')->insert([
                'hotel_id' => $hotel->id,
                'reservation_record_id' => $bookingId,
                'actor_id' => $actor,
                'old_check_in' => $booking->check_in,
                'old_check_out' => $booking->check_out,
                'new_check_in' => $newStay->arrival,
                'new_check_out' => $newStay->departure,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('reservation_booking_events')->insert([
                'hotel_id' => $hotel->id, 'reservation_record_id' => $bookingId, 'actor_id' => $actor,
                'event_type' => 'stay_amended', 'old_state' => 'confirmed',
                ...($revisionId === null ? [] : ['note' => 'Reviewed pricing revision #'.$revisionId]),
                'new_state' => 'confirmed', 'created_at' => now(), 'updated_at' => now(),
            ]);

            return ['id' => (string) $bookingId, 'checkIn' => $newStay->arrival,
                'checkOut' => $newStay->departure, 'unchanged' => false,
                ...($revisionId === null ? [] : ['saved' => true, 'pricingRevisionId' => (string) $revisionId])];
        }, 3);
    }
}
