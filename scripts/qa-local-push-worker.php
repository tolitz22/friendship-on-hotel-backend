<?php

declare(strict_types=1);

use App\Models\Hotel;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\PushDeliveryQueue;
use App\Services\PushPreferences;
use App\Services\PushTransport;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

require __DIR__.'/support/real-engine-race-bootstrap.php';

// Deliberately public test fixture pair, shared with PushTransportTest semantics.
$publicKey = 'BO47AvaDmSumqle3_9AC5t0WqjMZWoqkvwBFIJ1OknVKvcaOHqaaHjjc9GOYKXrxxbVfwEkmlmTtmu930GTvBZE';
$privateKey = '1Hyg0MWyxYg7-pKbv6idMI0Dmlfx1NuMP_mk3YMnsus';
$db = DB::connection();
if (! app()->environment('testing') || getenv('FOH_QA_LOCAL_WRITES') !== 'isolated-fixture'
    || config('push.enabled') || $db->getDriverName() !== 'pgsql' || $db->getConfig('host') !== '127.0.0.1'
    || (string) $db->getConfig('port') !== '55432' || $db->scalar('select current_database()') !== 'foh_qa_performance'
    || PushSubscription::query()->exists()) {
    throw new RuntimeException('Use the named loopback performance fixture with delivery disabled and no registered devices.');
}
$hotels = Hotel::orderBy('name')->get();
if ($hotels->pluck('name')->all() !== array_map(static fn (int $i): string => sprintf('QA Load Property %02d', $i), range(1, 20))) {
    throw new RuntimeException('Expected the 20 synthetic workload properties.');
}

