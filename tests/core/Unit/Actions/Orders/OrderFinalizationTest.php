<?php

use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Lunar\Core\Actions\Orders\FinalizeOrderCapture;
use Lunar\Core\Actions\Orders\FinalizeOrderPlacement;
use Lunar\Core\Actions\Orders\FinalizeOrderRefund;
use Lunar\Core\Actions\Orders\RefundOrder;
use Lunar\Core\Contracts\Actions\Orders\FinalizesOrderCapture;
use Lunar\Core\Contracts\Actions\Orders\FinalizesOrderPlacement;
use Lunar\Core\Contracts\Actions\Orders\FinalizesOrderRefund;
use Lunar\Core\Contracts\Actions\Orders\ResolvesPaymentStatus;
use Lunar\Core\Contracts\OrderPlacedEventDispatcher;
use Lunar\Core\DataObjects\FinalizeOrderCaptureRequest;
use Lunar\Core\DataObjects\FinalizeOrderCaptureResult;
use Lunar\Core\DataObjects\FinalizeOrderPlacementRequest;
use Lunar\Core\Events\Orders\OrderPlaced;
use Lunar\Core\Exceptions\OrderActionException;
use Lunar\Core\Models\Currency;
use Lunar\Core\Models\Language;
use Lunar\Core\Models\Order;
use Lunar\Core\Models\Transaction;
use Lunar\Core\States\Order\Payment\Refunded;
use Lunar\Core\Support\OrderFinalizationFingerprint;
use Lunar\Tests\Core\TestCase;

uses(TestCase::class);
uses(DatabaseTruncation::class);

it('keeps original capture placement and claim fingerprint bytes with the refund binding', function () {
    $sid = '01J00000000000000000000000';
    $capture = new FinalizeOrderCaptureRequest(
        OrderFinalizationFingerprint::CONTRACT_VERSION, $sid, 'order_capture',
        'payment:original', 'truelost_commerce', '01J00000000000000000000001',
        1000, 'USD', str_repeat('a', 64),
    );
    $placement = new FinalizeOrderPlacementRequest(
        OrderFinalizationFingerprint::CONTRACT_VERSION, $sid, 'order_placement',
        'checkout:original', str_repeat('b', 64), 1000, 'USD', $capture, null,
    );
    $zero = new FinalizeOrderPlacementRequest(
        OrderFinalizationFingerprint::CONTRACT_VERSION, $sid, 'order_placement',
        'checkout:original', str_repeat('b', 64), 0, 'USD', null, str_repeat('c', 64),
    );
    // Frozen independent SHA-256 vectors for the original big-endian length frames.
    expect(OrderFinalizationFingerprint::placement($zero))->toBe('c0604541580c4fbaa4c693c30d253686c28da378bdc1152bb6d26ef28cdd88d1')
        ->and(OrderFinalizationFingerprint::capture($capture))->toBe('0c5f17057227ae4865314be4aa139be3be01cd53aa859c66937997e5553f7767')
        ->and(OrderFinalizationFingerprint::placement($placement))->toBe('660c6af0b1d25737473308fa6e315d7631e93506034baf0a9760315e6677676c')
        ->and(OrderFinalizationFingerprint::orderPlacedClaim($sid, 'order_placement', 'checkout:original'))->toBe('0410ff375a3bc4c85bbc353b5c3153dccaf80ca3aefad7f1670cb78260e17360')
        ->and(app(FinalizesOrderCapture::class))->toBeInstanceOf(FinalizeOrderCapture::class)
        ->and(app(FinalizesOrderPlacement::class))->toBeInstanceOf(FinalizeOrderPlacement::class)
        ->and(app(FinalizesOrderRefund::class))->toBeInstanceOf(FinalizeOrderRefund::class);
});

beforeEach(function () {
    Language::factory()->create(['default' => true, 'code' => 'en']);
    Currency::factory()->create(['default' => true, 'code' => 'USD', 'decimal_places' => 2]);
});

function finalizationCaptureRequest(Order $order, array $overrides = []): FinalizeOrderCaptureRequest
{
    return new FinalizeOrderCaptureRequest(...array_values(array_merge([
        'contract_version' => OrderFinalizationFingerprint::CONTRACT_VERSION,
        'lunar_order_sid' => $order->public_id,
        'transition_kind' => OrderFinalizationFingerprint::CAPTURE_TRANSITION,
        'caller_finalization_identity' => 'payment:01HZZZZZZZZZZZZZZZZZZZZZZZ',
        'compatibility_driver' => 'truelost_commerce',
        'compatibility_reference' => '01J00000000000000000000000',
        'amount_minor' => (int) $order->total,
        'currency' => $order->currency_code,
        'source_state_digest_sha256' => str_repeat('a', 64),
    ], $overrides)));
}

