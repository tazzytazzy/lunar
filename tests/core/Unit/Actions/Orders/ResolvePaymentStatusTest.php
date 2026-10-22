<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Lunar\Core\Actions\Orders\CaptureOrder;
use Lunar\Core\Actions\Orders\RecomputeOrderStatus;
use Lunar\Core\Actions\Orders\ResolvePaymentStatus;
use Lunar\Core\Contracts\Actions\Orders\FinalizesOrderPlacement;
use Lunar\Core\DataObjects\FinalizeOrderPlacementRequest;
use Lunar\Core\Events\Orders\OrderPlaced;
use Lunar\Core\Exceptions\OrderActionException;
use Lunar\Core\Models\Currency;
use Lunar\Core\Models\Language;
use Lunar\Core\Models\Order;
use Lunar\Core\Models\Transaction;
use Lunar\Core\States\Order\Payment\Authorized;
use Lunar\Core\States\Order\Payment\Paid;
use Lunar\Core\States\Order\Payment\PartiallyPaid;
use Lunar\Core\States\Order\Payment\PartiallyRefunded;
use Lunar\Core\States\Order\Payment\Pending;
use Lunar\Core\States\Order\Payment\Refunded;
use Lunar\Core\States\Order\Payment\Voided;
use Lunar\Core\Support\OrderFinalizationFingerprint;
use Lunar\Tests\Core\TestCase;

uses(TestCase::class);
uses(RefreshDatabase::class);

beforeEach(function () {
    Language::factory()->create(['default' => true, 'code' => 'en']);
    Currency::factory()->create(['default' => true]);
});

function resolvePayment(Order $order): string
{
    return (new ResolvePaymentStatus)->execute($order);
}

test('an order with no transactions is pending', function () {
    $order = Order::factory()->create(['total' => 1000]);

    expect(resolvePayment($order))->toBe(Pending::class);
});

test('a successful intent with no capture is authorized', function () {
    $order = Order::factory()->create(['total' => 1000]);
    $order->transactions()->createQuietly(['type' => 'intent', 'success' => true, 'amount' => 1000, 'driver' => 'lunar', 'reference' => 'A', 'status' => 'authorized']);

    expect(resolvePayment($order))->toBe(Authorized::class);
});

test('a partial capture is partially paid', function () {
    $order = Order::factory()->create(['total' => 1000]);
    $order->transactions()->createQuietly(['type' => 'capture', 'success' => true, 'amount' => 400, 'driver' => 'lunar', 'reference' => 'C', 'status' => 'settled']);

    expect(resolvePayment($order))->toBe(PartiallyPaid::class);
});

test('a full capture is paid', function () {
    $order = Order::factory()->create(['total' => 1000]);
    $order->transactions()->createQuietly(['type' => 'capture', 'success' => true, 'amount' => 1000, 'driver' => 'lunar', 'reference' => 'C', 'status' => 'settled']);

    expect(resolvePayment($order))->toBe(Paid::class);
});

test('a partial refund against a full capture is partially refunded', function () {
    $order = Order::factory()->create(['total' => 1000]);
    $order->transactions()->createQuietly(['type' => 'capture', 'success' => true, 'amount' => 1000, 'driver' => 'lunar', 'reference' => 'C', 'status' => 'settled']);
    $order->transactions()->createQuietly(['type' => 'refund', 'success' => true, 'amount' => 300, 'driver' => 'lunar', 'reference' => 'R', 'status' => 'refunded']);

    expect(resolvePayment($order))->toBe(PartiallyRefunded::class);
});

test('a full refund is refunded', function () {
    $order = Order::factory()->create(['total' => 1000]);
    $order->transactions()->createQuietly(['type' => 'capture', 'success' => true, 'amount' => 1000, 'driver' => 'lunar', 'reference' => 'C', 'status' => 'settled']);
    $order->transactions()->createQuietly(['type' => 'refund', 'success' => true, 'amount' => 1000, 'driver' => 'lunar', 'reference' => 'R', 'status' => 'refunded']);

    expect(resolvePayment($order))->toBe(Refunded::class);
});

test('a failed-only ledger is voided', function () {
    $order = Order::factory()->create(['total' => 1000]);
    $order->transactions()->createQuietly(['type' => 'intent', 'success' => false, 'amount' => 1000, 'driver' => 'lunar', 'reference' => 'F', 'status' => 'failed']);

    expect(resolvePayment($order))->toBe(Voided::class);
});

