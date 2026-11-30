<?php

declare(strict_types=1);

use App\Models\Hotel;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (getenv('APP_ENV') !== 'testing' || getenv('DB_HOST') !== '127.0.0.1'
    || getenv('DB_PORT') !== '55432' || getenv('DB_DATABASE') !== 'foh_qa_performance'
    || DB::getDriverName() !== 'pgsql' || DB::scalar('select current_database()') !== 'foh_qa_performance') {
    throw new RuntimeException('This fixture requires the named local PostgreSQL performance database.');
}
$password = getenv('FOH_QA_PERFORMANCE_PASSWORD');
if (strlen((string) $password) < 16 || DB::table('hotels')->exists() || DB::table('users')->exists()) {
    throw new RuntimeException('Set a synthetic password and use a newly migrated empty fixture.');
}

DB::transaction(static function () use ($password): void {
    $admin = User::create(['name' => 'Synthetic QA reader', 'email' => 'qa-load@example.test', 'password' => $password]);
    $clock = now('Asia/Manila')->startOfDay()->toImmutable();
    $timestamps = ['created_at' => now(), 'updated_at' => now()];
    for ($tenant = 1; $tenant <= 20; $tenant++) {
        $property = Hotel::create(['name' => sprintf('QA Load Property %02d', $tenant), 'timezone' => 'Asia/Manila', 'currency' => 'PHP']);
        $property->memberships()->create(['user_id' => $admin->id, 'role' => 'admin']);
        $type = $property->roomTypes()->create(['name' => 'Synthetic Standard', 'max_occupancy' => 2]);
        DB::table('financial_business_clocks')->insert([
            'hotel_id' => $property->id, 'business_date' => $clock->toDateString(), 'status' => 'open',
        ]);
        DB::table('financial_accounting_periods')->insert([
            'hotel_id' => $property->id, 'starts_on' => $clock->startOfMonth()->toDateString(),
            'ends_on' => $clock->endOfMonth()->toDateString(), 'status' => 'open',
        ]);

        for ($number = 1; $number <= 50; $number++) {
            $room = $property->rooms()->create(['room_type_id' => $type->id, 'number' => sprintf('QA-%03d', $number)]);
            $guest = $property->guests()->create(['first_name' => 'Synthetic', 'last_name' => 'Guest '.$number]);
            foreach (['history' => $clock->subDays(30), 'arrival' => $clock] as $kind => $arrival) {
                $booking = DB::table('reservation_records')->insertGetId([
                    'hotel_id' => $property->id, 'room_type_id' => $type->id, 'assigned_room_id' => $room->id,
                    'guest_id' => $guest->id, 'reference' => 'QA-'.$kind.'-'.$number,
                    'check_in' => $arrival->toDateString(), 'check_out' => $arrival->addDay()->toDateString(),
                    'lifecycle_state' => $kind === 'history' ? 'checked_out' : 'confirmed',
                ] + $timestamps);
                $folio = DB::table('reservation_folios')->insertGetId([
                    'hotel_id' => $property->id, 'reservation_record_id' => $booking, 'created_by' => $admin->id, 'currency' => 'PHP',
                ] + $timestamps);
                DB::table('folio_entries')->insert([
                    'hotel_id' => $property->id, 'folio_id' => $folio, 'entry_type' => 'room_night',
                    'description' => 'Synthetic room night', 'amount_minor' => 112000,
                    'stay_date' => $arrival->toDateString(), 'actor_id' => $admin->id,
                ] + $timestamps);
            }
        }
    }
    printf("Created 20 synthetic hotels with 50 rooms and 100 reservations each for %s.\n", $clock->toDateString());
});