function finalizationPlacementRequest(Order $order, ?FinalizeOrderCaptureRequest $capture, array $overrides = []): FinalizeOrderPlacementRequest
{
    return new FinalizeOrderPlacementRequest(...array_values(array_merge([
        'contract_version' => OrderFinalizationFingerprint::CONTRACT_VERSION,
        'lunar_order_sid' => $order->public_id,
        'transition_kind' => OrderFinalizationFingerprint::PLACEMENT_TRANSITION,
        'caller_finalization_identity' => 'checkout:01HYYYYYYYYYYYYYYYYYYYYYYY',
        'source_state_digest_sha256' => str_repeat('b', 64),
        'order_total_minor' => (int) $order->total,
        'currency' => $order->currency_code,
        'capture' => $capture,
        'zero_total_proof_sha256' => $capture === null ? str_repeat('c', 64) : null,
    ], $overrides)));
}

it('records and exactly replays an authoritative capture without provider dispatch', function () {
    $order = Order::factory()->create(['total' => 1200, 'currency_code' => 'USD']);
    $request = finalizationCaptureRequest($order);

    $first = app(FinalizesOrderCapture::class)->execute($request);
    $replay = app(FinalizesOrderCapture::class)->execute($request);

    expect($first->transaction_created)->toBeTrue()
        ->and($first->transaction_replayed)->toBeFalse()
        ->and($first->payment_status)->toBe('paid')
        ->and($replay->transaction_identity)->toBe($first->transaction_identity)
        ->and($replay->transaction_created)->toBeFalse()
        ->and($replay->transaction_replayed)->toBeTrue()
        ->and($order->transactions()->count())->toBe(1);

    $order->forceFill(['payment_status' => Refunded::class])->saveQuietly();

    expect(app(FinalizesOrderCapture::class)->execute($request)->payment_status)->toBe('refunded');
});

it('rejects conflicting capture replay and invalid caller identities without another write', function () {
    $order = Order::factory()->create(['total' => 1200, 'currency_code' => 'USD']);
    $request = finalizationCaptureRequest($order);
    app(FinalizesOrderCapture::class)->execute($request);

    expect(fn () => app(FinalizesOrderCapture::class)->execute(finalizationCaptureRequest($order, [
        'compatibility_reference' => 'different-payment',
    ])))->toThrow(OrderActionException::class)
        ->and(fn () => app(FinalizesOrderCapture::class)->execute(finalizationCaptureRequest($order, [
            'caller_finalization_identity' => "line\nbreak",
        ])))->toThrow(OrderActionException::class)
        ->and($order->transactions()->count())->toBe(1);
});