function paymentWriteoffRequest(Order $order): FinalizeOrderPlacementRequest
{
    return new FinalizeOrderPlacementRequest(
        OrderFinalizationFingerprint::CONTRACT_VERSION,
        $order->public_id, 'order_placement', 'writeoff:payment-status', str_repeat('a', 64),
        $order->total, $order->currency_code, null, null, $order->total, str_repeat('b', 64),
    );
}

test('persisted positive writeoff resolves and recomputes as paid even with a stale caller', function () {
    $order = Order::factory()->create(['total' => 94]);
    $stale = $order->fresh();
    Event::fake([OrderPlaced::class]);
    app(FinalizesOrderPlacement::class)->execute(paymentWriteoffRequest($order));

    expect(resolvePayment($stale))->toBe(Paid::class);
    app(RecomputeOrderStatus::class)->execute($stale);
    expect((string) $order->refresh()->payment_status)->toBe('paid')
        ->and($order->total)->toBe(94)
        ->and($order->transactions()->count())->toBe(0);
});

test('persisted writeoff corruption cannot resolve as paid or replay', function (string $field, mixed $value) {
    $order = Order::factory()->create(['total' => 94]);
    Event::fake([OrderPlaced::class]);
    $request = paymentWriteoffRequest($order);
    app(FinalizesOrderPlacement::class)->execute($request);
    $order->newModelQuery()->whereKey($order->id)->update([$field => $value]);

    expect(fn () => resolvePayment($order))->toThrow(OrderActionException::class)
        ->and(fn () => app(FinalizesOrderPlacement::class)->execute($request))
        ->toThrow(OrderActionException::class);
})->with([
    ['placement_writeoff_amount_minor', null],
    ['placement_writeoff_amount_minor', 0],
    ['placement_writeoff_amount_minor', 93],
    ['placement_writeoff_proof_sha256', null],
    ['placement_writeoff_proof_sha256', str_repeat('c', 64)],
    ['placement_zero_total_proof_sha256', str_repeat('c', 64)],
    ['placement_source_state_digest_sha256', str_repeat('c', 64)],
    ['placement_finalization_identity', 'other-caller'],
    ['order_placed_claim_identity', str_repeat('c', 64)],
    ['placement_fingerprint_sha256', str_repeat('c', 64)],
    ['currency_code', 'EUR'],
    ['total', 93],
    ['placed_at', null],
]);

test('erasing both writeoff columns cannot reopen positive native placement', function () {
    $order = Order::factory()->create(['total' => 94]);
    Event::fake([OrderPlaced::class]);
    $request = paymentWriteoffRequest($order);
    app(FinalizesOrderPlacement::class)->execute($request);
    $order->newModelQuery()->whereKey($order->id)->update([
        'placement_writeoff_amount_minor' => null,
        'placement_writeoff_proof_sha256' => null,
    ]);
    expect(fn () => resolvePayment($order))->toThrow(OrderActionException::class)
        ->and(fn () => app(FinalizesOrderPlacement::class)->execute($request))->toThrow(OrderActionException::class)
        ->and(CaptureOrder::canRun($order))->toBeFalse();
});

test('writeoff validation reloads persisted provenance instead of trusting a stale caller', function () {
    $order = Order::factory()->create(['total' => 94]);
    Event::fake([OrderPlaced::class]);
    app(FinalizesOrderPlacement::class)->execute(paymentWriteoffRequest($order));
    $stale = $order->fresh();
    $order->newModelQuery()->whereKey($order->id)->update(['placement_writeoff_amount_minor' => 93]);

    expect(fn () => OrderFinalizationFingerprint::assertPlacementWriteoff($stale))
        ->toThrow(OrderActionException::class);
});

test('writeoff helper resolver and replay reject persisted successful financial authority', function (string $type) {
    $order = Order::factory()->create(['total' => 94]);
    Event::fake([OrderPlaced::class]);
    $request = paymentWriteoffRequest($order);
    app(FinalizesOrderPlacement::class)->execute($request);
    $stale = $order->fresh();
    // Deliberate invalid ingress reaches validation without observer recomputation rejecting setup.
    Transaction::factory()->for($order)->createQuietly([
        'type' => $type, 'success' => true, 'amount' => 94,
    ]);

    expect(fn () => OrderFinalizationFingerprint::assertPlacementWriteoff($stale))->toThrow(OrderActionException::class)
        ->and(fn () => resolvePayment($stale))->toThrow(OrderActionException::class)
        ->and(fn () => app(FinalizesOrderPlacement::class)->execute($request))->toThrow(OrderActionException::class);
})->with(['intent', 'capture', 'refund']);
