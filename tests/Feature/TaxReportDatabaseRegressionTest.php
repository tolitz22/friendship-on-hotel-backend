<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Finance\TaxSummaryReportService;
use App\Services\Finance\TaxTransactionReportService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class TaxReportDatabaseRegressionTest extends TestCase
{
    private string $originalConnection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalConnection = DB::getDefaultConnection();
        config(['database.connections.tax_report_fixture' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
        ]]);
        DB::setDefaultConnection('tax_report_fixture');
        Schema::create('financial_business_clocks', function (Blueprint $t): void {
            $t->id(); $t->integer('hotel_id'); $t->date('business_date');
        });
        Schema::create('financial_tax_policies', function (Blueprint $t): void {
            $t->id(); $t->integer('hotel_id'); $t->string('classification');
            $t->string('price_mode'); $t->integer('rate_bps');
        });
        Schema::create('reservation_records', function (Blueprint $t): void {
            $t->id(); $t->integer('hotel_id'); $t->string('reference');
        });
        Schema::create('financial_posting_journals', function (Blueprint $t): void {
            $t->id(); $t->integer('hotel_id'); $t->date('business_date');
            $t->string('currency'); $t->string('source_type'); $t->string('source_reference');
            $t->integer('reverses_journal_id')->nullable();
        });
        Schema::create('financial_posting_lines', function (Blueprint $t): void {
            $t->id(); $t->integer('journal_id'); $t->integer('line_number');
            $t->string('account_code'); $t->integer('credit_minor'); $t->integer('debit_minor');
        });
        Schema::create('financial_folio_night_assessments', function (Blueprint $t): void {
            $t->id(); $t->integer('hotel_id'); $t->integer('reservation_record_id');
            $t->integer('folio_entry_id'); $t->integer('tax_policy_id'); $t->date('stay_date');
            $t->string('status'); $t->string('benefit_kind');
            foreach (['gross_minor','folio_credit_minor','room_revenue_minor','vat_minor','payable_minor','source_journal_id'] as $key) $t->integer($key);
            $t->integer('vat_journal_id')->nullable(); $t->integer('benefit_journal_id')->nullable();
        });
        Schema::create('financial_folio_night_corrections', function (Blueprint $t): void {
            $t->id(); $t->integer('hotel_id'); $t->integer('assessment_id');
            $t->integer('journal_id'); $t->string('status');
            $t->integer('vat_minor'); $t->integer('room_revenue_minor'); $t->integer('folio_credit_minor');
        });
    }

    protected function tearDown(): void
    {
        DB::purge('tax_report_fixture');
        DB::setDefaultConnection($this->originalConnection);
        parent::tearDown();
    }

    private function journal(int $hotel, string $date, string $type, string $ref, int $vat): int
    {
        $id = DB::table('financial_posting_journals')->insertGetId([
            'hotel_id' => $hotel, 'business_date' => $date, 'currency' => 'PHP',
            'source_type' => $type, 'source_reference' => $ref,
        ]);
        if ($vat !== 0) DB::table('financial_posting_lines')->insert([
            'journal_id' => $id, 'line_number' => 1, 'account_code' => 'VAT_PAYABLE',
            'credit_minor' => max(0, $vat), 'debit_minor' => max(0, -$vat),
        ]);
        return (int) $id;
    }

    private function assessment(int $hotel, int $id): void
    {
        DB::table('financial_tax_policies')->insert(['id' => $id, 'hotel_id' => $hotel,
            'classification' => 'vat_standard', 'price_mode' => 'exclusive', 'rate_bps' => 1200]);
        DB::table('reservation_records')->insert(['id' => $id, 'hotel_id' => $hotel, 'reference' => 'BK-'.$id]);
        $source = $this->journal($hotel, '2026-11-30', 'folio_deferred', 'folio-entry-'.$id, 0);
        $vat = $this->journal($hotel, '2026-11-30', 'vat_liability', (string) $id, 30000);
        DB::table('financial_folio_night_assessments')->insert([
            'id' => $id, 'hotel_id' => $hotel, 'reservation_record_id' => $id, 'folio_entry_id' => $id,
            'tax_policy_id' => $id, 'stay_date' => '2026-11-30', 'status' => 'approved', 'benefit_kind' => 'none',
            'gross_minor' => 280000, 'folio_credit_minor' => 0, 'room_revenue_minor' => 250000,
            'vat_minor' => 30000, 'payable_minor' => 280000, 'source_journal_id' => $source, 'vat_journal_id' => $vat,
        ]);
    }

    public function test_report_register_and_export_agree_without_other_hotel_records(): void
    {
        $this->assessment(2, 11);
        $this->assessment(3, 12);
        $this->journal(2, '2026-10-31', 'vat_liability', 'old', 10000);
        $correction = $this->journal(2, '2026-11-30', 'folio_tax_correction', '21', -5000);
        DB::table('financial_folio_night_corrections')->insert([
            'id' => 21, 'hotel_id' => 2, 'assessment_id' => 11, 'journal_id' => $correction,
            'status' => 'approved', 'vat_minor' => 25000, 'room_revenue_minor' => 255000, 'folio_credit_minor' => 0,
        ]);
        $this->journal(2, '2026-12-01', 'vat_liability', 'future', 90000);
        $range = ['from' => '2026-11-01', 'to' => '2026-11-30'];
        $report = (new TaxSummaryReportService())->report(2, $range['from'], $range['to']);
        $register = new TaxTransactionReportService();
        $sales = $register->rows(2, [...$range, 'kind' => 'sales', 'classification' => 'vat_standard'], true);
        $vat = $register->rows(2, [...$range, 'kind' => 'ledger'], true);
        self::assertSame(['11'], array_column($sales['rows'], 'id'));
        self::assertSame($report['originalAssessments']['vatMinor'], array_sum(array_column($sales['rows'], 'vatMinor')));
        self::assertSame($report['liability']['netMovementMinor'], array_sum(array_column($vat['rows'], 'netMinor')));
        self::assertSame(35000, $report['liability']['closingMinor']);
        self::assertSame(250000, $report['originalAssessments']['netMinor']);
        $detail = $register->detail(2, [...$range, 'kind' => 'sales'], 11);
        self::assertSame('21', $detail['corrections'][0]['id']);
        self::assertSame('11', $detail['linkedAssessment']['bookingId']);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $register->detail(2, [...$range, 'kind' => 'sales'], 12);
    }
}