it('rejects invalid capture scalars, capacity, and persisted values before mutation', function () {
    $invalidRequests = [
        ['caller_finalization_identity' => ''],
        ['caller_finalization_identity' => str_repeat('x', 129)],
        ['amount_minor' => 0],
        ['amount_minor' => -1],
        ['amount_minor' => 1201],
        ['currency' => 'EUR'],
        ['source_state_digest_sha256' => str_repeat('A', 64)],
    ];

    foreach ($invalidRequests as $overrides) {
        $order = Order::factory()->create(['total' => 1200, 'currency_code' => 'USD']);

        expect(fn () => app(FinalizesOrderCapture::class)->execute(
            finalizationCaptureRequest($order, $overrides),
        ))->toThrow(OrderActionException::class)
            ->and($order->transactions()->count())->toBe(0);
    }

    $capacityOrder = Order::factory()->create(['total' => 1200, 'currency_code' => 'USD']);
    Transaction::factory()->for($capacityOrder)->create([
        'success' => true,
        'type' => 'capture',
        'amount' => 700,
    ]);

    expect(fn () => app(FinalizesOrderCapture::class)->execute(
        finalizationCaptureRequest($capacityOrder, ['amount_minor' => 501]),
    ))->toThrow(OrderActionException::class, 'remaining successful-capture capacity')
        ->and($capacityOrder->transactions()->count())->toBe(1);

    $overflowOrder = Order::factory()->create(['total' => 1200, 'currency_code' => 'USD']);
    DB::table(config('lunar.database.table_prefix').'transactions')->insert([
        'public_id' => (string) Str::ulid(),
        'order_id' => $overflowOrder->id,
        'success' => true,
        'type' => 'capture',
        'driver' => 'test',
        'amount' => '9223372036854775808',
        'reference' => 'overflow',
        'status' => 'succeeded',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(fn () => app(FinalizesOrderCapture::class)->execute(
        finalizationCaptureRequest($overflowOrder, ['amount_minor' => 1]),
    ))->toThrow(OrderActionException::class, 'exceeds the PHP integer range')
        ->and($overflowOrder->transactions()->count())->toBe(1);

    $overflowTotalOrder = Order::factory()->create(['total' => 1200, 'currency_code' => 'USD']);
    DB::table(config('lunar.database.table_prefix').'orders')
        ->where('id', $overflowTotalOrder->id)
        ->update(['total' => '9223372036854775808']);

    expect(fn () => app(FinalizesOrderCapture::class)->execute(
        finalizationCaptureRequest($overflowTotalOrder, ['amount_minor' => 1]),
    ))->toThrow(OrderActionException::class, 'exceeds the PHP integer range')
        ->and($overflowTotalOrder->transactions()->count())->toBe(0);
});

it('serializes independently resolved capture writers into one create and one replay', function () {
    if (DB::connection()->getDriverName() !== 'mysql') {
        $this->markTestSkipped('The capture race proof requires MySQL/MariaDB locks and triggers.');
    }

    foreach (['stream_socket_pair', 'pcntl_fork', 'pcntl_waitpid', 'pcntl_wexitstatus', 'posix_kill'] as $function) {
        if (! function_exists($function)) {
            $this->markTestSkipped("The capture race proof requires {$function}().");
        }
    }

    $readSocketLine = static function ($socket, string $context): string {
        stream_set_timeout($socket, 5);
        $line = fgets($socket);
        $metadata = stream_get_meta_data($socket);

        if ($line === false) {
            $reason = ($metadata['timed_out'] ?? false) ? 'timed out' : 'reached EOF';

            throw new RuntimeException("{$context} {$reason}.");
        }

        return rtrim($line, "\r\n");
    };

    $order = Order::factory()->create(['total' => 1200, 'currency_code' => 'USD']);
    $request = finalizationCaptureRequest($order);
    $token = strtolower((string) Str::ulid());
    $triggerName = 'capture_race_'.$token;
    $enteredLock = 'capture_race_entered_'.$token;
    $gateLock = 'capture_race_gate_'.$token;
    $transactionsTable = (new Transaction)->getTable();
    $ordersTable = (new Order)->getTable();
    $connectionConfig = DB::connection()->getConfig();
    $triggerCreated = false;
    $gateHeld = false;
    $controlPdo = null;
    $firstParentSocket = null;
    $firstChildSocket = null;
    $secondParentSocket = null;
    $secondChildSocket = null;
    $firstPid = null;
    $secondPid = null;
    $firstStatus = null;
    $secondStatus = null;
    $firstReaped = false;
    $secondReaped = false;
    $first = null;
    $second = null;
    $cleanupErrors = [];

    $waitForWorker = static function (int $pid, ?int &$status, float $timeoutSeconds): int {
        $deadline = microtime(true) + $timeoutSeconds;

        do {
            $waitResult = pcntl_waitpid($pid, $status, WNOHANG);

            if ($waitResult !== 0) {
                return $waitResult;
            }

            usleep(10_000);
        } while (microtime(true) < $deadline);

        return 0;
    };

    $runWriter = static function (
        $socket,
        FinalizeOrderCaptureRequest $captureRequest,
        string $orderTable,
        Closure $readLine,
    ): never {
        try {
            $readLine($socket, 'Writer start signal');
            DB::purge();
            $connection = DB::connection();
            $connectionId = (int) $connection->selectOne('SELECT CONNECTION_ID() AS connection_id')->connection_id;
            $reportedLockQuery = false;
            $connection->beforeExecuting(static function (string $query, array $bindings, $executingConnection) use (
                $socket,
                $connectionId,
                $orderTable,
                &$reportedLockQuery,
            ): void {
                $normalizedQuery = strtolower($query);

                if ($reportedLockQuery
                    || ! str_contains($normalizedQuery, 'from `'.$orderTable.'`')
                    || ! str_contains($normalizedQuery, 'for update')) {
                    return;
                }

                $reportedLockQuery = true;
                fwrite($socket, json_encode([
                    'connection_id' => $connectionId,
                    'transaction_level' => $executingConnection->transactionLevel(),
                ], JSON_THROW_ON_ERROR)."\n");
                fflush($socket);
            });

            $result = app(FinalizesOrderCapture::class)->execute($captureRequest);
            $payload = [
                'transaction_identity' => $result->transaction_identity,
                'transaction_created' => $result->transaction_created,
                'transaction_replayed' => $result->transaction_replayed,
            ];
        } catch (Throwable $exception) {
            $payload = [
                'error' => $exception::class,
                'message' => $exception->getMessage(),
            ];
        }

        fwrite($socket, json_encode($payload, JSON_THROW_ON_ERROR)."\n");
        fflush($socket);
        fclose($socket);

        exit(isset($payload['error']) ? 1 : 0);
    };

    try {
        $connection = DB::connection();
        $pdo = $connection->getPdo();
        $connection->unprepared(sprintf(
            'CREATE TRIGGER `%s` BEFORE INSERT ON `%s` FOR EACH ROW BEGIN '
            .'IF NEW.finalization_transition_kind = %s AND NEW.caller_finalization_identity = %s THEN '
            .'SET @capture_race_entered = GET_LOCK(%s, 10); '
            .'SET @capture_race_gate = GET_LOCK(%s, 30); '
            .'IF @capture_race_gate IS NULL OR @capture_race_gate <> 1 THEN '
            ."SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Capture race gate lock timed out'; "
            .'END IF; '
            .'SET @capture_race_gate_released = RELEASE_LOCK(%s); '
            .'SET @capture_race_entered_released = RELEASE_LOCK(%s); '
            .'END IF; END',
            $triggerName,
            $transactionsTable,
            $pdo->quote($request->transition_kind),
            $pdo->quote($request->caller_finalization_identity),
            $pdo->quote($enteredLock),
            $pdo->quote($gateLock),
            $pdo->quote($gateLock),
            $pdo->quote($enteredLock),
        ));
        $triggerCreated = true;

        $firstSockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($firstSockets === false) {
            throw new RuntimeException('Unable to create the first capture-race worker socket pair.');
        }
        [$firstParentSocket, $firstChildSocket] = $firstSockets;

        $secondSockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($secondSockets === false) {
            throw new RuntimeException('Unable to create the second capture-race worker socket pair.');
        }
        [$secondParentSocket, $secondChildSocket] = $secondSockets;
        DB::disconnect();

        $firstPid = pcntl_fork();
        if ($firstPid === 0) {
            fclose($firstParentSocket);
            fclose($secondParentSocket);
            fclose($secondChildSocket);
            $runWriter($firstChildSocket, $request, $ordersTable, $readSocketLine);
        }
        if ($firstPid === -1) {
            throw new RuntimeException('Unable to fork the first capture writer.');
        }
        fclose($firstChildSocket);
        $firstChildSocket = null;

        $secondPid = pcntl_fork();
        if ($secondPid === 0) {
            fclose($firstParentSocket);
            fclose($secondParentSocket);
            $runWriter($secondChildSocket, $request, $ordersTable, $readSocketLine);
        }
        if ($secondPid === -1) {
            throw new RuntimeException('Unable to fork the second capture writer.');
        }
        fclose($secondChildSocket);
        $secondChildSocket = null;

        $dsn = filled($connectionConfig['unix_socket'] ?? null)
            ? sprintf(
                'mysql:unix_socket=%s;dbname=%s;charset=%s',
                $connectionConfig['unix_socket'],
                $connectionConfig['database'],
                $connectionConfig['charset'] ?? 'utf8mb4',
            )
            : sprintf(
                'mysql:host=%s;port=%s;dbname=%s;charset=%s',
                $connectionConfig['host'],
                $connectionConfig['port'],
                $connectionConfig['database'],
                $connectionConfig['charset'] ?? 'utf8mb4',
            );
        $controlPdo = new PDO(
            $dsn,
            $connectionConfig['username'],
            $connectionConfig['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );

        expect((int) $controlPdo
            ->query('SELECT GET_LOCK('.$controlPdo->quote($gateLock).', 10)')
            ->fetchColumn())->toBe(1);
        $gateHeld = true;

        fwrite($firstParentSocket, "go\n");
        fflush($firstParentSocket);
        $firstLock = json_decode(
            $readSocketLine($firstParentSocket, 'First writer lock report'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        $enteredDeadline = microtime(true) + 5;
        $enteredOwner = null;
        do {
            $enteredOwner = $controlPdo
                ->query('SELECT IS_USED_LOCK('.$controlPdo->quote($enteredLock).')')
                ->fetchColumn();

            if ($enteredOwner !== false && $enteredOwner !== null) {
                break;
            }

            usleep(10_000);
        } while (microtime(true) < $enteredDeadline);

        expect($firstLock['transaction_level'])->toBe(1)
            ->and($firstLock['connection_id'])->toBeInt()
            ->and((int) $enteredOwner)->toBe($firstLock['connection_id']);

        fwrite($secondParentSocket, "go\n");
        fflush($secondParentSocket);
        $secondLock = json_decode(
            $readSocketLine($secondParentSocket, 'Second writer lock report'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        expect($secondLock['transaction_level'])->toBe(1)
            ->and($secondLock['connection_id'])->toBeInt();

        $secondQueryDeadline = microtime(true) + 5;
        $secondQueryObserved = false;
        do {
            $processes = $controlPdo->query('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC);

            foreach ($processes as $process) {
                $info = $process['Info'] ?? null;

                if ((int) ($process['Id'] ?? 0) === $secondLock['connection_id']
                    && is_string($info)
                    && str_contains(strtolower($info), 'from `'.$ordersTable.'`')
                    && str_contains(strtolower($info), 'for update')) {
                    $secondQueryObserved = true;
                    break 2;
                }
            }

            usleep(10_000);
        } while (microtime(true) < $secondQueryDeadline);

        $probeStatus = null;
        $enteredOwnerDuringSecond = $controlPdo
            ->query('SELECT IS_USED_LOCK('.$controlPdo->quote($enteredLock).')')
            ->fetchColumn();
        expect($secondQueryObserved)->toBeTrue()
            ->and((int) $enteredOwnerDuringSecond)->toBe($firstLock['connection_id'])
            ->and(pcntl_waitpid($secondPid, $probeStatus, WNOHANG))->toBe(0);

        expect((int) $controlPdo
            ->query('SELECT RELEASE_LOCK('.$controlPdo->quote($gateLock).')')
            ->fetchColumn())->toBe(1);
        $gateHeld = false;

        $first = json_decode(
            $readSocketLine($firstParentSocket, 'First writer result'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $second = json_decode(
            $readSocketLine($secondParentSocket, 'Second writer result'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        $firstWaitResult = $waitForWorker($firstPid, $firstStatus, 1.0);
        if ($firstWaitResult !== $firstPid) {
            throw new RuntimeException("First capture writer reap returned {$firstWaitResult}.");
        }
        $firstReaped = true;

        $secondWaitResult = $waitForWorker($secondPid, $secondStatus, 1.0);
        if ($secondWaitResult !== $secondPid) {
            throw new RuntimeException("Second capture writer reap returned {$secondWaitResult}.");
        }
        $secondReaped = true;
    } finally {
        if ($controlPdo instanceof PDO && $gateHeld) {
            try {
                $controlPdo->query('SELECT RELEASE_LOCK('.$controlPdo->quote($gateLock).')');
            } catch (Throwable $exception) {
                $cleanupErrors[] = 'gate release: '.$exception->getMessage();
            }
        }

        foreach (
            [
                [$firstPid, &$firstStatus, &$firstReaped],
                [$secondPid, &$secondStatus, &$secondReaped],
            ] as [$pid, &$status, &$reaped]
        ) {
            if (! is_int($pid) || $pid <= 0 || $reaped) {
                continue;
            }

            try {
                $waitResult = pcntl_waitpid($pid, $status, WNOHANG);
                if ($waitResult === -1) {
                    $cleanupErrors[] = "worker {$pid}: initial wait failed";

                    continue;
                }
                if ($waitResult === $pid) {
                    $reaped = true;

                    continue;
                }
                if ($waitResult === 0) {
                    posix_kill($pid, SIGTERM);
                    $waitResult = $waitForWorker($pid, $status, 0.5);
                    if ($waitResult === -1) {
                        $cleanupErrors[] = "worker {$pid}: wait after SIGTERM failed";

                        continue;
                    }
                    if ($waitResult === 0) {
                        posix_kill($pid, SIGKILL);
                        $waitResult = $waitForWorker($pid, $status, 0.5);
                        if ($waitResult === -1) {
                            $cleanupErrors[] = "worker {$pid}: wait after SIGKILL failed";

                            continue;
                        }
                        if ($waitResult === 0) {
                            $cleanupErrors[] = "worker {$pid}: did not exit after SIGKILL";

                            continue;
                        }
                    }

                    $reaped = true;
                }
            } catch (Throwable $exception) {
                $cleanupErrors[] = "worker {$pid}: ".$exception->getMessage();
            }
        }

        foreach ([$firstParentSocket, $firstChildSocket, $secondParentSocket, $secondChildSocket] as $socket) {
            if (! is_resource($socket)) {
                continue;
            }

            try {
                fclose($socket);
            } catch (Throwable $exception) {
                $cleanupErrors[] = 'socket close: '.$exception->getMessage();
            }
        }

        try {
            DB::purge();
        } catch (Throwable $exception) {
            $cleanupErrors[] = 'database purge: '.$exception->getMessage();
        }

        if ($triggerCreated) {
            try {
                DB::unprepared(sprintf('DROP TRIGGER IF EXISTS `%s`', $triggerName));
            } catch (Throwable $exception) {
                $cleanupErrors[] = 'trigger removal: '.$exception->getMessage();
            }
        }
    }

    expect($cleanupErrors)->toBe([])
        ->and($first)->toBeArray()
        ->and($second)->toBeArray()
        ->and($first)->not->toHaveKey('error')
        ->and($second)->not->toHaveKey('error')
        ->and($firstReaped)->toBeTrue()
        ->and($secondReaped)->toBeTrue()
        ->and($firstStatus)->toBeInt()
        ->and($secondStatus)->toBeInt()
        ->and(pcntl_wexitstatus($firstStatus))->toBe(0)
        ->and(pcntl_wexitstatus($secondStatus))->toBe(0)
        ->and($first['transaction_created'])->toBeTrue()
        ->and($first['transaction_replayed'])->toBeFalse()
        ->and($second['transaction_created'])->toBeFalse()
        ->and($second['transaction_replayed'])->toBeTrue()
        ->and($second['transaction_identity'])->toBe($first['transaction_identity'])
        ->and($order->transactions()->count())->toBe(1);
})->group('cross-db');

it('atomically places a paid order and replays the stored scalar result', function () {
    Event::fake([OrderPlaced::class]);
    $order = Order::factory()->create(['total' => 2400, 'currency_code' => 'USD']);
    $request = finalizationPlacementRequest($order, finalizationCaptureRequest($order));

    $first = app(FinalizesOrderPlacement::class)->execute($request);
    $replay = app(FinalizesOrderPlacement::class)->execute($request);

    expect($first->transaction_identity)->not->toBeNull()
        ->and($first->transaction_created)->toBeTrue()
        ->and($first->transaction_replayed)->toBeFalse()
        ->and($first->zero_total_proof_sha256)->toBeNull()
        ->and($first->placement_replayed)->toBeFalse()
        ->and($replay->placed_at_utc)->toBe($first->placed_at_utc)
        ->and($replay->transaction_identity)->toBe($first->transaction_identity)
        ->and($replay->transaction_created)->toBeFalse()
        ->and($replay->transaction_replayed)->toBeTrue()
        ->and($replay->order_placed_claim_identity)->toBe($first->order_placed_claim_identity)
        ->and($replay->placement_replayed)->toBeTrue()
        ->and($order->refresh()->isPlaced())->toBeTrue()
        ->and((string) $order->payment_status)->toBe('paid')
        ->and($order->transactions()->count())->toBe(1);
});

it('places and replays a zero-total order without a transaction', function () {
    Event::fake([OrderPlaced::class]);
    $order = Order::factory()->create([
        'sub_total' => 0,
        'tax_total' => 0,
        'total' => 0,
        'currency_code' => 'USD',
    ]);
    $request = finalizationPlacementRequest($order, null);

    $first = app(FinalizesOrderPlacement::class)->execute($request);
    $replay = app(FinalizesOrderPlacement::class)->execute($request);

    expect($first->transaction_identity)->toBeNull()
        ->and($first->transaction_created)->toBeFalse()
        ->and($first->transaction_replayed)->toBeFalse()
        ->and($first->zero_total_proof_sha256)->toBe(str_repeat('c', 64))
        ->and($replay->placed_at_utc)->toBe($first->placed_at_utc)
        ->and($replay->transaction_identity)->toBeNull()
        ->and($replay->transaction_created)->toBeFalse()
        ->and($replay->transaction_replayed)->toBeFalse()
        ->and($replay->placement_replayed)->toBeTrue()
        ->and($order->transactions()->count())->toBe(0);
});

it('rejects nested order mismatch before database access', function () {
    $order = Order::factory()->create(['total' => 2400, 'currency_code' => 'USD']);
    $other = Order::factory()->create(['total' => 2400, 'currency_code' => 'USD']);
    $capture = finalizationCaptureRequest($other);
    $request = finalizationPlacementRequest($order, $capture);

    expect(fn () => app(FinalizesOrderPlacement::class)->execute($request))
        ->toThrow(OrderActionException::class, 'The nested capture Lunar order SID must match');

    expect($order->transactions()->count())->toBe(0)
        ->and($order->refresh()->isDraft())->toBeTrue();
});

it('rejects paid and zero-total placement conflicts without another effect', function () {
    $paidOrder = Order::factory()->create(['total' => 2400, 'currency_code' => 'USD']);

    foreach ([
        finalizationPlacementRequest($paidOrder, finalizationCaptureRequest($paidOrder, ['amount_minor' => 2399])),
        finalizationPlacementRequest($paidOrder, finalizationCaptureRequest($paidOrder, ['currency' => 'EUR'])),
    ] as $request) {
        expect(fn () => app(FinalizesOrderPlacement::class)->execute($request))
            ->toThrow(OrderActionException::class)
            ->and($paidOrder->transactions()->count())->toBe(0)
            ->and($paidOrder->refresh()->isDraft())->toBeTrue();
    }

    Transaction::factory()->for($paidOrder)->create([
        'success' => true,
        'type' => 'capture',
        'amount' => 1,
    ]);

    expect(fn () => app(FinalizesOrderPlacement::class)->execute(
        finalizationPlacementRequest($paidOrder, finalizationCaptureRequest($paidOrder)),
    ))->toThrow(OrderActionException::class, 'no prior successful capture')
        ->and($paidOrder->transactions()->count())->toBe(1)
        ->and($paidOrder->refresh()->isDraft())->toBeTrue();

    $zeroOrder = Order::factory()->create([
        'sub_total' => 0,
        'tax_total' => 0,
        'total' => 0,
        'currency_code' => 'USD',
    ]);
    $request = finalizationPlacementRequest($zeroOrder, null);
    app(FinalizesOrderPlacement::class)->execute($request);

    expect(fn () => app(FinalizesOrderPlacement::class)->execute(
        finalizationPlacementRequest($zeroOrder, null, [
            'zero_total_proof_sha256' => str_repeat('d', 64),
        ]),
    ))->toThrow(OrderActionException::class, 'conflicting finalization identity')
        ->and(fn () => app(FinalizesOrderPlacement::class)->execute(
            finalizationPlacementRequest($zeroOrder, null, [
                'caller_finalization_identity' => 'checkout:different',
            ]),
        ))->toThrow(OrderActionException::class, 'conflicting finalization identity')
        ->and($zeroOrder->transactions()->count())->toBe(0);
});

it('rolls back capture and status when placement fails before its final write', function () {
    Event::fake([OrderPlaced::class]);
    $order = Order::factory()->create(['total' => 2400, 'currency_code' => 'USD']);
    $request = finalizationPlacementRequest($order, finalizationCaptureRequest($order));
    $delegate = app(FinalizesOrderCapture::class);

    app()->instance(FinalizesOrderCapture::class, new class($delegate) implements FinalizesOrderCapture
    {
        public function __construct(private readonly FinalizesOrderCapture $delegate) {}

        public function execute(FinalizeOrderCaptureRequest $request): FinalizeOrderCaptureResult
        {
            $this->delegate->execute($request);

            throw new RuntimeException('injected after capture');
        }
    });

    expect(fn () => app(FinalizesOrderPlacement::class)->execute($request))
        ->toThrow(RuntimeException::class, 'injected after capture')
        ->and($order->transactions()->count())->toBe(0)
        ->and($order->refresh()->isDraft())->toBeTrue()
        ->and((string) $order->payment_status)->not->toBe('paid');

    Event::assertNotDispatched(OrderPlaced::class);
});

it('keeps every placement write inside the callers transaction boundary', function () {
    Event::fake([OrderPlaced::class]);
    $order = Order::factory()->create(['total' => 2400, 'currency_code' => 'USD']);
    $request = finalizationPlacementRequest($order, finalizationCaptureRequest($order));

    expect(fn () => DB::transaction(function () use ($request): never {
        app(FinalizesOrderPlacement::class)->execute($request);

        throw new RuntimeException('rollback outer transaction');
    }))->toThrow(RuntimeException::class, 'rollback outer transaction')
        ->and($order->transactions()->count())->toBe(0)
        ->and($order->refresh()->isDraft())->toBeTrue()
        ->and($order->placement_finalization_identity)->toBeNull()
        ->and($order->order_placed_claim_identity)->toBeNull();

    Event::assertNotDispatched(OrderPlaced::class);
});

it('registers a scalar-only dispatcher callback for the owning commit', function () {
    $order = Order::factory()->create(['total' => 2400, 'currency_code' => 'USD']);
    $request = finalizationPlacementRequest($order, finalizationCaptureRequest($order));
    $dispatcher = new class implements OrderPlacedEventDispatcher
    {
        /** @var list<array{string, string}> */
        public array $calls = [];

        /** @var list<bool> */
        public array $observedCommittedPlacement = [];

        /** @var list<int> */
        public array $transactionLevels = [];

        public function dispatch(string $lunarOrderSid, string $orderPlacedClaimIdentity): void
        {
            $this->calls[] = [$lunarOrderSid, $orderPlacedClaimIdentity];
            $this->transactionLevels[] = DB::connection()->transactionLevel();
            $this->observedCommittedPlacement[] = Order::query()
                ->where('public_id', $lunarOrderSid)
                ->firstOrFail()
                ->isPlaced();
        }
    };
    app()->instance(OrderPlacedEventDispatcher::class, $dispatcher);

    $result = app(FinalizesOrderPlacement::class)->execute($request);

    expect($dispatcher->calls)->toBe([
        [$order->public_id, $result->order_placed_claim_identity],
    ])->and($dispatcher->transactionLevels)->toBe([0])
        ->and($dispatcher->observedCommittedPlacement)->toBe([true]);
});

function finalizationWriteoffRequest(Order $order, array $overrides = []): FinalizeOrderPlacementRequest
{
    return finalizationPlacementRequest($order, null, array_merge([
        'zero_total_proof_sha256' => null,
        'approved_writeoff_amount_minor' => (int) $order->total,
        'approved_writeoff_proof_sha256' => str_repeat('d', 64),
    ], $overrides));
}

it('places and replays exact positive writeoff provenance with no captured or refundable money', function () {
    $order = Order::factory()->create(['sub_total' => 90, 'tax_total' => 4, 'total' => 94, 'currency_code' => 'USD']);
    Event::fake([OrderPlaced::class]);
    $request = finalizationWriteoffRequest($order);
    $first = app(FinalizesOrderPlacement::class)->execute($request);
    $replay = app(FinalizesOrderPlacement::class)->execute($request);

    expect($order->refresh()->total)->toBe(94)
        ->and($order->sub_total)->toBe(90)
        ->and($order->tax_total)->toBe(4)
        ->and($order->placement_writeoff_amount_minor)->toBe(94)
        ->and($order->placement_writeoff_proof_sha256)->toBe(str_repeat('d', 64))
        ->and($order->placement_transaction_id)->toBeNull()
        ->and($order->placement_zero_total_proof_sha256)->toBeNull()
        ->and((string) $order->payment_status)->toBe('paid')
        ->and($order->transactions()->count())->toBe(0)
        ->and(RefundOrder::availableToRefund($order))->toBe(0)
        ->and($first->transaction_created)->toBeFalse()
        ->and($first->transaction_replayed)->toBeFalse()
        ->and($first->transaction_identity)->toBeNull()
        ->and($first->approved_writeoff_amount_minor)->toBe(94)
        ->and($first->approved_writeoff_proof_sha256)->toBe(str_repeat('d', 64))
        ->and($replay->approved_writeoff_amount_minor)->toBe(94)
        ->and($replay->approved_writeoff_proof_sha256)->toBe($first->approved_writeoff_proof_sha256)
        ->and($replay->placed_at_utc)->toBe($first->placed_at_utc)
        ->and($replay->placement_replayed)->toBeTrue()
        ->and($replay->order_placed_claim_identity)->toBe($first->order_placed_claim_identity);
    Event::assertDispatchedTimes(OrderPlaced::class, 1);

    foreach ([
        ['approved_writeoff_proof_sha256' => str_repeat('e', 64)],
        ['approved_writeoff_amount_minor' => 93],
        ['currency' => 'EUR'],
        ['caller_finalization_identity' => 'different-caller'],
        ['source_state_digest_sha256' => str_repeat('f', 64)],
    ] as $change) {
        expect(fn () => app(FinalizesOrderPlacement::class)->execute(finalizationWriteoffRequest($order, $change)))
            ->toThrow(OrderActionException::class);
    }
    expect($order->transactions()->count())->toBe(0);
});

it('rejects incomplete or conflicting writeoff authority before placement', function () {
    $order = Order::factory()->create(['total' => 94, 'currency_code' => 'USD']);
    Event::fake([OrderPlaced::class]);
    foreach ([
        ['approved_writeoff_amount_minor' => null],
        ['approved_writeoff_amount_minor' => 0],
        ['approved_writeoff_amount_minor' => 93],
        ['approved_writeoff_proof_sha256' => null],
        ['approved_writeoff_proof_sha256' => str_repeat('D', 64)],
        ['capture' => finalizationCaptureRequest($order)],
        ['zero_total_proof_sha256' => str_repeat('c', 64)],
        ['order_total_minor' => 0],
        ['currency' => 'EUR'],
    ] as $change) {
        expect(fn () => app(FinalizesOrderPlacement::class)->execute(finalizationWriteoffRequest($order, $change)))
            ->toThrow(OrderActionException::class)
            ->and($order->refresh()->isDraft())->toBeTrue()
            ->and($order->placement_writeoff_amount_minor)->toBeNull()
            ->and($order->order_placed_claim_identity)->toBeNull();
    }
    foreach (['intent', 'capture', 'refund'] as $type) {
        $funded = Order::factory()->create(['total' => 94, 'currency_code' => 'USD']);
        Transaction::factory()->for($funded)->create(['type' => $type, 'success' => true, 'amount' => 94]);
        expect(fn () => app(FinalizesOrderPlacement::class)->execute(finalizationWriteoffRequest($funded)))
            ->toThrow(OrderActionException::class)
            ->and($funded->refresh()->isDraft())->toBeTrue();
    }
    Event::assertNotDispatched(OrderPlaced::class);
});

it('rolls writeoff proof placement and claim back with an outer transaction', function () {
    $order = Order::factory()->create(['total' => 94, 'currency_code' => 'USD']);
    Event::fake([OrderPlaced::class]);
    expect(fn () => DB::transaction(function () use ($order): never {
        app(FinalizesOrderPlacement::class)->execute(finalizationWriteoffRequest($order));
        throw new RuntimeException('writeoff outer rollback');
    }))->toThrow(RuntimeException::class, 'writeoff outer rollback');

    expect($order->refresh()->isDraft())->toBeTrue()
        ->and($order->placement_writeoff_amount_minor)->toBeNull()
        ->and($order->placement_writeoff_proof_sha256)->toBeNull()
        ->and($order->placement_finalization_identity)->toBeNull()
        ->and($order->order_placed_claim_identity)->toBeNull()
        ->and($order->transactions()->count())->toBe(0);
    Event::assertNotDispatched(OrderPlaced::class);
});

it('rolls persisted writeoff proof back when payment status fails before commit', function () {
    $order = Order::factory()->create(['total' => 94, 'currency_code' => 'USD']);
    Event::fake([OrderPlaced::class]);
    app()->instance(ResolvesPaymentStatus::class,
        new class implements ResolvesPaymentStatus
        {
            public function execute(Order $order): string
            {
                expect($order->placement_writeoff_amount_minor)->toBe(94)
                    ->and($order->isPlaced())->toBeTrue();
                throw new RuntimeException('writeoff precommit fault');
            }
        });
    expect(fn () => app(FinalizesOrderPlacement::class)->execute(finalizationWriteoffRequest($order)))
        ->toThrow(RuntimeException::class, 'writeoff precommit fault')
        ->and($order->refresh()->isDraft())->toBeTrue()
        ->and($order->placement_writeoff_proof_sha256)->toBeNull()
        ->and($order->placement_writeoff_amount_minor)->toBeNull()
        ->and($order->placement_finalization_identity)->toBeNull()
        ->and($order->order_placed_claim_identity)->toBeNull();
    Event::assertNotDispatched(OrderPlaced::class);
});

it('recovers the same committed writeoff claim after an afterCommit listener fault', function () {
    $order = Order::factory()->create(['total' => 94, 'currency_code' => 'USD', 'notes' => null]);
    $request = finalizationWriteoffRequest($order);
    $attempts = 0;
    Event::listen(OrderPlaced::class, function (OrderPlaced $event) use (&$attempts): void {
        $attempts++;
        expect($event->order->isPlaced())->toBeTrue()
            ->and($event->order->placement_writeoff_amount_minor)->toBe(94);
        $event->order->forceFill(['notes' => 'one committed listener effect'])->saveQuietly();
        if ($attempts === 1) {
            throw new RuntimeException('writeoff listener fault');
        }
    });

    expect(fn () => app(FinalizesOrderPlacement::class)->execute($request))
        ->toThrow(RuntimeException::class, 'writeoff listener fault');
    $order->refresh();
    $claim = $order->order_placed_claim_identity;
    $placedAt = $order->getRawOriginal('placed_at');
    expect($order->isPlaced())->toBeTrue()
        ->and($order->total)->toBe(94)
        ->and($order->placement_writeoff_proof_sha256)->toBe(str_repeat('d', 64))
        ->and($claim)->not->toBeNull()
        ->and($order->order_placed_claim_dispatched_at)->toBeNull()
        ->and($order->notes)->toBeNull();

    $recovered = app(FinalizesOrderPlacement::class)->execute($request);
    app(FinalizesOrderPlacement::class)->execute($request);
    expect($recovered->placement_replayed)->toBeTrue()
        ->and($recovered->order_placed_claim_identity)->toBe($claim)
        ->and($order->refresh()->getRawOriginal('placed_at'))->toBe($placedAt)
        ->and($order->order_placed_claim_dispatched_at)->not->toBeNull()
        ->and($order->notes)->toBe('one committed listener effect')
        ->and($order->transactions()->count())->toBe(0)
        ->and($attempts)->toBe(2);
});
