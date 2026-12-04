<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Reservations\FolioAccountingService;
use App\Http\Controllers\Api\FinanceFolioIndexController;
use App\Models\Hotel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Isolated database contract: no production hotel, payment provider, or real funds. */
final class FinanceFolioIndexTest extends TestCase
{
    private ?string $previousConnection = null;
    private bool $ownsContractSchema = false;
    private const CONTRACT_CONNECTION = 'finance_folio_index_contract';

    protected function setUp(): void
    {
        parent::setUp();
        // Use a private database, never replace migrated application tables.
        $this->previousConnection = DB::getDefaultConnection();
        if (DB::connection()->getDriverName() === 'sqlite') {
            config(['database.connections.'.self::CONTRACT_CONNECTION => [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
                'foreign_key_constraints' => true,
            ]]);
            DB::purge(self::CONTRACT_CONNECTION);
            DB::setDefaultConnection(self::CONTRACT_CONNECTION);
        } elseif (Schema::hasTable('hotels') || Schema::hasTable('reservation_records')) {
            throw new \RuntimeException('FinanceFolioIndexTest requires an empty disposable test database.');
        }
        $this->ownsContractSchema = true;
        foreach (['folio_settlement_signoffs','folio_payment_records','folio_adjustments',
            'folio_entries','reservation_folios','reservation_records','guests'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::create('guests', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('hotel_id');
            $t->string('first_name'); $t->string('last_name');
        });
        Schema::create('reservation_records', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('hotel_id'); $t->unsignedBigInteger('guest_id')->nullable();
            $t->string('reference');
            $t->date('check_in'); $t->date('check_out'); $t->string('lifecycle_state');
            $t->boolean('is_complimentary')->default(false);
        });
        Schema::create('reservation_folios', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('hotel_id'); $t->unsignedBigInteger('reservation_record_id');
            $t->string('currency');
        });
        Schema::create('folio_entries', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('hotel_id'); $t->unsignedBigInteger('folio_id');
            $t->bigInteger('amount_minor');
        });
        Schema::create('folio_adjustments', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('hotel_id'); $t->unsignedBigInteger('folio_id');
            $t->string('kind'); $t->bigInteger('amount_minor');
        });
        Schema::create('folio_payment_records', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('hotel_id'); $t->unsignedBigInteger('folio_id');
            $t->string('status'); $t->bigInteger('amount_minor');
            // Match the migrated ledger contract; real engines reject nonexistent columns.
            $t->string('method')->default('cash');
        });
        Schema::create('folio_settlement_signoffs', function (Blueprint $t): void {
            $t->id(); $t->unsignedBigInteger('hotel_id'); $t->unsignedBigInteger('folio_id');
        });
    }

    protected function tearDown(): void
    {
        try {
            if ($this->ownsContractSchema) {
                foreach (['folio_settlement_signoffs', 'folio_payment_records', 'folio_adjustments',
                    'folio_entries', 'reservation_folios', 'reservation_records', 'guests'] as $name) {
                    Schema::dropIfExists($name);
                }
            }
        } finally {
            if ($this->previousConnection !== null && DB::getDefaultConnection() === self::CONTRACT_CONNECTION) {
                DB::purge(self::CONTRACT_CONNECTION);
                DB::setDefaultConnection($this->previousConnection);
            }
            parent::tearDown();
        }
    }

    private function seedFolio(int $hotelId, int $bookingId, int $folioId, string $reference): void
    {
        DB::table('reservation_records')->insert([
            'id' => $bookingId, 'hotel_id' => $hotelId, 'reference' => $reference,
            'check_in' => '2026-11-19', 'check_out' => '2026-11-20',
            'lifecycle_state' => 'confirmed',
        ]);
        DB::table('reservation_folios')->insert([
            'id' => $folioId, 'hotel_id' => $hotelId,
            'reservation_record_id' => $bookingId, 'currency' => 'PHP',
        ]);
    }

    private function index(int $hotelId, array $params = []): array
    {
        $hotel = new Hotel();
        $hotel->id = $hotelId;
        $request = Request::create('/api/v1/finance/folios', 'GET', $params);
        $response = (new FinanceFolioIndexController())($request, $hotel, new FolioAccountingService());
        return $response->getData(true);
    }

    public function test_lists_only_selected_hotel_and_computes_posted_provisional_amounts(): void
    {
        $this->seedFolio(1, 11, 101, 'HOTEL-A-11');
        $this->seedFolio(2, 22, 202, 'HOTEL-B-22');
        DB::table('folio_entries')->insert([
            ['hotel_id' => 1, 'folio_id' => 101, 'amount_minor' => 15000],
            ['hotel_id' => 2, 'folio_id' => 202, 'amount_minor' => 50000],
        ]);
        DB::table('folio_adjustments')->insert([
            'hotel_id' => 1, 'folio_id' => 101, 'kind' => 'credit', 'amount_minor' => 1000,
        ]);
        DB::table('folio_payment_records')->insert([
            'hotel_id' => 1, 'folio_id' => 101, 'status' => 'pending_review', 'amount_minor' => 4000,
        ]);
        $result = $this->index(1);
        self::assertSame(1, $result['meta']['total']);
        self::assertSame('11', $result['data'][0]['bookingId']);
        self::assertSame('PHP', $result['data'][0]['currency']);
        self::assertSame(14000, $result['data'][0]['netRecordedChargesMinor']);
        self::assertSame(4000, $result['data'][0]['pendingReviewPaymentsMinor']);
        self::assertSame(0, $result['data'][0]['staffConfirmedPaymentsMinor']);
        self::assertTrue($result['meta']['paymentEvidenceNotIndependentlyVerified']);
    }

    public function test_guest_name_search_is_restricted_to_the_selected_hotel(): void
    {
        DB::table('guests')->insert([
            ['id' => 1, 'hotel_id' => 1, 'first_name' => 'Maria', 'last_name' => 'Santos'],
            ['id' => 2, 'hotel_id' => 2, 'first_name' => 'Maria', 'last_name' => 'Santos'],
        ]);
        $this->seedFolio(1, 11, 101, 'ONE-A');
        $this->seedFolio(2, 12, 102, 'TWO-A');
        DB::table('reservation_records')->where('id', 11)->update(['guest_id' => 1]);
        DB::table('reservation_records')->where('id', 12)->update(['guest_id' => 2]);

        $result = $this->index(1, ['search' => 'Maria Santos']);
        self::assertSame(1, $result['meta']['total']);
        self::assertSame('11', $result['data'][0]['bookingId']);
        self::assertSame('Maria Santos', $result['data'][0]['guestName']);
    }

    public function test_search_and_pagination_do_not_leak_other_hotel_accounts(): void
    {
        $this->seedFolio(1, 10, 100, 'ONE-001');
        $this->seedFolio(1, 11, 101, 'ONE-002');
        $this->seedFolio(2, 12, 102, 'ONE-003');
        $page = $this->index(1, ['page' => 2, 'per_page' => 1]);
        self::assertSame(2, $page['meta']['total']);
        self::assertSame(2, $page['meta']['totalPages']);
        self::assertSame('10', $page['data'][0]['bookingId']);
        self::assertSame([], $this->index(1, ['search' => 'ONE-003'])['data']);
        self::assertSame('11', $this->index(1, ['search' => '11'])['data'][0]['bookingId']);
    }

    public function test_receipt_filter_excludes_closed_paid_signed_and_other_hotel_folios_before_pagination(): void
    {
        foreach ([10 => 'confirmed', 11 => 'checked_in', 12 => 'checked_out',
            13 => 'cancelled', 14 => 'no_show', 15 => 'confirmed', 16 => 'confirmed',
            17 => 'confirmed', 18 => 'confirmed', 19 => 'confirmed'] as $id => $state) {
            $this->seedFolio(1, $id, $id + 100, 'RECEIPT-'.$id);
            DB::table('reservation_records')->where('id', $id)->update(['lifecycle_state' => $state]);
            DB::table('folio_entries')->insert([
                'hotel_id' => 1, 'folio_id' => $id + 100, 'amount_minor' => $id === 19 ? 0 : 10000,
            ]);
        }
        $this->seedFolio(2, 20, 120, 'RECEIPT-20');
        DB::table('folio_entries')->insert(['hotel_id' => 2, 'folio_id' => 120, 'amount_minor' => 10000]);
        DB::table('folio_payment_records')->insert([
            ['hotel_id' => 1, 'folio_id' => 115, 'status' => 'staff_confirmed', 'amount_minor' => 10000],
            ['hotel_id' => 1, 'folio_id' => 116, 'status' => 'pending_review', 'amount_minor' => 10000],
            ['hotel_id' => 1, 'folio_id' => 111, 'status' => 'staff_confirmed', 'amount_minor' => 2000],
        ]);
        DB::table('folio_settlement_signoffs')->insert(['hotel_id' => 1, 'folio_id' => 117]);
        DB::table('reservation_folios')->where('id', 118)->update(['currency' => 'USD']);

        $params = ['receipt_eligible' => 1, 'per_page' => 1];
        $first = $this->index(1, $params);
        self::assertSame(2, $first['meta']['total']);
        self::assertSame(2, $first['meta']['totalPages']);
        self::assertSame('11', $first['data'][0]['bookingId']);
        self::assertSame('10', $this->index(1, $params + ['page' => 2])['data'][0]['bookingId']);
        self::assertSame([], $this->index(1, $params + ['search' => 'RECEIPT-12'])['data']);
        self::assertSame('10', $this->index(1, $params + ['search' => 'RECEIPT-10'])['data'][0]['bookingId']);
        self::assertSame(10, $this->index(1)['meta']['total']);
    }

    public function test_missing_optional_signoff_history_does_not_break_billing_directory(): void
    {
        $this->seedFolio(1, 10, 100, 'ONE-010');
        Schema::drop('folio_settlement_signoffs');
        $result = $this->index(1);
        self::assertSame(1, $result['meta']['total']);
        self::assertFalse($result['meta']['signoffRecordsAvailable']);
        self::assertNull($result['data'][0]['signed']);
        self::assertTrue($result['data'][0]['provisionalOnly']);
    }

    public function test_signed_folios_are_marked_without_claiming_bank_verification(): void
    {
        $this->seedFolio(1, 10, 100, 'ONE-010');
        DB::table('folio_settlement_signoffs')->insert(['hotel_id' => 1, 'folio_id' => 100]);
        $result = $this->index(1);
        self::assertTrue($result['data'][0]['signed']);
        self::assertTrue($result['data'][0]['provisionalOnly']);
    }

    public function test_unrevised_ledger_reads_do_not_grow_with_page_size(): void
    {
        for ($booking = 1; $booking <= 20; $booking++) {
            $this->seedFolio(1, $booking, $booking + 100, 'QA-'.$booking);
            DB::table('folio_entries')->insert([
                'hotel_id' => 1, 'folio_id' => $booking + 100, 'amount_minor' => 10000,
            ]);
        }
        DB::table('folio_entries')->insert(['hotel_id' => 2, 'folio_id' => 120, 'amount_minor' => 999999]);
        DB::table('folio_adjustments')->insert([
            ['hotel_id' => 1, 'folio_id' => 120, 'kind' => 'credit', 'amount_minor' => 1000],
            ['hotel_id' => 2, 'folio_id' => 120, 'kind' => 'debit', 'amount_minor' => 999999],
        ]);
        DB::table('folio_payment_records')->insert([
            ['hotel_id' => 1, 'folio_id' => 120, 'status' => 'staff_confirmed', 'amount_minor' => 5000],
            ['hotel_id' => 1, 'folio_id' => 120, 'status' => 'pending_review', 'amount_minor' => 4000],
            ['hotel_id' => 2, 'folio_id' => 120, 'status' => 'pending_review', 'amount_minor' => 999999],
        ]);

        DB::enableQueryLog();
        try {
            DB::flushQueryLog();
            $this->index(1, ['per_page' => 1]);
            $single = count(DB::getQueryLog());
            DB::flushQueryLog();
            $page = $this->index(1, ['per_page' => 20]);
            self::assertSame($single, count(DB::getQueryLog()));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        self::assertCount(20, $page['data']);
        self::assertSame('20', $page['data'][0]['bookingId']);
        self::assertSame(9000, $page['data'][0]['netRecordedChargesMinor']);
        self::assertSame(5000, $page['data'][0]['staffConfirmedPaymentsMinor']);
        self::assertSame(4000, $page['data'][0]['pendingReviewPaymentsMinor']);
        self::assertSame(10000, $page['data'][19]['netRecordedChargesMinor']);
    }
}
