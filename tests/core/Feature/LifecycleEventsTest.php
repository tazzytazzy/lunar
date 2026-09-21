<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Lunar\Core\Actions\Carts\MergeCart;
use Lunar\Core\Contracts\OrderPlacedEventDispatcher;
use Lunar\Core\Enums\StockMovementType;
use Lunar\Core\Events\Carts\CartCreated;
use Lunar\Core\Events\Carts\CartDeleted;
use Lunar\Core\Events\Carts\CartMerged;
use Lunar\Core\Events\Customers\CustomerCreated;
use Lunar\Core\Events\Customers\CustomerDeleted;
use Lunar\Core\Events\Customers\CustomerUpdated;
use Lunar\Core\Events\Discounts\DiscountCreated;
use Lunar\Core\Events\Discounts\DiscountDeleted;
use Lunar\Core\Events\Discounts\DiscountUpdated;
use Lunar\Core\Events\Orders\OrderPlaced;
use Lunar\Core\Models\Cart;
use Lunar\Core\Models\Channel;
use Lunar\Core\Models\Currency;
use Lunar\Core\Models\Customer;
use Lunar\Core\Models\Discount;
use Lunar\Core\Models\Language;
use Lunar\Core\Models\Location;
use Lunar\Core\Models\Order;
use Lunar\Core\Models\OrderLine;
use Lunar\Core\Models\ProductVariant;
use Lunar\Tests\Core\TestCase;

uses(TestCase::class);
uses(RefreshDatabase::class);

beforeEach(function () {
    Language::factory()->create(['default' => true, 'code' => 'en']);
    Currency::factory()->create(['default' => true, 'decimal_places' => 2]);
    Channel::factory()->create(['default' => true]);
});

test('customer lifecycle dispatches created, updated and deleted', function () {
    Event::fake([CustomerCreated::class, CustomerUpdated::class, CustomerDeleted::class]);

    $customer = Customer::factory()->create();
    Event::assertDispatched(CustomerCreated::class, fn ($e) => $e->customer->is($customer));

    $customer->update(['meta' => ['vip' => true]]);
    Event::assertDispatched(CustomerUpdated::class, fn ($e) => $e->customer->is($customer));

    $customer->delete();
    Event::assertDispatched(CustomerDeleted::class, fn ($e) => $e->customer->is($customer));
});

test('discount lifecycle dispatches created, updated and deleted', function () {
    Event::fake([DiscountCreated::class, DiscountUpdated::class, DiscountDeleted::class]);

    $discount = Discount::factory()->create();
    Event::assertDispatched(DiscountCreated::class, fn ($e) => $e->discount->is($discount));

    $discount->update(['name' => 'Updated']);
    Event::assertDispatched(DiscountUpdated::class, fn ($e) => $e->discount->is($discount));

    $discount->delete();
    Event::assertDispatched(DiscountDeleted::class, fn ($e) => $e->discount->is($discount));
});

test('cart dispatches created and deleted', function () {
    Event::fake([CartCreated::class, CartDeleted::class]);

    $cart = Cart::factory()->create();
    Event::assertDispatched(CartCreated::class, fn ($e) => $e->cart->is($cart));

    $cart->delete();
    Event::assertDispatched(CartDeleted::class, fn ($e) => $e->cart->is($cart));
});

test('merging carts dispatches cart merged', function () {
    $target = Cart::factory()->create();
    $source = Cart::factory()->create();

    Event::fake([CartMerged::class]);

    app(MergeCart::class)->execute($target, $source);

    Event::assertDispatched(
        CartMerged::class,
        fn ($e) => $e->target->is($target) && $e->source->is($source),
    );
});

test('merging a cart into itself dispatches nothing', function () {
    $cart = Cart::factory()->create();

    Event::fake([CartMerged::class]);

    app(MergeCart::class)->execute($cart, $cart);

    Event::assertNotDispatched(CartMerged::class);
});

test('ordinary and finalizer order placement events expose the expected identity', function () {
    $ordinaryOrder = Order::factory()->create();
    $ordinaryEvent = new OrderPlaced($ordinaryOrder);

    expect($ordinaryEvent->finalizationIdentity)->toBeNull();

    $claimIdentity = str_repeat('d', 64);
    $finalizedOrder = Order::factory()->create([
        'placed_at' => now(),
        'placement_transition_kind' => 'order_placement',
        'placement_finalization_identity' => 'checkout:placed',
        'placement_source_state_digest_sha256' => str_repeat('a', 64),
        'placement_fingerprint_sha256' => str_repeat('b', 64),
        'order_placed_claim_identity' => $claimIdentity,
    ]);

    Event::fake([OrderPlaced::class]);

    app(OrderPlacedEventDispatcher::class)->dispatch($finalizedOrder->public_id, $claimIdentity);
    app(OrderPlacedEventDispatcher::class)->dispatch($finalizedOrder->public_id, $claimIdentity);

    Event::assertDispatchedTimes(OrderPlaced::class, 1);
    Event::assertDispatched(
        OrderPlaced::class,
        fn (OrderPlaced $event) => $event->order->is($finalizedOrder)
            && $event->finalizationIdentity === $claimIdentity,
    );

    expect($finalizedOrder->refresh()->order_placed_claim_dispatched_at)->not->toBeNull();
});

