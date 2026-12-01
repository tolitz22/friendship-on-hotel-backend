<?php

declare(strict_types=1);

use App\Domain\Reservations\ReadinessEnforcementPolicyService;
use App\Domain\Reservations\RoomReadinessService;
use App\Models\Hotel;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

require __DIR__.'/support/real-engine-race-bootstrap.php';

$engine = DB::getDriverName();
if (! app()->environment('testing') || ! in_array($engine, ['mysql', 'pgsql'], true)
    || DB::connection()->getDatabaseName() !== 'friendship_on_hotel_test'
    || ! in_array(DB::connection()->getConfig('host'), ['127.0.0.1', 'localhost'], true)
    || ! function_exists('pcntl_fork')) {
    throw new RuntimeException('This benchmark requires PCNTL and the disposable loopback CI database.');
}

function readinessFixtures(int $staff, int $properties, int $rounds, string $run): array
{
    $hotels = [];
    $fixtures = [];
    $syntheticHash = Hash::make(bin2hex(random_bytes(32)));
    DB::transaction(static function () use ($staff, $properties, $rounds, $run, $syntheticHash, &$hotels, &$fixtures): void {
        for ($index = 0; $index < $properties; $index++) {
            $hotel = Hotel::create(['name' => "QA readiness contention $run $staff/$properties/$index",
                'timezone' => 'Asia/Manila', 'currency' => 'PHP']);
            $hotels[] = [$hotel, $hotel->roomTypes()->create(['name' => 'QA Standard', 'max_occupancy' => 2])->id];
        }
        for ($index = 0; $index < $staff; $index++) {
            [$hotel, $type] = $hotels[$index % $properties];
            $actor = User::create(['name' => 'QA readiness staff', 'password' => $syntheticHash,
                'email' => "$run-$staff-$properties-$index@example.test"]);
            $hotel->memberships()->create(['user_id' => $actor->id, 'role' => 'admin', 'is_active' => true]);
            if ($index < $properties) {
                app(ReadinessEnforcementPolicyService::class)->change($hotel, $actor->id, [
                    'expectedRevision' => 0, 'enforceAtCheckIn' => true, 'reason' => 'Isolated contention benchmark.',
                ]);
            }
            $rooms = [];
            for ($round = 0; $round < $rounds; $round++) {
                $rooms[] = $hotel->rooms()->create(['room_type_id' => $type, 'number' => "QA-$index-$round"])->id;
            }
            $fixtures[] = ['hotel' => $hotel, 'actor' => $actor->id, 'rooms' => $rooms];
        }
    });

    return $fixtures;
}

function readinessWorker($pipe, array $fixture, string $engine): never
{
    $hotel = $fixture['hotel'];
    $metrics = [];
    $lockQueries = [];
    try {
        DB::statement($engine === 'mysql' ? 'SET SESSION innodb_lock_wait_timeout = 10' : "SET lock_timeout TO '10000ms'");
        $connectionId = $engine === 'pgsql' ? DB::scalar('select pg_backend_pid()') : DB::scalar('select connection_id()');
        DB::listen(static function (QueryExecuted $query) use (&$lockQueries): void {
            if (preg_match('/\bhotels\b.*\bfor update\b/i', $query->sql)) {
                $lockQueries[] = $query->time;
            }
        });
        fwrite($pipe, $connectionId."\n");
        if (trim((string) fgets($pipe)) !== 'go') {
            exit(2);
        }
        foreach ($fixture['rooms'] as $room) {
            $started = hrtime(true);
            try {
                $result = app(RoomReadinessService::class)->inspect($hotel, $room, $fixture['actor'], [
                    'cleaningVerified' => true, 'safetyVerified' => true, 'amenitiesVerified' => true,
                    'note' => 'Synthetic readiness inspection under measured concurrency.',
                ]);
                $outcome = $result['advisoryReady'] && $result['enforcedAtCheckIn'] ? 'approved' : 'invalid_readiness';
            } catch (QueryException $error) {
                $outcome = readinessDatabaseFailure($engine, $error);
            }
            $metrics[] = ['outcome' => $outcome, 'ms' => (hrtime(true) - $started) / 1_000_000];
        }
        fwrite($pipe, json_encode(['writes' => $metrics, 'lockQueries' => $lockQueries], JSON_THROW_ON_ERROR)."\n");
        exit(0);
    } catch (Throwable $error) {
        fwrite(STDERR, $error::class.': '.$error->getMessage().PHP_EOL);
        exit(1);
    }
}

