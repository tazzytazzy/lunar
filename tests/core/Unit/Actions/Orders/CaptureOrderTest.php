<?php

use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Event;
use Lunar\Core\Actions\Orders\CaptureOrder;
use Lunar\Core\Contracts\Actions\Orders\FinalizesOrderCapture;
use Lunar\Core\Contracts\Actions\Orders\FinalizesOrderPlacement;
use Lunar\Core\DataObjects\FinalizeOrderCaptureRequest;
use Lunar\Core\DataObjects\FinalizeOrderPlacementRequest;
use Lunar\Core\DataObjects\PaymentCapture;
use Lunar\Core\Events\Orders\OrderPlaced;
use Lunar\Core\Exceptions\OrderActionException;
use Lunar\Core\Facades\Payments;
use Lunar\Core\Models\Currency;
use Lunar\Core\Models\Language;
use Lunar\Core\Models\Order;
use Lunar\Core\Models\Transaction;
use Lunar\Core\Support\OrderFinalizationFingerprint;
use Lunar\Tests\Core\Stubs\TestPaymentDriver;
use Lunar\Tests\Core\TestCase;

uses(TestCase::class);
uses(DatabaseTruncation::class);

beforeEach(function () {
    Language::factory()->create(['default' => true, 'code' => 'en']);

    $this->currency = Currency::factory()->create([
        'default' => true,
        'decimal_places' => 2,
    ]);

    Payments::extend('testing', fn ($app) => $app->make(TestPaymentDriver::class));
});

it('captures a successful intent within the transaction amount', function () {
    $order = Order::factory()->create(['currency_code' => $this->currency->code]);

    $intent = Transaction::factory()->create([
        'order_id' => $order->id,
        'type' => 'intent',
        'success' => true,
        'driver' => 'testing',
        'amount' => 10_000,
    ]);

    $result = app(CaptureOrder::class)->execute($order, $intent->id, '50.00');

    expect($result)->toBeInstanceOf(PaymentCapture::class);
    expect($result->success)->toBeTrue();
});

it('rejects capturing more than the intent amount', function () {
    $order = Order::factory()->create(['currency_code' => $this->currency->code]);

    $intent = Transaction::factory()->create([
        'order_id' => $order->id,
        'type' => 'intent',
        'success' => true,
        'driver' => 'testing',
        'amount' => 5_000,
    ]);

    app(CaptureOrder::class)->execute($order, $intent->id, '75.00');
})->throws(OrderActionException::class, 'Capture amount exceeds the transaction amount.');

it('rejects capturing against a non-intent transaction', function () {
    $order = Order::factory()->create(['currency_code' => $this->currency->code]);

    $capture = Transaction::factory()->create([
        'order_id' => $order->id,
        'type' => 'capture',
        'success' => true,
        'driver' => 'testing',
        'amount' => 5_000,
    ]);

    app(CaptureOrder::class)->execute($order, $capture->id, '10.00');
})->throws(OrderActionException::class);

it('rejects capturing an order that already has a successful capture', function () {
    $order = Order::factory()->create(['currency_code' => $this->currency->code]);

    $intent = Transaction::factory()->create([
        'order_id' => $order->id,
        'type' => 'intent',
        'success' => true,
        'driver' => 'testing',
        'amount' => 5_000,
    ]);

    Transaction::factory()->create([
        'order_id' => $order->id,
        'type' => 'capture',
        'success' => true,
        'driver' => 'testing',
        'amount' => 5_000,
    ]);

    app(CaptureOrder::class)->execute($order, $intent->id, '50.00');
})->throws(OrderActionException::class, 'Order has already been captured.');

it('reports canRun false when a capture already exists', function () {
    $order = Order::factory()->create(['currency_code' => $this->currency->code]);

    Transaction::factory()->create([
        'order_id' => $order->id,
        'type' => 'intent',
        'success' => true,
        'driver' => 'testing',
        'amount' => 5_000,
    ]);

    Transaction::factory()->create([
        'order_id' => $order->id,
        'type' => 'capture',
        'success' => true,
        'driver' => 'testing',
        'amount' => 5_000,
    ]);

    expect(CaptureOrder::canRun($order))->toBeFalse();
});

it('denies legacy and provider-free collection from a stale writeoff order before a driver call', function () {
    $order = Order::factory()->create(['total' => 94, 'currency_code' => $this->currency->code]);
    $stale = $order->fresh();
    Event::fake([OrderPlaced::class]);
    $request = new FinalizeOrderPlacementRequest(
        OrderFinalizationFingerprint::CONTRACT_VERSION,
        $order->public_id, 'order_placement', 'writeoff:capture-fence', str_repeat('a', 64),
        94, $order->currency_code, null, null, 94, str_repeat('b', 64),
    );
    app(FinalizesOrderPlacement::class)->execute($request);
    // Bypass recomputation only to exercise collection fences against a deliberately corrupted ledger.
    $intent = Transaction::factory()->for($order)->createQuietly([
        'type' => 'intent', 'success' => true, 'driver' => 'forbidden', 'amount' => 94,
    ]);
    Payments::shouldReceive('driver')->never();

    expect(CaptureOrder::canRun($stale))->toBeFalse()
        ->and(fn () => app(CaptureOrder::class)->execute($stale, $intent->id, '0.94'))
        ->toThrow(OrderActionException::class, 'cannot be collected')
        ->and(fn () => app(FinalizesOrderCapture::class)->execute(
            new FinalizeOrderCaptureRequest(
                OrderFinalizationFingerprint::CONTRACT_VERSION,
                $order->public_id, 'order_capture', 'later:capture', 'forbidden', 'later',
                94, $order->currency_code, str_repeat('c', 64),
            ),
        ))->toThrow(OrderActionException::class, 'cannot be collected')
        ->and($order->captures()->count())->toBe(0);
});

it('denies a legacy driver dispatch inside an outer transaction', function () {
    $order = Order::factory()->create(['currency_code' => $this->currency->code]);
    $intent = Transaction::factory()->for($order)->create([
        'type' => 'intent', 'success' => true, 'driver' => 'forbidden', 'amount' => 1000,
    ]);
    Payments::shouldReceive('driver')->never();
    expect(fn () => $order->getConnection()->transaction(
        fn () => app(CaptureOrder::class)->execute($order, $intent->id, '1.00'),
    ))->toThrow(OrderActionException::class, 'outside-transaction');
});
