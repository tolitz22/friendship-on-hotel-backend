<?php

declare(strict_types=1);

use App\Models\Hotel;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';

try {
    $app->make(Kernel::class)->bootstrap();
    $connection = DB::connection();
    if (! app()->environment('testing') || $connection->getDriverName() !== 'pgsql'
        || $connection->getConfig('host') !== '127.0.0.1' || (string) $connection->getConfig('port') !== '55432'
        || $connection->scalar('select current_database()') !== 'foh_qa_performance'
        || config('staff_messaging.realtime.enabled') || config('push.enabled')) {
        throw new RuntimeException('Expected the named local performance fixture with external delivery disabled.');
    }
    $hotels = Hotel::orderBy('name')->get();
    if ($hotels->pluck('name')->all() !== array_map(fn (int $i): string => sprintf('QA Load Property %02d', $i), range(1, 20))) {
        throw new RuntimeException('Expected the existing twenty-property QA fixture.');
    }
    $input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    if ($argv[1] === 'setup') {
        $output = DB::transaction(function () use ($hotels, $input): array {
            $fixtures = [];
            foreach ($hotels->take($input['count']) as $hotel) {
                $staff = [];
                foreach (['admin', 'front_desk', 'housekeeping'] as $role) {
                    $user = User::create(['name' => 'QA mixed '.$role, 'password' => $input['password'],
                        'email' => $input['run'].'-'.$hotel->id.'-'.$role.'@example.test']);
                    $hotel->memberships()->create(['user_id' => $user->id, 'role' => $role]);
                    $staff[$role] = ['email' => $user->email, 'id' => $user->id];
                }
                $type = $hotel->roomTypes()->sole();
                $rate = DB::table('room_rate_plans')->insertGetId(['hotel_id' => $hotel->id,
                    'room_type_id' => $type->id, 'name' => 'Mixed workload '.$input['run'], 'currency' => 'PHP',
                    'nightly_minor' => 112000, 'created_by' => $staff['admin']['id']]);
                $fixtures[] = ['hotel' => $hotel->id, 'name' => $hotel->name, 'staff' => $staff, 'rate' => $rate,
                    'foreignHotel' => $hotels->first(fn (Hotel $other): bool => $other->id !== $hotel->id)->id,
                    'type' => $type->id, 'guest' => $hotel->guests()->min('id'),
                    'rooms' => $hotel->rooms()->orderBy('number')->limit(3)->pluck('id')->all(),
                    'date' => DB::table('financial_business_clocks')->where('hotel_id', $hotel->id)->value('business_date'),
                    'lastDeparture' => DB::table('reservation_records')->where('hotel_id', $hotel->id)->max('check_out')];
            }

            return $fixtures;
        });
    } elseif ($argv[1] === 'verify') {
        $output = [];
        foreach ($input as $stay) {
            $booking = DB::table('reservation_records')->where('hotel_id', $stay['hotel'])->where('id', $stay['booking'])->sole();
            $request = DB::table('reservation_booking_requests')->where('hotel_id', $stay['hotel'])->where('idempotency_key', $stay['key'])->sole();
            $folio = DB::table('reservation_folios')->where('hotel_id', $stay['hotel'])->where('reservation_record_id', $booking->id)->sole();
            $charge = DB::table('folio_entries')->where('hotel_id', $stay['hotel'])->where('folio_id', $folio->id)->sole();
            $payment = DB::table('folio_payment_records')->where('hotel_id', $stay['hotel'])->where('folio_id', $folio->id)->sole();
            $receipt = DB::table('cashier_shift_receipts')->where('hotel_id', $stay['hotel'])->where('reservation_record_id', $booking->id)->sole();
            $shift = DB::table('cashier_shifts')->where('hotel_id', $stay['hotel'])->where('id', $receipt->shift_id)->sole();
            $task = DB::table('housekeeping_tasks')->where('hotel_id', $stay['hotel'])->where('id', $stay['task'])->sole();
            $conversation = DB::table('staff_conversations')->where('hotel_id', $stay['hotel'])->where('id', $stay['conversation'])->sole();
            $message = DB::table('staff_messages')->where('conversation_id', $conversation->id)->where('client_id', $stay['clientId'])->sole();
            $overlaps = DB::table('reservation_records')->where('hotel_id', $stay['hotel'])->where('assigned_room_id', $booking->assigned_room_id)
                ->where('check_in', '<', $booking->check_out)->where('check_out', '>', $booking->check_in)
                ->where('lifecycle_state', 'confirmed')->count();
            $countedMinor = 162000;
            if (isset($stay['recovery'])) {
                $recovery = $stay['recovery'];
                $expense = DB::table('hotel_expenses')->where('hotel_id', $stay['hotel'])->where('id', $recovery['expense'])->sole();
                $payout = DB::table('cashier_expense_payouts')->where('hotel_id', $stay['hotel'])->where('expense_id', $expense->id)->sole();
                $journal = DB::table('financial_posting_journals')->where('hotel_id', $stay['hotel'])->where('id', $expense->journal_id)->sole();
                $lines = DB::table('financial_posting_lines')->where('journal_id', $journal->id)->get()->keyBy('account_code');
                if ((int) $payment->id !== $recovery['payment'] || (int) $shift->id !== $recovery['shift']
                    || (int) $payout->shift_id !== (int) $shift->id || (int) $expense->amount_minor !== 5000
                    || (int) $journal->id !== $recovery['journal'] || $journal->source_type !== 'cash_expense' || $lines->count() !== 2
                    || (int) $lines->get('operating_expense')?->debit_minor !== 5000
                    || (int) $lines->get('cashier_cash')?->credit_minor !== 5000
                    || (int) $lines->sum('debit_minor') !== 5000 || (int) $lines->sum('credit_minor') !== 5000) {
                    throw new RuntimeException('The recovered payment and expense do not match the drawer and journal.');
                }
                $countedMinor -= 5000;
            }
            if ((int) $request->reservation_record_id !== $stay['booking'] || (int) $booking->assigned_room_id !== $stay['room']
                || $overlaps !== 1 || (int) $charge->amount_minor !== 112000
                || (int) $payment->amount_minor !== 112000 || (int) $receipt->net_receipt_minor !== 112000
                || (int) $receipt->payment_id !== (int) $payment->id || $payment->status !== 'staff_confirmed'
                || $shift->status !== 'reconciled' || (int) $shift->expected_cash_minor !== $countedMinor
                || (int) $shift->counted_cash_minor !== $countedMinor || (int) $shift->variance_minor !== 0
                || $task->status !== 'done' || (int) $task->completed_by !== $stay['housekeeper']
                || (int) $message->sender_id !== $stay['manager']) {
                throw new RuntimeException('Persisted mixed workload state does not reconcile for booking '.$booking->id.'.');
            }
            $output[] = (int) $receipt->net_receipt_minor;
        }
    } else {
        throw new RuntimeException('Expected setup or verify mode.');
    }
    echo json_encode($output, JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception::class.': '.$exception->getMessage().PHP_EOL);
    exit(1);
}
