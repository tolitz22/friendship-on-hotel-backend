<?php

declare(strict_types=1);

use App\Models\Hotel;
use App\Models\User;
use App\Services\HotelNotificationService;
use App\Services\OperationalActivityNotifications;
use App\Services\FinancialActivityNotifications;
use App\Services\PushPreferences;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->hotel = Hotel::create(['name' => 'Notification QA', 'timezone' => 'Asia/Manila', 'currency' => 'PHP']);
    $this->other = Hotel::create(['name' => 'Other notification QA', 'timezone' => 'Asia/Manila', 'currency' => 'PHP']);
    $this->admin = User::create(['name' => 'Notification admin', 'email' => 'event-accuracy@example.test', 'password' => 'test-password', 'is_active' => true, 'must_change_password' => false]);
    $this->hotel->memberships()->create(['user_id' => $this->admin->id, 'role' => 'admin', 'is_active' => true]);
    $this->type = $this->hotel->roomTypes()->create(['name' => 'Standard', 'max_occupancy' => 2]);
    $this->room = $this->hotel->rooms()->create(['room_type_id' => $this->type->id, 'number' => 'QA101', 'floor_number' => 1]);
});

it('executes every expanded discovery query on a migrated empty hotel without leaking data', function (): void {
    $service = app(HotelNotificationService::class);
    expect($service->feed($this->hotel, true, $this->admin->id)['notifications'])->toBe([]);
    expect(iterator_to_array($service->all($this->hotel), false))->toBe([]);
    $preferences = app(PushPreferences::class)->get($this->hotel->id, $this->admin->id);
    expect($preferences)->toHaveCount(48);
    foreach (['hk_checkout_handoff','hk_arrival_urgent','hk_overdue','lost_found_registered','hk_assigned'] as $kind) {
        expect($preferences[$kind])->toBeTrue();
    }
    expect($service->feed($this->other, true, $this->admin->id)['notifications'])->toBe([]);
});

it('discovers a recent urgent escalation of an older work order once and suppresses it when resolved', function (): void {
    $order = DB::table('maintenance_work_orders')->insertGetId([
        'hotel_id' => $this->hotel->id, 'room_id' => $this->room->id,
        'title' => 'Synthetic maintenance', 'description' => 'QA', 'priority' => 'urgent',
        'status' => 'open', 'created_by' => $this->admin->id,
        'created_at' => now()->subDays(3), 'updated_at' => now(),
    ]);
    $event = function (string $before, string $after) use ($order): int {
        return DB::table('maintenance_work_order_events')->insertGetId([
            'hotel_id' => $this->hotel->id, 'work_order_id' => $order, 'actor_id' => $this->admin->id,
            'action' => 'updated', 'before_state' => json_encode(['priority' => $before]),
            'after_state' => json_encode(['priority' => $after]), 'created_at' => now(),
        ]);
    };
    $escalation = $event('high', 'urgent');
    $event('urgent', 'urgent');
    $service = app(OperationalActivityNotifications::class);
    $id = 'maintenance_urgent:'.$escalation;
    $alerts = collect(iterator_to_array($service->all($this->hotel), false))->where('kind', 'maintenance_urgent')->values();
    expect($alerts)->toHaveCount(1);
    expect($alerts[0]['id'])->toBe($id);
    expect($alerts[0]['orderId'])->toBe((string) $order);
    expect($service->current($this->other, $id))->toBeNull();
    DB::table('maintenance_work_orders')->where('id', $order)->update(['status' => 'resolved', 'resolved_at' => now()]);
    expect($service->current($this->hotel, $id))->toBeNull();
});

