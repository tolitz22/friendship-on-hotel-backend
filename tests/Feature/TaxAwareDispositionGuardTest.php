<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Finance\TaxAwareDispositionGuard;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class TaxAwareDispositionGuardTest extends TestCase
{
    private string $originalConnection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalConnection = DB::getDefaultConnection();
        config(['database.connections.tax_disposition_fixture' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::setDefaultConnection('tax_disposition_fixture');
        Schema::create('booking_tax_snapshots', function (Blueprint $t): void {
            $t->id(); $t->integer('hotel_id'); $t->integer('reservation_record_id'); $t->text('snapshot');
        });
        Schema::create('folio_entries', function (Blueprint $t): void {
            $t->id(); $t->integer('hotel_id'); $t->integer('folio_id'); $t->string('entry_type');
            $t->date('stay_date'); $t->integer('amount_minor');
        });
        Schema::create('folio_night_tax_charge_evidence', function (Blueprint $t): void {
            $t->id(); $t->integer('hotel_id'); $t->integer('reservation_record_id'); $t->integer('folio_id');
            $t->integer('folio_entry_id'); $t->integer('tax_policy_id'); $t->date('stay_date');
            $t->string('classification'); $t->string('price_mode'); $t->integer('rate_bps');
            foreach (['entered_minor','base_minor','tax_minor','gross_minor'] as $key) $t->integer($key);
            $t->string('review_token');
        });
        Schema::create('financial_folio_night_assessments', function (Blueprint $t): void {
            $t->id(); $t->integer('hotel_id'); $t->integer('folio_id'); $t->integer('folio_entry_id');
            $t->integer('source_journal_id')->nullable(); $t->string('status');
        });
        Schema::create('financial_posting_journals', function (Blueprint $t): void {
            $t->id(); $t->integer('hotel_id'); $t->string('source_type'); $t->string('source_reference');
        });
        Schema::create('financial_business_clocks', function (Blueprint $t): void {
            $t->id(); $t->integer('hotel_id'); $t->string('status'); $t->date('business_date');
        });
        Schema::create('financial_day_closes', function (Blueprint $t): void {
            $t->id(); $t->integer('hotel_id'); $t->date('business_date');
        });
        foreach (['folio_settlement_allocations','folio_refund_requests','folio_settlement_verifications'] as $table) {
            Schema::create($table, function (Blueprint $t): void {
                $t->id(); $t->integer('hotel_id'); $t->integer('folio_id');
            });
        }
    }

    protected function tearDown(): void
    {
        DB::purge('tax_disposition_fixture');
        DB::setDefaultConnection($this->originalConnection);
        parent::tearDown();
    }

    private function folio(): object
    {
        return (object) ['id' => 4, 'hotel_id' => 2, 'reservation_record_id' => 3, 'currency' => 'PHP'];
    }

    private function fixture(): void
    {
        DB::table('financial_business_clocks')->insert(['hotel_id' => 2, 'status' => 'open', 'business_date' => '2026-11-30']);
        DB::table('booking_tax_snapshots')->insert(['hotel_id' => 2, 'reservation_record_id' => 3,
            'snapshot' => json_encode(['chargeStatus' => 'gross_recorded'])]);
        DB::table('folio_entries')->insert(['id' => 11, 'hotel_id' => 2, 'folio_id' => 4, 'entry_type' => 'room_night',
            'stay_date' => '2026-12-01', 'amount_minor' => 280000]);
        DB::table('folio_night_tax_charge_evidence')->insert(['hotel_id' => 2, 'reservation_record_id' => 3,
            'folio_id' => 4, 'folio_entry_id' => 11, 'tax_policy_id' => 7, 'stay_date' => '2026-12-01',
            'classification' => 'vat_standard', 'price_mode' => 'exclusive', 'rate_bps' => 1200,
            'entered_minor' => 250000, 'base_minor' => 250000, 'tax_minor' => 30000,
            'gross_minor' => 280000, 'review_token' => str_repeat('a', 64)]);
    }

    public function test_unassessed_unpaid_cancellation_preserves_tax_evidence(): void
    {
        $this->fixture();
        DB::transaction(fn () => (new TaxAwareDispositionGuard())->assertUnpaidCancellation($this->folio()));
        self::assertSame(1, DB::table('folio_night_tax_charge_evidence')->count());
        self::assertSame(0, DB::table('financial_posting_journals')->count());
    }

    public function test_snapshot_prevents_missing_evidence_being_treated_as_legacy(): void
    {
        $this->fixture();
        DB::table('folio_night_tax_charge_evidence')->delete();
        self::assertTrue((new TaxAwareDispositionGuard())->applies($this->folio()));
        $this->expectException(HttpException::class);
        (new TaxAwareDispositionGuard())->assertIntact($this->folio());
    }

    public function test_orphan_deferred_journal_blocks_disposition(): void
    {
        $this->fixture();
        DB::table('financial_posting_journals')->insert(['hotel_id' => 2,
            'source_type' => 'folio_deferred', 'source_reference' => 'folio-entry-11']);
        $this->expectException(HttpException::class);
        (new TaxAwareDispositionGuard())->assertIntact($this->folio());
    }

    public function test_closed_financial_date_blocks_unpaid_cancellation(): void
    {
        $this->fixture();
        DB::table('financial_day_closes')->insert(['hotel_id' => 2, 'business_date' => '2026-11-30']);
        $this->expectException(HttpException::class);
        DB::transaction(fn () => (new TaxAwareDispositionGuard())->assertUnpaidCancellation($this->folio()));
    }

    public function test_standard_refund_is_not_treated_as_vat_reversal(): void
    {
        $this->fixture();
        $this->expectException(HttpException::class);
        (new TaxAwareDispositionGuard())->assertRefundPath($this->folio(), 'confirmed');
    }

    public function test_existing_no_show_refund_path_requires_posting_activation(): void
    {
        $this->fixture();
        config(['financial_accounting.enable_no_show_refund_posting' => false]);
        $this->expectException(HttpException::class);
        (new TaxAwareDispositionGuard())->assertRefundPath($this->folio(), 'no_show');
    }

    public function test_legacy_folio_without_recorded_gross_snapshot_is_unaffected(): void
    {
        $guard = new TaxAwareDispositionGuard();
        self::assertFalse($guard->applies($this->folio()));
        $guard->assertRefundPath($this->folio(), 'confirmed');
    }
}
