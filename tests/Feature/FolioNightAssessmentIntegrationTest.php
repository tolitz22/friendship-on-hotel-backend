<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\RoomType;
use App\Services\Finance\FinancialBusinessDayCloseService;
use App\Services\Finance\FolioNightAssessmentService;
use App\Services\Finance\FolioNightCorrectionService;
use App\Services\Finance\NightlyRoomRevenueRecognitionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class FolioNightAssessmentIntegrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(new \DateTimeImmutable('2026-11-18T10:00:00+08:00'));
        config(['financial_accounting.enable_live_folio_tax' => true]);
        DB::table('hotels')->insert(['id' => 1, 'name' => 'Synthetic folio assessment', 'timezone' => 'Asia/Manila']);
        foreach ([7, 8, 9, 10] as $actorId) {
            DB::table('users')->insert([
                'id' => $actorId,
                'name' => 'Synthetic finance reviewer '.$actorId,
                'email' => 'folio-night-'.$actorId.'@example.test',
                'password' => 'unused-test-hash',
            ]);
            DB::table('hotel_memberships')->insert(['hotel_id' => 1, 'user_id' => $actorId, 'role' => 'admin']);
        }
        $roomTypeId = RoomType::create(['hotel_id' => 1, 'name' => 'Synthetic room type', 'max_occupancy' => 2])->id;
        DB::table('financial_business_clocks')->insert([
            'hotel_id' => 1, 'business_date' => '2026-11-18', 'status' => 'open',
        ]);
        DB::table('financial_accounting_periods')->insert([
            'hotel_id' => 1, 'starts_on' => '2026-11-01',
            'ends_on' => '2026-11-30', 'status' => 'open',
        ]);
        DB::table('financial_tax_policies')->insert([
            'id' => 9, 'hotel_id' => 1, 'classification' => 'vat_standard',
            'price_mode' => 'inclusive', 'rate_bps' => 1200,
            'effective_from' => '2026-11-18', 'effective_until' => null, 'status' => 'approved',
        ]);
        DB::table('reservation_records')->insert([
            'id' => 11, 'hotel_id' => 1, 'lifecycle_state' => 'confirmed', 'room_type_id' => $roomTypeId,
            'reference' => 'QA-FOLIO-NIGHT',
            'check_in' => '2026-11-18', 'check_out' => '2026-11-19',
        ]);
        DB::table('reservation_folios')->insert([
            'id' => 12, 'hotel_id' => 1, 'reservation_record_id' => 11, 'currency' => 'PHP', 'created_by' => 7,
        ]);
        DB::table('folio_entries')->insert([
            'id' => 13, 'hotel_id' => 1, 'folio_id' => 12,
            'entry_type' => 'room_night', 'amount_minor' => 11200, 'stay_date' => '2026-11-18',
            'description' => 'Synthetic room night', 'actor_id' => 7,
        ]);
    }

    public function test_review_posts_vat_and_recognizes_actual_folio_night_once(): void
    {
        $service = new FolioNightAssessmentService;
        $pending = $service->prepare(1, 13, 9, 7);
        self::assertSame('pending', $pending['status']);
        self::assertSame(11200, $pending['grossMinor']);
        self::assertSame(1200, $pending['vatMinor']);
        self::assertSame(10000, $pending['roomRevenueMinor']);

        try {
            $service->approve(1, (int) $pending['id'], 7);
            self::fail('The preparer may not approve their own assessment.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('reviewer', $exception->errors());
        }

        $approved = $service->approve(1, (int) $pending['id'], 8);
        self::assertSame('approved', $approved['status']);
        self::assertSame(2, DB::table('financial_posting_journals')->count());
        self::assertSame(1200, (int) DB::table('financial_posting_lines')
            ->where('journal_id', $approved['vatJournalId'])->where('account_code', 'VAT_PAYABLE')
            ->value('credit_minor'));
        self::assertSame(1, DB::table('folio_entries')->count());
        self::assertSame(0, DB::table('folio_adjustments')->count());
        $earned = $service->recognize(1, (int) $pending['id'], 8);
        self::assertSame($earned, $service->recognize(1, (int) $pending['id'], 8));
        self::assertSame(3, DB::table('financial_posting_journals')->count());
        self::assertSame(10000, (int) DB::table('financial_posting_lines')
            ->where('journal_id', $earned)->where('account_code', 'ROOM_REV')
            ->value('credit_minor'));
        self::assertSame(1, DB::table('folio_entries')->count());
    }

    public function test_qualified_senior_benefit_credits_existing_folio_only_once(): void
    {
        $service = new FolioNightAssessmentService;
        $pending = $service->prepare(1, 13, 9, 7, 'senior', 11200, 'verified-osca-reference');
        self::assertSame(3200, $pending['folioCreditMinor']);
        self::assertSame(0, $pending['vatMinor']);
        self::assertSame(8000, $pending['roomRevenueMinor']);
        $approved = $service->approve(1, (int) $pending['id'], 8);
        self::assertSame('approved', $approved['status']);
        self::assertSame(3200, (int) DB::table('folio_adjustments')->value('amount_minor'));
        self::assertSame('credit', DB::table('folio_adjustments')->value('kind'));
        self::assertSame(1, DB::table('folio_entries')->count());
        self::assertSame(2, DB::table('financial_posting_journals')->count());

        try {
            $service->approve(1, (int) $pending['id'], 8);
            self::fail('Approval must not be performed twice.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('assessment', $exception->errors());
        }
        self::assertSame(1, DB::table('folio_adjustments')->count());
    }

    public function test_existing_payment_evidence_blocks_statutory_benefit_credit(): void
    {
        $service = new FolioNightAssessmentService;
        $pending = $service->prepare(1, 13, 9, 7, 'pwd', 11200, 'verified-pwd-reference');
        DB::table('folio_payment_records')->insert([
            'hotel_id' => 1, 'folio_id' => 12, 'request_key' => 'qa-tax-bank-transfer',
            'payload_sha256' => hash('sha256', 'synthetic-tax-payment'), 'method' => 'bank_transfer',
            'reference' => 'QA-TAX-PAYMENT', 'amount_minor' => 11200, 'status' => 'pending_review', 'recorded_by' => 7,
        ]);
        try {
            $service->approve(1, (int) $pending['id'], 8);
            self::fail('Existing payment evidence must require separate refund reconciliation.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('benefit_kind', $exception->errors());
        }
        self::assertSame(0, DB::table('financial_posting_journals')->count());
        self::assertSame(0, DB::table('folio_adjustments')->count());
        self::assertSame('pending', DB::table('financial_folio_night_assessments')->value('status'));
    }

    public function test_unapproved_policy_and_duplicate_payload_are_rejected(): void
    {
        $service = new FolioNightAssessmentService;
        DB::table('financial_tax_policies')->where('id', 9)->update(['status' => 'draft']);
        try {
            $service->prepare(1, 13, 9, 7);
            self::fail('Draft tax policy must not be used for folio assessment.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('tax_policy_id', $exception->errors());
        }
        DB::table('financial_tax_policies')->where('id', 9)->update(['status' => 'approved']);
        $first = $service->prepare(1, 13, 9, 7);
        self::assertSame($first['id'], $service->prepare(1, 13, 9, 7)['id']);
        try {
            $service->prepare(1, 13, 9, 7, 'pwd', 11200, 'different-evidence');
            self::fail('A different assessment must not replace existing folio entry.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('folio_entry_id', $exception->errors());
        }
        self::assertSame(1, DB::table('financial_folio_night_assessments')->count());
    }

    public function test_recognition_rejects_amount_greater_than_reviewed_room_revenue(): void
    {
        $service = new FolioNightAssessmentService;
        $draft = $service->prepare(1, 13, 9, 7);
        $approved = $service->approve(1, (int) $draft['id'], 8);
        try {
            (new NightlyRoomRevenueRecognitionService)->recognize(
                1, (int) $approved['sourceJournalId'], '2026-11-18', 11200, 8
            );
            self::fail('VAT cannot be recognized again as room revenue.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('amount_minor', $exception->errors());
        }
        self::assertSame(0, DB::table('financial_room_revenue_recognitions')->count());
    }

    public function test_reviewed_correction_reverses_vat_and_updates_earned_revenue_without_new_room_charge(): void
    {
        $service = new FolioNightAssessmentService;
        $draft = $service->prepare(1, 13, 9, 7);
        $approved = $service->approve(1, (int) $draft['id'], 8);
        $earned = $service->recognize(1, (int) $draft['id'], 8);

        $corrections = new FolioNightCorrectionService;
        $pending = $corrections->prepare(
            1, (int) $draft['id'], 9, 'senior', 11200,
            'verified-osca-reference', 'Apply qualifying guest room accommodation benefit'
        );
        try {
            $corrections->approve(1, (int) $pending['id'], 9);
            self::fail('Correction preparer cannot approve the correction.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('reviewer', $exception->errors());
        }
        $corrected = $corrections->approve(1, (int) $pending['id'], 10);
        self::assertSame(3200, $corrected['deltaFolioCreditMinor']);
        self::assertSame(-1200, $corrected['deltaVatMinor']);
        self::assertSame(-2000, $corrected['deltaRevenueMinor']);
        self::assertSame(3200, (int) DB::table('folio_adjustments')->value('amount_minor'));
        self::assertSame('credit', DB::table('folio_adjustments')->value('kind'));
        self::assertSame(1200, (int) DB::table('financial_posting_lines')
            ->where('journal_id', $corrected['journalId'])
            ->where('account_code', 'VAT_PAYABLE')->value('debit_minor'));
        self::assertSame(2000, (int) DB::table('financial_posting_lines')
            ->where('journal_id', $corrected['journalId'])
            ->where('account_code', 'ROOM_REV')->value('debit_minor'));
        self::assertSame(3200, (int) DB::table('financial_posting_lines')
            ->where('journal_id', $corrected['journalId'])
            ->where('account_code', 'AR')->value('credit_minor'));
        self::assertSame($earned, $service->recognize(1, (int) $draft['id'], 8));
        self::assertSame(1, DB::table('folio_entries')->count());
        self::assertSame(1, DB::table('folio_adjustments')->count());
    }

    public function test_correction_before_earned_night_revises_deferred_amount(): void
    {
        $service = new FolioNightAssessmentService;
        $draft = $service->prepare(1, 13, 9, 7);
        $service->approve(1, (int) $draft['id'], 8);
        $correction = (new FolioNightCorrectionService)->prepare(
            1, (int) $draft['id'], 9, 'pwd', 11200,
            'verified-pwd-reference', 'Correct verified eligible room portion'
        );
        $review = (new FolioNightCorrectionService)->approve(1, (int) $correction['id'], 10);
        self::assertSame(2000, (int) DB::table('financial_posting_lines')
            ->where('journal_id', $review['journalId'])
            ->where('account_code', 'DEFERRED_ROOM_REV')->value('debit_minor'));
        $earned = $service->recognize(1, (int) $draft['id'], 10);
        self::assertSame(8000, (int) DB::table('financial_posting_lines')
            ->where('journal_id', $earned)->where('account_code', 'ROOM_REV')
            ->value('credit_minor'));
    }

    public function test_financial_close_rejects_missing_assessments_and_pending_corrections(): void
    {
        $close = new FinancialBusinessDayCloseService;
        try {
            $close->close(1, '2026-11-18', 7);
            self::fail('An unassessed room-night must prevent day close when accounting is active.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('folio_assessments', $exception->errors());
        }

        $service = new FolioNightAssessmentService;
        $draft = $service->prepare(1, 13, 9, 7);
        $service->approve(1, (int) $draft['id'], 8);
        try {
            $close->close(1, '2026-11-18', 7);
            self::fail('Earned revenue must exist before day close.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('revenue_recognition', $exception->errors());
        }

        $service->recognize(1, (int) $draft['id'], 8);
        $corrections = new FolioNightCorrectionService;
        $pending = $corrections->prepare(
            1, (int) $draft['id'], 9, 'senior', 11200,
            'verified-osca-reference', 'Review a verified eligible guest adjustment'
        );
        try {
            $close->close(1, '2026-11-18', 7);
            self::fail('Unreviewed correction must prevent final close.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('folio_corrections', $exception->errors());
        }
        self::assertSame('2026-11-18',
            DB::table('financial_business_clocks')->where('hotel_id', 1)->value('business_date'));
        self::assertSame(0, DB::table('financial_day_closes')->count());

        $corrections->approve(1, (int) $pending['id'], 10);
        $lines = DB::table('financial_posting_lines as line')
            ->join('financial_posting_journals as journal', 'journal.id', '=', 'line.journal_id')
            ->where('journal.hotel_id', 1)->where('journal.business_date', '2026-11-18')
            ->get(['journal.id', 'line.account_code', 'line.debit_minor', 'line.credit_minor']);
        self::assertSame(25600, (int) $lines->sum('debit_minor'));
        self::assertSame(25600, (int) $lines->sum('credit_minor'));
        foreach ($lines->groupBy('id') as $journalLines) {
            self::assertSame((int) $journalLines->sum('debit_minor'), (int) $journalLines->sum('credit_minor'));
        }
        $balances = $lines->groupBy('account_code')->map(
            fn ($account): int => (int) $account->sum('debit_minor') - (int) $account->sum('credit_minor'),
        );
        self::assertSame(8000, $balances['AR']);
        self::assertSame(-8000, $balances['ROOM_REV']);
        self::assertSame(0, $balances['VAT_PAYABLE']);
        self::assertSame(0, $balances['DEFERRED_ROOM_REV']);

        $completed = $close->close(1, '2026-11-18', 7);
        self::assertSame('2026-11-19', $completed['next_business_date']);
        self::assertSame(4, $completed['snapshot']['journal_count']);
        self::assertSame(25600, $completed['snapshot']['debits_minor']);
        self::assertSame(25600, $completed['snapshot']['credits_minor']);
        $this->assertDatabaseHas('financial_day_closes', [
            'hotel_id' => 1, 'business_date' => '2026-11-18', 'status' => 'completed',
        ]);
    }
}