$run = bin2hex(random_bytes(8));
$clock = now()->startOfSecond()->toImmutable();
$queue = app(PushDeliveryQueue::class);
$planned = [];
$deviceIds = [];
$endpointHashes = [];
$conversationIds = [];
$receiverIds = [];
$retry = null;
$initialLease = null;
$db->beginTransaction();
try {
    Carbon::setTestNow($clock);
    foreach ($hotels as $position => $hotel) {
        $receiver = User::create(['name' => 'QA isolated push recipient', 'email' => "$run-$position@example.test",
            'password' => bin2hex(random_bytes(24))]);
        $receiverIds[] = $receiver->id;
        $hotel->memberships()->create(['user_id' => $receiver->id, 'role' => 'admin']);
        $sender = $hotel->memberships()->where('role', 'admin')->orderBy('id')->value('user_id');
        $prefs = array_fill_keys(PushPreferences::KINDS, false);
        $prefs['staff_message'] = true;
        app(PushPreferences::class)->put($hotel->id, $receiver->id, $prefs);
        $conversation = DB::table('staff_conversations')->insertGetId([
            'hotel_id' => $hotel->id, 'kind' => 'group', 'title' => 'Synthetic worker benchmark',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $conversationIds[] = $conversation;
        DB::table('staff_conversation_members')->insert([
            ['conversation_id' => $conversation, 'user_id' => $sender, 'created_at' => now(), 'updated_at' => now()],
            ['conversation_id' => $conversation, 'user_id' => $receiver->id, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $ids = [];
        $messageCount = $position === 0 ? 51 : 8;
        for ($i = 0; $i < $messageCount; $i++) {
            $message = DB::table('staff_messages')->insertGetId(['conversation_id' => $conversation, 'sender_id' => $sender,
                'client_id' => (string) Str::uuid(), 'body' => 'Synthetic private worker message', 'created_at' => now(), 'updated_at' => now()]);
            $ids[] = 'staff_message:'.$message;
        }
        for ($deviceIndex = 0; $deviceIndex < 2; $deviceIndex++) {
            // The stub below rejects every request outside these exact paths and topics.
            $path = "/$run/{$hotel->id}/$deviceIndex";
            $endpoint = 'https://push-qa.example.test'.$path;
            $hash = hash('sha256', $endpoint);
            $endpointHashes[] = $hash;
            DB::table('push_endpoint_owners')->insert([
                'endpoint_hash' => $hash, 'user_id' => $receiver->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $device = PushSubscription::create(['hotel_id' => $hotel->id, 'user_id' => $receiver->id, 'endpoint_hash' => $hash,
                'endpoint' => $endpoint, 'p256dh' => $publicKey, 'device_name' => 'Synthetic benchmark device',
                'auth' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=')]);
            $deviceIds[] = $device->id;
            foreach ($ids as $id) {
                $topic = substr(hash('sha256', $hotel->id.':'.$id), 0, 32);
                $planned[$path.':'.$topic] = 1;
            }
            if ($position === 0 && $deviceIndex === 0) {
                $retry = $path.':'.substr(hash('sha256', $hotel->id.':'.$ids[0]), 0, 32);
                $queue->enqueue($device->id, ['kind' => 'staff_message', 'id' => $ids[0]]);
                $initialLease = DB::table('push_deliveries')->where('push_subscription_id', $device->id)->sole();
                if (! $queue->claim($initialLease)) {
                    throw new RuntimeException('Could not claim the synthetic abandoned lease.');
                }
            }
        }
    }
    // Setup's foreign-key writes must release hotel locks before the timed worker runs.
    $db->commit();
    $foregroundLog = getenv('FOH_QA_PUSH_FOREGROUND_LOG');
    if ($foregroundLog !== false && $foregroundLog !== '') {
        echo json_encode(['run' => $run, 'phase' => 'fixtures_committed'], JSON_THROW_ON_ERROR).PHP_EOL;
        fflush(STDOUT);
        $deadline = hrtime(true) + 180_000_000_000;
        while (true) {
            clearstatcache(true, $foregroundLog);
            $status = is_file($foregroundLog) ? (string) file_get_contents($foregroundLog) : '';
            if (str_starts_with($status, "\xFF\xFE")) {
                $status = mb_convert_encoding($status, 'UTF-8', 'UTF-16LE');
            }
            if (str_contains($status, '"phase":"start","activeHotels":20')) {
                break;
            }
            if (hrtime(true) >= $deadline) {
                throw new RuntimeException('The local foreground workload did not start.');
            }
            usleep(100000);
        }
    }

    $client = new class($planned, $retry) implements ClientInterface
    {
        public array $sends = [];

        public array $unexpected = [];

        public function __construct(private readonly array $planned, private readonly string $retry) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $key = $request->getUri()->getPath().':'.$request->getHeaderLine('Topic');
            if ($request->getUri()->getHost() !== 'push-qa.example.test' || ! isset($this->planned[$key])
                || $request->getHeaderLine('Content-Encoding') !== 'aes128gcm'
                || str_contains((string) $request->getBody(), 'Synthetic private worker message')) {
                $this->unexpected[] = 'unexpected_envelope';
                return new Response(400);
            }
            $this->sends[$key] = ($this->sends[$key] ?? 0) + 1;
            if ($key === $this->retry && $this->sends[$key] === 1) {
                return new Response(429, ['Retry-After' => '300']);
            }

            return new Response(201);
        }
    };
    app()->instance(PushTransport::class, new PushTransport($client));
    config(['push.enabled' => true, 'push.scope' => 'all', 'push.staff_enabled' => false,
        'push.public_key' => $publicKey, 'push.private_key' => $privateKey, 'push.subject' => 'mailto:qa@example.test']);
    $kernel = app(Kernel::class);
    $delivery = DB::table('push_deliveries')->whereIn('push_subscription_id', $deviceIds);
    $expected = count($planned);
    $phases = [
        'recover_lease_and_claim_batch' => [360, $expected - 2, $expected - 3],
        'drain_batch_without_early_retry' => [659, $expected, $expected - 1],
        'retry_after_provider_delay' => [660, $expected + 1, $expected],
        'rediscover_without_duplicate' => [661, $expected + 1, $expected],
    ];
    foreach ($phases as $phase => [$offset, $attempts, $sent]) {
        Carbon::setTestNow($clock->addSeconds($offset));
        $startedAt = gmdate('c');
        $started = hrtime(true);
        $exit = $kernel->call('pms:push-deliver');
        $elapsedMs = (hrtime(true) - $started) / 1_000_000;
        if ($exit !== 0 || $client->unexpected !== [] || array_sum($client->sends) !== $attempts
            || (clone $delivery)->where('status', 'sent')->count() !== $sent) {
            throw new RuntimeException('Unexpected worker outcome in '.$phase.' (exit '.$exit.', sends '.array_sum($client->sends).').');
        }
        $lease = DB::table('push_deliveries')->where('id', $initialLease->id)->sole();
        if ($offset < 660 && ($lease->status !== 'pending' || (int) $lease->attempts !== 2
            || Carbon::parse($lease->available_at)->getTimestamp() !== $clock->addSeconds(660)->getTimestamp())) {
            throw new RuntimeException('The abandoned lease and provider retry deadline did not survive.');
        }
        echo json_encode(['run' => $run, 'phase' => $phase, 'hotels' => $hotels->count(), 'sendAttempts' => $attempts,
            'delivered' => $sent, 'elapsedMs' => round($elapsedMs, 2), 'startedAt' => $startedAt,
            'finishedAt' => gmdate('c')], JSON_THROW_ON_ERROR).PHP_EOL;
    }
    $planned[$retry] = 2;
    ksort($planned);
    ksort($client->sends);
    if ($client->sends !== $planned || $delivery->count() !== $expected || (int) $lease->attempts !== 3
        || DB::table('push_deliveries')->whereNotIn('push_subscription_id', $deviceIds)->exists()) {
        throw new RuntimeException('One or more persisted jobs did not match their intended unique device delivery.');
    }
} catch (QueryException $error) {
    throw new RuntimeException('Worker fixture database error, SQLSTATE '.$error->getCode().'.');
} finally {
    if ($db->transactionLevel() > 0) {
        $db->rollBack();
    }
    config(['push.enabled' => false]);
    $db->transaction(static function () use ($deviceIds, $endpointHashes, $conversationIds, $receiverIds): void {
        PushSubscription::query()->whereIn('id', $deviceIds)->delete();
        DB::table('push_endpoint_owners')->whereIn('endpoint_hash', $endpointHashes)->delete();
        DB::table('staff_conversations')->whereIn('id', $conversationIds)->where('title', 'Synthetic worker benchmark')->delete();
        User::query()->whereIn('id', $receiverIds)->where('name', 'QA isolated push recipient')->delete();
    });
    Carbon::setTestNow();
}