function readinessDatabaseFailure(string $engine, QueryException $failure): string
{
    $code = $failure->errorInfo;
    if ($engine === 'pgsql') {
        return match ($code[0] ?? null) {
            '55P03' => 'timeout', '40P01' => 'deadlock', default => throw $failure,
        };
    }

    return match ((int) ($code[1] ?? 0)) {
        1205 => 'timeout', 1213 => 'deadlock', default => throw $failure,
    };
}

function readinessDatabaseCounters(string $engine): array
{
    if ($engine === 'pgsql') {
        return ['deadlocks' => (int) DB::scalar('select deadlocks from pg_stat_database where datname=current_database()')];
    }

    $counters = collect(DB::select("show global status where Variable_name in ('Innodb_row_lock_waits','Innodb_row_lock_time')"))
        ->mapWithKeys(static fn (object $value): array => [$value->Variable_name => (int) $value->Value])->all();
    $deadlocks = DB::scalar("select COUNT from information_schema.INNODB_METRICS where NAME='lock_deadlocks' and STATUS='enabled'");
    if ($deadlocks === null) {
        throw new RuntimeException('Enable the MySQL lock_deadlocks metric in the isolated benchmark database.');
    }

    return [...$counters, 'deadlocks' => (int) $deadlocks];
}

function measureReadinessWorkers(array $fixtures, string $engine): array
{
    DB::disconnect(); // Children must open their own connections after the fork.
    $workers = [];
    $reports = [];
    $waitingConnections = [];
    $concurrentWaiters = 0;
    try {
        foreach ($fixtures as $fixture) {
            [$parent, $child] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $pid = pcntl_fork();
            if ($pid === -1) {
                fclose($parent);
                fclose($child);
                throw new RuntimeException('Could not fork a readiness worker.');
            }
            if ($pid === 0) {
                fclose($parent);
                foreach ($workers as $existing) {
                    fclose($existing);
                }
                readinessWorker($child, $fixture, $engine);
            }
            fclose($child);
            stream_set_timeout($parent, 20);
            $workers[$pid] = $parent;
        }

        $connectionIds = [];
        foreach ($workers as $pipe) {
            $id = trim((string) fgets($pipe));
            if (! ctype_digit($id)) {
                throw new RuntimeException('A readiness worker did not establish its own connection.');
            }
            $connectionIds[] = (int) $id;
        }
        if (count(array_unique($connectionIds)) !== count($workers)) {
            throw new RuntimeException('Expected an independent database connection for every actor.');
        }
        $before = readinessDatabaseCounters($engine);
        $started = hrtime(true);
        foreach ($workers as $pipe) {
            fwrite($pipe, "go\n");
        }
        $pending = $workers;
        while ($pending !== []) {
            if (hrtime(true) - $started > 40_000_000_000) {
                throw new RuntimeException('Readiness workers exceeded the workload deadline.');
            }
            $readable = $pending;
            $write = $exceptions = null;
            if (stream_select($readable, $write, $exceptions, 0, 10_000) === false) {
                throw new RuntimeException('Could not read readiness worker sockets.');
            }
            if ($engine === 'pgsql') {
                $waiters = DB::table('pg_stat_activity')->whereIn('pid', $connectionIds)->where('wait_event_type', 'Lock')
                    ->pluck('pid')->all();
                $waitingConnections = array_merge($waitingConnections, $waiters);
                $concurrentWaiters = max($concurrentWaiters, count($waiters));
            }
            foreach ($readable as $pid => $pipe) {
                $reports[] = json_decode((string) fgets($pipe), true, flags: JSON_THROW_ON_ERROR);
                unset($pending[$pid]);
            }
        }
        $elapsed = (hrtime(true) - $started) / 1_000_000;
        $after = readinessDatabaseCounters($engine);
        if ($engine === 'pgsql') {
            $observed = ['sampledWaitingConnections' => count(array_unique($waitingConnections)),
                'maxSampledConcurrentWaiters' => $concurrentWaiters, 'serverDeadlocks' => $after['deadlocks'] - $before['deadlocks']];
        } else {
            $observed = ['serverRowLockWaits' => $after['Innodb_row_lock_waits'] - $before['Innodb_row_lock_waits'],
                'serverRowLockWaitMs' => $after['Innodb_row_lock_time'] - $before['Innodb_row_lock_time'],
                'serverDeadlocks' => $after['deadlocks'] - $before['deadlocks']];
        }
    } finally {
        foreach ($workers as $pipe) {
            fclose($pipe);
        }
        $failed = [];
        foreach (array_keys($workers) as $pid) {
            pcntl_waitpid($pid, $status);
            if (! pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0) {
                $failed[] = $pid;
            }
        }
        if ($failed !== []) {
            throw new RuntimeException('One or more independent readiness workers exited unsuccessfully.');
        }
    }

    return [$reports, $elapsed, $observed];
}

