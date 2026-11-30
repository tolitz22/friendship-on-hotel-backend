<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Reservations\ActiveFolioChargeReader;
use App\Domain\Reservations\ActiveFolioEntryScope;
use App\Domain\Reservations\FolioAccountingService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class TaxDeltaFolioReaderTest extends TestCase
{
    private string $originalConnection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalConnection = DB::getDefaultConnection();
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('PDO SQLite required for isolated reader fixture.');
        }
        config(['database.connections.tax_delta_fixture' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
        ]]);
        DB::setDefaultConnection('tax_delta_fixture');
        Schema::create('folio_entries', function (Blueprint $t): void {
            $t->id(); $t->integer('hotel_id'); $t->integer('folio_id');
            $t->string('entry_type'); $t->date('stay_date');
            $t->integer('rate_plan_id'); $t->integer('amount_minor');
        });
        Schema::create('reservation_pricing_revisions', function (Blueprint $t): void {
            $t->id(); $t->integer('hotel_id'); $t->integer('folio_id'); $t->integer('reservation_record_id');
            $t->string('revision_mode'); $t->integer('retained_subtotal_minor');
            $t->date('old_check_in'); $t->date('old_check_out'); $t->date('new_check_in'); $t->date('new_check_out');
            $t->integer('original_subtotal_minor'); $t->integer('replacement_subtotal_minor');
        });
        Schema::create('reservation_pricing_revision_nights', function (Blueprint $t): void {
            $t->id(); $t->integer('revision_id'); $t->integer('original_entry_id')->nullable();
            $t->integer('replacement_entry_id')->nullable(); $t->integer('rate_plan_id');
            $t->date('stay_date'); $t->string('kind'); $t->integer('amount_minor');
        });
    }

    protected function tearDown(): void
    {
        DB::purge('tax_delta_fixture');
        DB::setDefaultConnection($this->originalConnection);
        parent::tearDown();
    }

    private function fixture(bool $remove, bool $add): object
    {
        $folio = (object) ['id' => 4, 'hotel_id' => 2, 'reservation_record_id' => 3];
        foreach ([11 => '2026-12-01', 12 => '2026-12-02'] as $id => $date) {
            DB::table('folio_entries')->insert(['id' => $id, 'hotel_id' => 2, 'folio_id' => 4,
                'entry_type' => 'room_night', 'stay_date' => $date, 'rate_plan_id' => 7, 'amount_minor' => 280000]);
        }
        DB::table('reservation_pricing_revisions')->insert(['id' => 1, 'hotel_id' => 2, 'folio_id' => 4,
            'reservation_record_id' => 3, 'revision_mode' => 'tax_delta', 'retained_subtotal_minor' => $remove ? 280000 : 560000,
            'old_check_in' => '2026-12-01', 'old_check_out' => '2026-12-03',
            'new_check_in' => $remove ? '2026-12-02' : '2026-12-01',
            'new_check_out' => $add ? '2026-12-04' : '2026-12-03',
            'original_subtotal_minor' => 560000, 'replacement_subtotal_minor' => 560000 - ($remove ? 280000 : 0) + ($add ? 300000 : 0)]);
        if ($remove) {
            DB::table('reservation_pricing_revision_nights')->insert(['revision_id' => 1, 'original_entry_id' => 11,
                'rate_plan_id' => 7, 'stay_date' => '2026-12-01', 'kind' => 'reversal', 'amount_minor' => 280000]);
        }
        if ($add) {
            DB::table('folio_entries')->insert(['id' => 13, 'hotel_id' => 2, 'folio_id' => 4,
                'entry_type' => 'room_night', 'stay_date' => '2026-12-03', 'rate_plan_id' => 7, 'amount_minor' => 300000]);
            DB::table('reservation_pricing_revision_nights')->insert(['revision_id' => 1, 'replacement_entry_id' => 13,
                'rate_plan_id' => 7, 'stay_date' => '2026-12-03', 'kind' => 'replacement', 'amount_minor' => 300000]);
        }
        return $folio;
    }

    public function test_removal_only_preserves_retained_entry(): void
    {
        $folio = $this->fixture(true, false);
        self::assertSame(280000, (int) (new ActiveFolioChargeReader())->amounts($folio)->sum('amount_minor'));
        self::assertEquals([12], ActiveFolioEntryScope::apply(DB::table('folio_entries'))->pluck('id')->all());
        self::assertSame(2, DB::table('folio_entries')->count());
    }

    public function test_addition_only_counts_new_charge_once(): void
    {
        $folio = $this->fixture(false, true);
        self::assertSame(860000, (int) (new ActiveFolioChargeReader())->amounts($folio)->sum('amount_minor'));
        self::assertSame(3, ActiveFolioEntryScope::apply(DB::table('folio_entries'))->count());
    }

    public function test_mixed_delta_preserves_history_and_reconciles(): void
    {
        $folio = $this->fixture(true, true);
        self::assertSame(580000, (int) (new ActiveFolioChargeReader())->amounts($folio)->sum('amount_minor'));
        self::assertEquals([12,13], ActiveFolioEntryScope::apply(DB::table('folio_entries'))->orderBy('id')->pluck('id')->all());
    }

    public function test_altered_reversal_amount_blocks_financial_read(): void
    {
        $folio = $this->fixture(true, true);
        DB::table('reservation_pricing_revision_nights')->where('kind', 'reversal')->update(['amount_minor' => 1]);
        $this->expectException(HttpException::class);
        (new ActiveFolioChargeReader())->amounts($folio);
    }

    public function test_altered_reversal_date_blocks_financial_read(): void
    {
        $folio = $this->fixture(true, true);
        DB::table('reservation_pricing_revision_nights')->where('kind', 'reversal')->update(['stay_date' => '2026-12-02']);
        $this->expectException(HttpException::class);
        (new ActiveFolioChargeReader())->amounts($folio);
    }

    public function test_altered_retained_charge_blocks_financial_read(): void
    {
        $folio = $this->fixture(true, true);
        DB::table('folio_entries')->where('id', 12)->update(['amount_minor' => 270000]);
        $this->expectException(HttpException::class);
        (new ActiveFolioChargeReader())->amounts($folio);
    }

    public function test_batch_summaries_still_validate_effective_revised_charges(): void
    {
        Schema::create('reservation_folios', function (Blueprint $table): void {
            $table->id();
            $table->integer('hotel_id');
            $table->integer('reservation_record_id');
        });
        Schema::create('folio_adjustments', function (Blueprint $table): void {
            $table->integer('hotel_id');
            $table->integer('folio_id');
            $table->string('kind');
            $table->integer('amount_minor');
        });
        Schema::create('folio_payment_records', function (Blueprint $table): void {
            $table->integer('hotel_id');
            $table->integer('folio_id');
            $table->string('status');
            $table->integer('amount_minor');
        });
        $revised = $this->fixture(true, true);
        $unrevised = (object) ['id' => 5, 'hotel_id' => 2, 'reservation_record_id' => 6, 'currency' => 'PHP'];
        DB::table('reservation_folios')->insert([(array) $revised, [
            'id' => 5, 'hotel_id' => 2, 'reservation_record_id' => 6,
        ]]);
        $revised->currency = 'PHP';
        DB::table('folio_entries')->insert([
            'hotel_id' => 2, 'folio_id' => 5, 'entry_type' => 'room_night',
            'stay_date' => '2026-12-01', 'rate_plan_id' => 7, 'amount_minor' => 140000,
        ]);

        $accounting = new FolioAccountingService();
        $folios = collect([$revised, $unrevised]);
        $summaries = $accounting->summariesForHotel(2, $folios);
        self::assertSame(580000, $summaries->get(4)['netRecordedChargesMinor']);
        self::assertSame(140000, $summaries->get(5)['netRecordedChargesMinor']);

        DB::table('reservation_pricing_revision_nights')->where('kind', 'reversal')->update(['amount_minor' => 1]);
        $this->expectException(HttpException::class);
        $accounting->summariesForHotel(2, $folios);
    }
}
