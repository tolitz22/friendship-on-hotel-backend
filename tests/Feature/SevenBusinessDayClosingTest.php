<?php

declare(strict_types=1);

use App\Models\Hotel;
use App\Models\HotelMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

it('carries cashier evidence and approved variances through seven consecutive API closes', function (): void {
    config([
        'financial_accounting.enable_cash_variance_disposition' => true,
        'financial_accounting.enable_live_folio_tax' => false,
    ]);
    $start = new DateTimeImmutable('2026-12-01T10:00:00+08:00');
    $this->travelTo($start);
    $hotel = Hotel::create(['name' => 'Synthetic seven-day closing', 'timezone' => 'Asia/Manila']);
    $staff = static function (string $role) use ($hotel): User {
        $user = User::create([
            'name' => 'Synthetic '.$role,
            'email' => 'seven-day-'.$role.'@example.test',
            'password' => 'unused-test-password',
        ]);
        HotelMembership::create(['hotel_id' => $hotel->id, 'user_id' => $user->id, 'role' => $role]);

        return $user;
    };
    $cashier = $staff('front_desk');
    $manager = $staff('admin');
    $base = '/api/v1/hotels/'.$hotel->id;
    $clock = $base.'/finance/business-day';
    $managerAbilities = ['hotel:read', 'hotel:write'];
    $cashierAbilities = ['hotel:read', 'booking:write'];

    Sanctum::actingAs($manager, $managerAbilities);
    $this->postJson($clock.'/initialize', ['businessDate' => '2026-12-01'])->assertCreated();

    $expectedDates = [];
    foreach ([0, 0, 0, 0, -2500, 1200, 0] as $offset => $variance) {
        $day = $start->modify("+{$offset} days");
        $next = $day->modify('+1 day');
        $date = $day->format('Y-m-d');
        $expectedDates[] = $date;
        $this->travelTo($day);

        Sanctum::actingAs($cashier, $cashierAbilities);
        $shiftId = $this->postJson($base.'/cashier-shifts', ['openingFloatMinor' => 50000])
            ->assertCreated()->json('data.id');
        $shift = $base.'/cashier-shifts/'.$shiftId;
        $count = 50000 + $variance;
        $this->postJson($shift.'/close', ['countedCashMinor' => $count])
            ->assertOk()->assertJsonPath('data.status', 'submitted')
            ->assertJsonPath('data.expectedCashMinor', 50000)->assertJsonPath('data.varianceMinor', $variance);

        Sanctum::actingAs($manager, $managerAbilities);
        if ($variance === 0) {
            $this->postJson($shift.'/reconcile', ['decision' => 'reconcile', 'note' => 'Independent synthetic cash count review.'])
                ->assertOk()->assertJsonPath('data.status', 'reconciled');
        } else {
            $this->postJson($shift.'/reconcile', ['decision' => 'flag', 'note' => 'Synthetic drawer discrepancy requires recount.'])
                ->assertOk();
            Sanctum::actingAs($cashier, $cashierAbilities);
            $recount = $this->postJson($shift.'/recount', [
                'countedCashMinor' => $count,
                'evidenceReference' => 'QA-COUNT-'.$date,
                'note' => 'Synthetic recount confirms original variance.',
            ])->assertOk()->json('data.latestRecount.id');

            Sanctum::actingAs($manager, $managerAbilities);
            $this->postJson($shift.'/approve-variance', [
                'recountId' => $recount,
                'treatment' => $variance < 0 ? 'shortage_expense' : 'overage_income',
                'note' => 'Independent synthetic recount and variance review.',
                'confirmed' => true,
            ])->assertOk()->assertJsonPath('data.status', 'reconciled')
                ->assertJsonPath('data.varianceMinor', $variance);
        }

        $this->travelTo($next);
        $this->postJson($base.'/night-audit/review', [
            'date' => $date, 'decision' => 'clear', 'acknowledged' => true,
            'note' => 'Reviewed synthetic cash custody and reconciled drawer.',
        ])->assertCreated();
        $closeRequest = ['businessDate' => $date, 'acknowledged' => true];
        $this->postJson($clock.'/close', $closeRequest)->assertOk()
            ->assertJsonPath('data.nextBusinessDate', $next->format('Y-m-d'));
        $this->postJson($clock.'/close', $closeRequest)->assertUnprocessable();
        $this->getJson($clock)->assertOk()->assertJsonPath('data.version', $offset + 1);

        $lines = DB::table('financial_posting_lines as line')
            ->join('financial_posting_journals as journal', 'journal.id', '=', 'line.journal_id')
            ->where('journal.hotel_id', $hotel->id)->where('journal.business_date', $date)
            ->get(['line.account_code', 'line.debit_minor', 'line.credit_minor']);
        expect($lines)->toHaveCount($variance === 0 ? 0 : 2)
            ->and((int) $lines->sum('debit_minor'))->toBe(abs($variance))
            ->and((int) $lines->sum('credit_minor'))->toBe(abs($variance));
        if ($variance !== 0) {
            $cash = $lines->firstWhere('account_code', 'cashier_cash');
            expect($cash)->not->toBeNull()
                ->and((int) $cash->debit_minor - (int) $cash->credit_minor)->toBe($variance);
        }
    }

    $this->assertDatabaseHas('financial_business_clocks', [
        'hotel_id' => $hotel->id, 'business_date' => '2026-12-08', 'version' => 7,
    ]);
    $this->assertDatabaseCount('cashier_shifts', 7);
    $this->assertDatabaseCount('financial_posting_journals', 2);
    expect(DB::table('financial_day_closes')->where('hotel_id', $hotel->id)
        ->orderBy('business_date')->pluck('business_date')->all())->toBe($expectedDates);
});