function readinessPercentiles(array $times): array
{
    sort($times, SORT_NUMERIC);
    if ($times === []) {
        throw new RuntimeException('No readiness latency measurements were returned.');
    }
    $percentile = static fn (float $p): float => round($times[(int) ceil(count($times) * $p) - 1], 2);

    return ['p50' => $percentile(.50), 'p95' => $percentile(.95), 'p99' => $percentile(.99)];
}

$rounds = 3;
$run = bin2hex(random_bytes(7));
foreach ([5, 25, 100] as $staff) {
    foreach ([1, min(10, $staff)] as $properties) {
        $fixture = readinessFixtures($staff, $properties, $rounds, $run);
        [$reports, $elapsed, $observed] = measureReadinessWorkers($fixture, $engine);
        $writes = array_merge(...array_column($reports, 'writes'));
        $queries = array_merge(...array_column($reports, 'lockQueries'));
        $outcomes = array_count_values(array_column($writes, 'outcome'));
        $expectedRooms = array_merge(...array_column($fixture, 'rooms'));
        $inspections = DB::table('room_readiness_inspections')->whereIn('room_id', $expectedRooms)->get()->keyBy('room_id');
        $events = DB::table('room_readiness_events')->whereIn('room_id', $expectedRooms)->get();
        $eventsByRoom = $events->keyBy('room_id');
        $matched = 0;
        foreach ($fixture as $work) {
            foreach ($work['rooms'] as $room) {
                $inspection = $inspections->get($room);
                $event = $eventsByRoom->get($room);
                $matched += (int) ($inspection?->status === 'approved' && (int) $inspection?->hotel_id === $work['hotel']->id
                    && (int) $inspection?->inspected_by === $work['actor'] && $event?->action === 'approved'
                    && (int) $event?->inspection_id === (int) $inspection->id && (int) $event?->hotel_id === $work['hotel']->id
                    && (int) $event?->actor_id === $work['actor']);
            }
        }
        $expected = $staff * $rounds;
        $persisted = DB::table('room_readiness_inspections')->whereIn('room_id', $expectedRooms)->count();
        echo json_encode(['engine' => $engine, 'run' => $run, 'staff' => $staff, 'properties' => $properties,
            'transactions' => count($writes), 'outcomes' => $outcomes, 'elapsedMs' => round($elapsed, 2),
            'writesPerSecond' => round(count($writes) / ($elapsed / 1000), 1),
            'transactionMs' => readinessPercentiles(array_column($writes, 'ms')), 'hotelLockQueryMs' => readinessPercentiles($queries),
            'databaseWaits' => $observed, 'linkedInspections' => $matched, 'events' => $events->count(),
        ], JSON_THROW_ON_ERROR).PHP_EOL;
        if ($outcomes !== ['approved' => $expected] || $matched !== $expected || $persisted !== $expected || $events->count() !== $expected
            || count($queries) !== $expected || $observed['serverDeadlocks'] !== 0) {
            throw new RuntimeException('Readiness contention did not finish with one approval and event per worker operation.');
        }
    }
}