test('the recovery command passes only pending order sid and claim identity', function () {
    $pending = Order::factory()->create();
    $completed = Order::factory()->create();

    $pending->forceFill([
        'placed_at' => now(),
        'placement_transition_kind' => 'order_placement',
        'placement_finalization_identity' => 'checkout:pending',
        'placement_source_state_digest_sha256' => str_repeat('a', 64),
        'placement_fingerprint_sha256' => str_repeat('b', 64),
        'order_placed_claim_identity' => str_repeat('c', 64),
    ])->saveQuietly();
    $completed->forceFill([
        'placed_at' => now(),
        'placement_transition_kind' => 'order_placement',
        'placement_finalization_identity' => 'checkout:completed',
        'placement_source_state_digest_sha256' => str_repeat('d', 64),
        'placement_fingerprint_sha256' => str_repeat('e', 64),
        'order_placed_claim_identity' => str_repeat('f', 64),
        'order_placed_claim_dispatched_at' => now(),
    ])->saveQuietly();

    $dispatcher = new class implements OrderPlacedEventDispatcher
    {
        /** @var list<array{string, string}> */
        public array $calls = [];

        public function dispatch(string $lunarOrderSid, string $orderPlacedClaimIdentity): void
        {
            $this->calls[] = [$lunarOrderSid, $orderPlacedClaimIdentity];
        }
    };
    app()->instance(OrderPlacedEventDispatcher::class, $dispatcher);

    $this->artisan('lunar:orders:dispatch-pending-placed-events')->assertSuccessful();

    expect($dispatcher->calls)->toBe([
        [$pending->public_id, str_repeat('c', 64)],
    ]);
});

test('duplicate claim publication leaves fulfilment and stock correct', function () {
    $location = Location::factory()->create(['default' => true]);
    $variant = ProductVariant::factory()->create();
    $variant->adjustStock($location, 10, StockMovementType::Received);
    $order = Order::factory()->create();
    OrderLine::factory()->create([
        'order_id' => $order->id,
        'purchasable_type' => $variant->getMorphClass(),
        'purchasable_id' => $variant->id,
        'type' => 'physical',
        'quantity' => 3,
        'requires_fulfilment' => true,
    ]);
    $claimIdentity = str_repeat('d', 64);

    $order->forceFill([
        'placed_at' => now(),
        'placement_transition_kind' => 'order_placement',
        'placement_finalization_identity' => 'checkout:duplicate-safe',
        'placement_source_state_digest_sha256' => str_repeat('a', 64),
        'placement_fingerprint_sha256' => str_repeat('b', 64),
        'order_placed_claim_identity' => $claimIdentity,
    ])->saveQuietly();

    app(OrderPlacedEventDispatcher::class)->dispatch($order->public_id, $claimIdentity);
    $order->forceFill(['order_placed_claim_dispatched_at' => null])->saveQuietly();
    app(OrderPlacedEventDispatcher::class)->dispatch($order->public_id, $claimIdentity);
    $order->refresh();
    $variant->refresh();

    expect($order->fulfilments()->count())->toBe(1)
        ->and($variant->stock_on_hand)->toBe(10)
        ->and($variant->stock_committed)->toBe(3)
        ->and($variant->stock_available)->toBe(7)
        ->and($order->order_placed_claim_dispatched_at)->not->toBeNull();
});

test('listener failure rolls back claim completion fulfilment and stock', function () {
    $location = Location::factory()->create(['default' => true]);
    $variant = ProductVariant::factory()->create();
    $variant->adjustStock($location, 10, StockMovementType::Received);
    $order = Order::factory()->create();
    OrderLine::factory()->create([
        'order_id' => $order->id,
        'purchasable_type' => $variant->getMorphClass(),
        'purchasable_id' => $variant->id,
        'type' => 'physical',
        'quantity' => 3,
        'requires_fulfilment' => true,
    ]);
    $claimIdentity = str_repeat('e', 64);
    $order->forceFill([
        'placed_at' => now(),
        'placement_transition_kind' => 'order_placement',
        'placement_finalization_identity' => 'checkout:listener-failure',
        'placement_source_state_digest_sha256' => str_repeat('a', 64),
        'placement_fingerprint_sha256' => str_repeat('b', 64),
        'order_placed_claim_identity' => $claimIdentity,
    ])->saveQuietly();

    Event::listen(OrderPlaced::class, static function (OrderPlaced $event) use ($claimIdentity): void {
        if ($event->finalizationIdentity === $claimIdentity) {
            throw new RuntimeException('listener failed');
        }
    });

    expect(fn () => app(OrderPlacedEventDispatcher::class)->dispatch($order->public_id, $claimIdentity))
        ->toThrow(RuntimeException::class, 'listener failed');

    $order->refresh();
    $variant->refresh();

    expect($order->order_placed_claim_dispatched_at)->toBeNull()
        ->and($order->fulfilments()->count())->toBe(0)
        ->and($variant->stock_on_hand)->toBe(10)
        ->and($variant->stock_committed)->toBe(0)
        ->and($variant->stock_available)->toBe(10);
});