it('excludes rolled-back records and clears reconciled cashier action alerts', function (): void {
    $service = app(FinancialActivityNotifications::class);
    $insert = fn () => DB::table('cashier_shifts')->insertGetId([
        'hotel_id' => $this->hotel->id, 'cashier_id' => $this->admin->id,
        'currency' => 'PHP', 'status' => 'submitted', 'opening_float_minor' => 10000,
        'expected_cash_minor' => 10000, 'counted_cash_minor' => 9000, 'variance_minor' => -1000,
        'opened_at' => now()->subHour(), 'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::beginTransaction();
    $rolledBack = $insert();
    DB::rollBack();
    expect($service->current($this->hotel, 'cashier_discrepancy:'.$rolledBack))->toBeNull();
    $id = $insert();
    expect($service->current($this->hotel, 'cashier_discrepancy:'.$id)['shiftId'])->toBe((string) $id);
    expect($service->current($this->other, 'cashier_discrepancy:'.$id))->toBeNull();
    DB::table('cashier_shifts')->where('id', $id)->update(['status' => 'reconciled', 'reconciled_at' => now()]);
    expect($service->current($this->hotel, 'cashier_discrepancy:'.$id))->toBeNull();
});

it('scopes pending website notifications and removes them when resolved, expired or disabled',function():void{
    $id=(string)\Illuminate\Support\Str::uuid();
    DB::table('online_booking_holds')->insert(['id'=>$id,'hotel_id'=>$this->hotel->id,'room_type_id'=>$this->type->id,
        'check_in'=>now()->addDay()->toDateString(),'check_out'=>now()->addDays(2)->toDateString(),'status'=>'held',
        'expires_at'=>now()->addMinutes(15),'checkout_secret_hash'=>hash('sha256',$id),'quote_token_hash'=>hash('sha256','quote'.$id),
        'quote_snapshot'=>'{}','created_at'=>now(),'updated_at'=>now()]);
    DB::table('online_booking_requests')->insert(['hold_id'=>$id,'hotel_id'=>$this->hotel->id,'status'=>'pending',
        'guest_fingerprint'=>str_repeat('a',64),'guest_payload'=>'synthetic encrypted guest','created_at'=>now(),'updated_at'=>now()]);
    $service=app(HotelNotificationService::class);$key='website_booking_request:'.$id;
    $alert=$service->current($this->hotel,$key);
    expect($alert['requestId'])->toBe($id);
    expect($alert)->not->toHaveKey('guest');
    expect($service->current($this->other,$key))->toBeNull();
    expect(collect($service->feed($this->hotel,true)['notifications'])->where('id',$key))->toHaveCount(1);
    expect(collect($service->feed($this->hotel,false)['notifications'])->where('id',$key))->toHaveCount(0);
    $push=\App\Services\PushAlertPayload::make($this->hotel->id,$alert);
    expect($push['url'])->toBe('/settings?hotel='.$this->hotel->id.'&request='.$id);
    expect(app(\App\Services\OnlineBookingStaffNotifications::class)->summary($this->hotel)['pendingCount'])->toBe(1);
    DB::table('online_booking_policy_versions')->insert(['hotel_id'=>$this->hotel->id,'revision'=>1,
        'settings'=>json_encode(['notifyStaff'=>false]),'created_by'=>$this->admin->id,'created_at'=>now(),'updated_at'=>now()]);
    expect($service->current($this->hotel,$key))->toBeNull();
    expect(app(\App\Services\OnlineBookingStaffNotifications::class)->summary($this->hotel)['pendingCount'])->toBe(1);
    DB::table('online_booking_policy_versions')->where('hotel_id',$this->hotel->id)->update(['settings'=>json_encode(['notifyStaff'=>true])]);
    DB::table('online_booking_holds')->where('id',$id)->update(['expires_at'=>now()->subSecond()]);
    expect($service->current($this->hotel,$key))->toBeNull();
    expect(app(\App\Services\OnlineBookingStaffNotifications::class)->summary($this->hotel)['pendingCount'])->toBe(0);
    DB::table('online_booking_holds')->where('id',$id)->update(['expires_at'=>now()->addMinutes(10)]);
    DB::table('online_booking_requests')->where('hold_id',$id)->update(['status'=>'rejected']);
    expect($service->current($this->hotel,$key))->toBeNull();
});
