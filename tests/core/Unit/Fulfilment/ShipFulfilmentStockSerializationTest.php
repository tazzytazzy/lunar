<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Lunar\Core\Actions\Fulfilment\ShipFulfilment;
use Lunar\Core\Contracts\Purchasable;
use Lunar\Core\Contracts\FulfilmentStateConfig;
use Lunar\Core\Contracts\OrderNotificationManifest;
use Lunar\Core\Contracts\TracksStock;
use Lunar\Core\DataObjects\PriceValue;
use Lunar\Core\Enums\FulfilmentStateCategory;
use Lunar\Core\Enums\NotificationScope;
use Lunar\Core\Events\Fulfilment\FulfilmentStatusUpdated;
use Lunar\Core\Enums\StockMovementType;
use Lunar\Core\Exceptions\FulfilmentException;
use Lunar\Core\Facades\Carriers;
use Lunar\Core\Models\Currency;
use Lunar\Core\Models\Fulfilment;
use Lunar\Core\Models\FulfilmentLine;
use Lunar\Core\Models\Language;
use Lunar\Core\Models\Location;
use Lunar\Core\Models\Order;
use Lunar\Core\Models\OrderLine;
use Lunar\Core\Models\ProductVariant;
use Lunar\Core\Models\StockMovement;
use Lunar\Core\Models\StockLevel;
use Lunar\Core\Models\StockReservation;
use Lunar\Core\Models\TaxClass;
use Lunar\Core\Shipping\Carriers\Carrier;
use Lunar\Tests\Core\Stubs\TestPurchasable;
use Lunar\Tests\Core\TestCase;
use Spatie\ModelStates\Exceptions\CouldNotPerformTransition;
use Spatie\Activitylog\Models\Activity;

uses(TestCase::class);
uses(RefreshDatabase::class);

class StockSerializationShipmentNotice
{
    public static array $constructed = [];

    public function __construct(public Fulfilment $fulfilment)
    {
        self::$constructed[] = $fulfilment;
    }
}

class StockSerializationInspectableShip extends ShipFulfilment
{
    public function discoverStockVariantIds(Fulfilment $fulfilment): array
    {
        return $this->stockVariantIds($fulfilment);
    }
}

class StockSerializationTrackedItem extends Model implements Purchasable, TracksStock
{
    protected $guarded = [];

    protected $casts = ['meta' => 'array'];

    public function getTable()
    {
        return (new Order)->getTable();
    }

    public function syncStockCommitment(): void
    {
        $committed = 0;
        $lines = OrderLine::query()
            ->where('purchasable_type', $this->getMorphClass())
            ->where('purchasable_id', $this->getKey())
            ->where('requires_fulfilment', true)->get();

        foreach ($lines as $line) {
            $order = Order::query()->findOrFail($line->order_id);
            if ($order->placed_at === null) {
                continue;
            }

            $fulfilled = 0;
            foreach (FulfilmentLine::query()->where('order_line_id', $line->id)->get() as $parcelLine) {
                $parcel = Fulfilment::query()->findOrFail($parcelLine->fulfilment_id);
                if ($parcel->state->category() === FulfilmentStateCategory::Fulfilled) {
                    $fulfilled += $parcelLine->quantity;
                }
            }
            $committed += max(0, $line->quantity - $fulfilled);
        }

        // This fixture stores its own order-book-derived commitment in an existing JSON column.
        $meta = $this->meta;
        $meta['committed'] = $committed;
        $this->forceFill(['meta' => $meta])->save();
    }

    public function reserveStock(int $quantity, ?DateTimeInterface $expiresAt = null, ?Model $reference = null, ?string $note = null): StockReservation
    {
        throw new LogicException('This shipment fixture does not support checkout reservations.');
    }

    private function descriptor(): TestPurchasable
    {
        return new TestPurchasable(
            name: 'Tracked shipment item',
            description: 'Test-local persisted inventory',
            identifier: 'stock-serialization-item-'.$this->getKey(),
            price: new PriceValue(100, Currency::query()->where('default', true)->firstOrFail()),
            taxClass: TaxClass::query()->findOrFail($this->meta['tax_class_id']),
        );
    }

    public function getPrice()
    {
        return $this->descriptor()->getPrice();
    }

    public function getPrices(): Collection
    {
        return $this->descriptor()->getPrices();
    }

    public function getUnitQuantity(): int
    {
        return 1;
    }

    public function getTaxClass(): TaxClass
    {
        return $this->descriptor()->getTaxClass();
    }

    public function getTaxReference()
    {
        return null;
    }

    public function getType()
    {
        return 'physical';
    }

    public function getName()
    {
        return $this->descriptor()->getName();
    }

    public function getDescription()
    {
        return $this->descriptor()->getDescription();
    }

    public function getOption()
    {
        return null;
    }

    public function getOptions(): Collection
    {
        return collect();
    }

    public function getIdentifier()
    {
        return $this->descriptor()->getIdentifier();
    }

    public function isShippable()
    {
        return true;
    }

    public function requiresFulfilment(): bool
    {
        return true;
    }

    public function getThumbnail()
    {
        return null;
    }

    public function canBeFulfilledAtQuantity(int $quantity): bool
    {
        return $quantity <= $this->getTotalInventory();
    }

    public function getTotalInventory(): int
    {
        return max(0, $this->meta['on_hand'] - $this->meta['committed']);
    }

    public function isPurchasable(): bool
    {
        return true;
    }
}

beforeEach(function () {
    Language::factory()->create(['default' => true, 'code' => 'en']);
    Currency::factory()->create(['default' => true]);
    $this->stockSerializationLocation = Location::factory()->create(['default' => true]);
});

function stockSerializationGraph(Location $location): array
{
    $order = Order::factory()->create(['placed_at' => null]);
    $physical = ProductVariant::factory()->create();
    $commitment = ProductVariant::factory()->create();

    $physical->adjustStock($location, 10, StockMovementType::Received);
    $commitment->adjustStock($location, 10, StockMovementType::Received);

    $line = OrderLine::factory()->create([
        'order_id' => $order->id,
        'purchasable_type' => $physical->getMorphClass(),
        'purchasable_id' => $physical->id,
        'type' => 'physical',
        'requires_fulfilment' => true,
        'quantity' => 3,
    ]);
    OrderLine::factory()->create([
        'order_id' => $order->id,
        'purchasable_type' => $commitment->getMorphClass(),
        'purchasable_id' => $commitment->id,
        'type' => 'physical',
        'requires_fulfilment' => true,
        'quantity' => 2,
    ]);

    $fulfilment = Fulfilment::factory()->create([
        'order_id' => $order->id,
        'location_id' => $location->id,
    ]);
    FulfilmentLine::factory()->create([
        'fulfilment_id' => $fulfilment->id,
        'order_line_id' => $line->id,
        'quantity' => 3,
    ]);

    return [$fulfilment->fresh(), $order, $physical, $commitment];
}

function stockSerializationSortedKeys(ProductVariant ...$variants): array
{
    $keys = array_map(fn (ProductVariant $variant) => $variant->getKey(), $variants);
    sort($keys, SORT_STRING);

    return $keys;
}

test('N01 cold discovery includes physical and unshipped commitment roots without loading caller relations', function () {
    [$fulfilment, , $physical, $commitment] = stockSerializationGraph($this->stockSerializationLocation);
    $attributes = $fulfilment->getAttributes();
    $relations = $fulfilment->getRelations();

    $keys = app(StockSerializationInspectableShip::class)->discoverStockVariantIds($fulfilment);

    expect($keys)->toBe(stockSerializationSortedKeys($physical, $commitment))
        ->and($fulfilment->getAttributes())->toBe($attributes)
        ->and($fulfilment->getRelations())->toBe($relations)
        ->and($fulfilment->relationLoaded('lines'))->toBeFalse()
        ->and($fulfilment->relationLoaded('order'))->toBeFalse();
});

test('N02 warm discovery preserves loaded object identities attributes and stale counters', function () {
    [$fulfilment, , , $commitment] = stockSerializationGraph($this->stockSerializationLocation);
    $fulfilment->load('lines.orderLine.purchasable', 'order');
    $lines = $fulfilment->getRelation('lines');
    $line = $lines->first();
    $orderLine = $line->getRelation('orderLine');
    $physical = $orderLine->getRelation('purchasable');
    $order = $fulfilment->getRelation('order');
    $physical->forceFill(['stock_on_hand' => 999, 'stock_committed' => 888, 'stock_available' => 111]);
    $models = [$fulfilment, $line, $orderLine, $physical, $order];
    $attributes = array_map(fn ($model) => $model->getAttributes(), $models);
    $relations = array_map(fn ($model) => $model->getRelations(), $models);

    $keys = app(StockSerializationInspectableShip::class)->discoverStockVariantIds($fulfilment);

    expect($keys)->toBe(stockSerializationSortedKeys($physical, $commitment))
        ->and($fulfilment->getRelation('lines'))->toBe($lines)
        ->and($line->getRelation('orderLine'))->toBe($orderLine)
        ->and($orderLine->getRelation('purchasable'))->toBe($physical)
        ->and($fulfilment->getRelation('order'))->toBe($order)
        ->and(array_map(fn ($model) => $model->getAttributes(), $models))->toBe($attributes)
        ->and(array_map(fn ($model) => $model->getRelations(), $models))->toBe($relations);
});

test('N03 partial discovery resolves cold subpaths without assigning caller caches', function (string $loaded) {
    [$fulfilment, , $physical, $commitment] = stockSerializationGraph($this->stockSerializationLocation);
    $fulfilment->load($loaded);
    $models = [$fulfilment];
    if ($fulfilment->relationLoaded('lines')) {
        foreach ($fulfilment->getRelation('lines') as $line) {
            $models[] = $line;
            if ($line->relationLoaded('orderLine')) {
                $models[] = $line->getRelation('orderLine');
            }
        }
    }
    $relations = array_map(fn ($model) => $model->getRelations(), $models);
    $attributes = array_map(fn ($model) => $model->getAttributes(), $models);

    $keys = app(StockSerializationInspectableShip::class)->discoverStockVariantIds($fulfilment);

    expect($keys)->toBe(stockSerializationSortedKeys($physical, $commitment))
        ->and(array_map(fn ($model) => $model->getRelations(), $models))->toBe($relations)
        ->and(array_map(fn ($model) => $model->getAttributes(), $models))->toBe($attributes);
})->with(['lines', 'lines.orderLine', 'lines.orderLine.purchasable', 'order']);

test('N04 loaded physical identity and consumed order win over unused foreign keys', function () {
    [$fulfilment, , $unusedPhysical, $unusedCommitment] = stockSerializationGraph($this->stockSerializationLocation);
    [$other, $consumedOrder, $loadedPhysical, $currentCommitment] = stockSerializationGraph($this->stockSerializationLocation);
    $fulfilment->load('lines.orderLine.purchasable');
    $orderLine = $fulfilment->getRelation('lines')->first()->getRelation('orderLine');
    $orderLine->setRelation('purchasable', $loadedPhysical);
    $fulfilment->setRelation('order', $consumedOrder);
    $consumedOrder->setRelation('lines', $consumedOrder->newCollection());

    $keys = app(StockSerializationInspectableShip::class)->discoverStockVariantIds($fulfilment);

    expect($keys)->toBe(stockSerializationSortedKeys($loadedPhysical, $currentCommitment))
        ->and($keys)->not->toContain($unusedPhysical->id, $unusedCommitment->id)
        ->and($orderLine->purchasable_id)->toBe($unusedPhysical->id)
        ->and($orderLine->getRelation('purchasable'))->toBe($loadedPhysical)
        ->and($fulfilment->getRelation('order'))->toBe($consumedOrder)
        ->and($consumedOrder->getRelation('lines'))->toHaveCount(0);
});

test('N01 native ship refreshes the fulfilment and retains physical stock commitment and tracking effects', function () {
    $variant = ProductVariant::factory()->create();
    $variant->adjustStock($this->stockSerializationLocation, 10, StockMovementType::Received);
    $order = Order::factory()->create(['placed_at' => null]);
    OrderLine::factory()->create([
        'order_id' => $order->id,
        'purchasable_type' => $variant->getMorphClass(),
        'purchasable_id' => $variant->id,
        'type' => 'physical',
        'quantity' => 3,
    ]);
    $order->update(['placed_at' => now()]);
    $fulfilment = $order->refresh()->fulfilments()->first();
    $before = $variant->fresh();

    expect($before->stock_on_hand)->toBe(10)
        ->and($before->stock_committed)->toBe(3);

    $shipped = $fulfilment->ship(['tracking_number' => 'SERIALIZATION-1']);

    expect($shipped)->toBe($fulfilment)
        ->and((string) $shipped->state)->toBe('shipped')
        ->and($shipped->shipped_at)->not->toBeNull()
        ->and($shipped->trackings()->pluck('tracking_number')->all())->toBe(['SERIALIZATION-1'])
        ->and((string) $order->refresh()->fulfilment_status)->toBe('fulfilled')
        ->and($variant->fresh()->stock_on_hand)->toBe(7)
        ->and($variant->fresh()->stock_committed)->toBe(0)
        ->and($variant->fresh()->stock_available)->toBe(7)
        ->and((int) StockMovement::where('product_variant_id', $variant->id)
            ->where('type', StockMovementType::Shipped)->sum('quantity'))->toBe(-3);
});

test('N05 discovery tolerates explicit null cached paths without populating them', function (string $path) {
    [$fulfilment, , , $commitment] = stockSerializationGraph($this->stockSerializationLocation);
    $fulfilment->load('lines.orderLine.purchasable', 'order');
    $line = $fulfilment->getRelation('lines')->first();
    $orderLine = $line->getRelation('orderLine');

    if ($path === 'lines') {
        $fulfilment->setRelation('lines', null);
    } elseif ($path === 'orderLine') {
        $line->setRelation('orderLine', null);
    } elseif ($path === 'purchasable') {
        $orderLine->setRelation('purchasable', null);
    } else {
        $fulfilment->setRelation('order', null);
    }

    $models = [$fulfilment, $line, $orderLine];
    $before = array_map(fn ($model) => $model->getRelations(), $models);
    $keys = app(StockSerializationInspectableShip::class)->discoverStockVariantIds($fulfilment);

    expect($keys)->toBe($path === 'order'
        ? [$orderLine->getRelation('purchasable')->getKey()]
        : stockSerializationSortedKeys($orderLine->purchasable()->getResults(), $commitment))
        ->and(array_map(fn ($model) => $model->getRelations(), $models))->toBe($before);
})->with(['lines', 'orderLine', 'purchasable', 'order']);

test('N05 discovery ignores a loaded variant with no key while retaining current order roots', function () {
    [$fulfilment, , $physical, $commitment] = stockSerializationGraph($this->stockSerializationLocation);
    $fulfilment->load('lines.orderLine');
    $withoutKey = new ProductVariant;
    $fulfilment->getRelation('lines')->first()->getRelation('orderLine')->setRelation('purchasable', $withoutKey);

    expect(app(StockSerializationInspectableShip::class)->discoverStockVariantIds($fulfilment))
        ->toBe(stockSerializationSortedKeys($physical, $commitment))
        ->and($withoutKey->getKey())->toBeNull()
        ->and($withoutKey->exists)->toBeFalse();
});

test('N07 discovery canonicalizes integer and string duplicate keys in lexical order', function () {
    [$fulfilment] = stockSerializationGraph($this->stockSerializationLocation);
    $fulfilment->load('lines.orderLine.purchasable');
    $line = $fulfilment->getRelation('lines')->first();
    $orderLine = $line->getRelation('orderLine');
    $variant = $orderLine->getRelation('purchasable');
    $lines = $line->newCollection();
    foreach ([2, '2', 10, '10'] as $key) {
        $copy = clone $line;
        $orderLineCopy = clone $orderLine;
        $variantCopy = clone $variant;
        $variantCopy->setKeyType(is_string($key) ? 'string' : 'int');
        $variantCopy->setAttribute($variantCopy->getKeyName(), $key);
        $orderLineCopy->setRelation('purchasable', $variantCopy);
        $copy->setRelation('orderLine', $orderLineCopy);
        $lines->push($copy);
    }
    $fulfilment->setRelation('lines', $lines);
    $fulfilment->setRelation('order', null);

    expect(app(StockSerializationInspectableShip::class)->discoverStockVariantIds($fulfilment))
        ->toBe([10, 2]);
});

test('N07 native root queries acquire distinct rows lexically before original transactional queries', function () {
    [$fulfilment, $order, $physical, $commitment] = stockSerializationGraph($this->stockSerializationLocation);
    $extra = ProductVariant::factory()->create(['id' => max($physical->id, $commitment->id) + 10000]);
    $extra->adjustStock($this->stockSerializationLocation, 10, StockMovementType::Received);
    OrderLine::factory()->create([
        'order_id' => $order->id,
        'purchasable_type' => $extra->getMorphClass(),
        'purchasable_id' => $extra->id,
        'requires_fulfilment' => true,
        'quantity' => 1,
    ]);
    $connection = $physical->getConnection();
    $level = $connection->transactionLevel();
    $queries = [];
    $connection->listen(function (QueryExecuted $query) use (&$queries, $connection, $level) {
        if ($query->connection === $connection && $connection->transactionLevel() > $level) {
            $queries[] = [$query->sql, $query->bindings];
        }
    });

    $fulfilment->ship();

    $expected = stockSerializationSortedKeys($physical, $commitment, $extra);
    foreach ($expected as $index => $key) {
        expect(strtolower($queries[$index][0]))->toContain('for update')
            ->and($queries[$index][0])->toContain($physical->getTable())
            ->and(array_map('strval', $queries[$index][1]))->toBe([(string) $key]);
    }
    $locks = array_filter($queries, fn (array $query) => str_contains(strtolower($query[0]), 'for update')
        && str_contains($query[0], $physical->getTable()));

    expect(count($locks))->toBeGreaterThanOrEqual(count($expected));
});

test('N08 ship and discovered native roots use the same actual connection', function () {
    [$fulfilment, $order, $physical, $commitment] = stockSerializationGraph($this->stockSerializationLocation);

    expect($fulfilment->getConnection())->toBe($physical->getConnection())
        ->and($order->getConnection())->toBe($physical->getConnection())
        ->and($commitment->getConnection())->toBe($physical->getConnection());
});

test('N09 nontracking rejection leaves stock tracking state and timestamps unchanged', function () {
    [$fulfilment, , $physical] = stockSerializationGraph($this->stockSerializationLocation);
    $fulfilment->update(['method' => 'collection']);
    $attributes = $fulfilment->fresh()->getAttributes();
    $stock = $physical->fresh()->getAttributes();
    $movements = StockMovement::where('product_variant_id', $physical->id)->count();

    expect(fn () => $fulfilment->ship(['tracking_number' => 'REJECTED']))
        ->toThrow(FulfilmentException::class);

    expect($fulfilment->fresh()->getAttributes())->toBe($attributes)
        ->and($physical->fresh()->getAttributes())->toBe($stock)
        ->and($fulfilment->trackings()->count())->toBe(0)
        ->and(StockMovement::where('product_variant_id', $physical->id)->count())->toBe($movements);
});

test('N09 illegal shipment transition rolls back without tracking or stock effects', function () {
    [$fulfilment, , $physical] = stockSerializationGraph($this->stockSerializationLocation);
    $fulfilment->cancel();
    $attributes = $fulfilment->fresh()->getAttributes();
    $stock = $physical->fresh()->getAttributes();
    $movements = StockMovement::where('product_variant_id', $physical->id)->count();

    expect(fn () => $fulfilment->ship(['tracking_number' => 'REJECTED']))
        ->toThrow(CouldNotPerformTransition::class);

    expect($fulfilment->fresh()->getAttributes())->toBe($attributes)
        ->and($physical->fresh()->getAttributes())->toBe($stock)
        ->and($fulfilment->trackings()->count())->toBe(0)
        ->and(StockMovement::where('product_variant_id', $physical->id)->count())->toBe($movements);
});

test('N09 real transition receives notify false and records shipment timestamp', function () {
    [$fulfilment] = stockSerializationGraph($this->stockSerializationLocation);

    $returned = app(ShipFulfilment::class)->execute($fulfilment, [], false);

    expect($returned)->toBe($fulfilment)
        ->and($fulfilment->notifyOnStatusChange)->toBeFalse()
        ->and((string) $fulfilment->state)->toBe('shipped')
        ->and($fulfilment->shipped_at)->not->toBeNull();
});

test('N10 genuine morph discovery error propagates before malformed tracking validation', function () {
    [$fulfilment, , $physical] = stockSerializationGraph($this->stockSerializationLocation);
    $map = Relation::morphMap();
    expect(array_key_exists('StockSerializationMissingPurchasable', $map))->toBeFalse();
    try {
        // Let the real updating observer resolve its purchasable, then withdraw the alias.
        Relation::morphMap(['StockSerializationMissingPurchasable' => ProductVariant::class]);
        $line = $fulfilment->lines()->first()->orderLine()->first();
        $line->update(['purchasable_type' => 'StockSerializationMissingPurchasable']);
        Relation::morphMap($map, false);
        $attributes = $fulfilment->fresh()->getAttributes();
        $stock = $physical->fresh()->getAttributes();
        $movements = StockMovement::where('product_variant_id', $physical->id)->count();

        expect(fn () => app(ShipFulfilment::class)->execute($fulfilment, ['not-an-entry']))
            ->toThrow(Error::class, 'StockSerializationMissingPurchasable');

        expect($fulfilment->fresh()->getAttributes())->toBe($attributes)
            ->and($physical->fresh()->getAttributes())->toBe($stock)
            ->and($fulfilment->trackings()->count())->toBe(0)
            ->and(StockMovement::where('product_variant_id', $physical->id)->count())->toBe($movements);
    } finally {
        Relation::morphMap($map, false);
    }
});

test('N06 native custom ProductVariant morph alias resolves through discovery and shipment', function () {
    [$fulfilment, , $physical, $commitment] = stockSerializationGraph($this->stockSerializationLocation);
    $map = Relation::morphMap();

    try {
        Relation::morphMap(['stock-serialization-variant' => ProductVariant::class]);
        $fulfilment->lines()->first()->orderLine()->first()->update([
            'purchasable_type' => 'stock-serialization-variant',
        ]);

        expect(app(StockSerializationInspectableShip::class)->discoverStockVariantIds($fulfilment))
            ->toBe(stockSerializationSortedKeys($physical, $commitment));

        $shipped = $fulfilment->ship(['tracking_number' => 'CUSTOM-MORPH']);

        expect((string) $shipped->state)->toBe('shipped')
            ->and($physical->fresh()->stock_on_hand)->toBe(7)
            ->and((int) StockMovement::where('product_variant_id', $physical->id)
                ->where('type', StockMovementType::Shipped)->sum('quantity'))->toBe(-3)
            ->and($shipped->trackings()->pluck('tracking_number')->all())->toBe(['CUSTOM-MORPH']);
    } finally {
        Relation::morphMap($map, false);
    }
});

test('N09 hold rejection precedes discovery and retains original no effects', function () {
    [$fulfilment, , $physical] = stockSerializationGraph($this->stockSerializationLocation);
    $fulfilment->update(['held_at' => now(), 'hold_reason' => 'Serialization regression']);
    $map = Relation::morphMap();
    expect(array_key_exists('StockSerializationMissingPurchasable', $map))->toBeFalse();
    try {
        Relation::morphMap(['StockSerializationMissingPurchasable' => ProductVariant::class]);
        $fulfilment->lines()->first()->orderLine()->first()->update([
            'purchasable_type' => 'StockSerializationMissingPurchasable',
        ]);
        Relation::morphMap($map, false);
        $attributes = $fulfilment->fresh()->getAttributes();
        $stock = $physical->fresh()->getAttributes();
        $movements = StockMovement::where('product_variant_id', $physical->id)->count();

        expect(fn () => $fulfilment->ship(['not-an-entry']))
            ->toThrow(FulfilmentException::class, __('lunar::exceptions.fulfilment_on_hold'));

        expect($fulfilment->fresh()->getAttributes())->toBe($attributes)
            ->and($physical->fresh()->getAttributes())->toBe($stock)
            ->and($fulfilment->trackings()->count())->toBe(0)
            ->and(StockMovement::where('product_variant_id', $physical->id)->count())->toBe($movements);
    } finally {
        Relation::morphMap($map, false);
    }
});

test('N09 invalid carrier tracking aborts before transition without stock or tracking effects', function () {
    [$fulfilment, , $physical] = stockSerializationGraph($this->stockSerializationLocation);
    Carriers::register(new class extends Carrier
    {
        public function getKey(): string
        {
            return 'stock-serialization-carrier';
        }

        public function getName(): string
        {
            return 'Serialization Carrier';
        }

        public function getServices(): array
        {
            return ['Next Day'];
        }

        protected function trackingNumberPattern(): ?string
        {
            return '/^[A-Z]{2}\d{6}$/';
        }
    });
    $attributes = $fulfilment->fresh()->getAttributes();
    $stock = $physical->fresh()->getAttributes();
    $movements = StockMovement::where('product_variant_id', $physical->id)->count();

    expect(fn () => $fulfilment->ship([
        'carrier' => 'stock-serialization-carrier',
        'tracking_number' => 'invalid',
    ]))->toThrow(FulfilmentException::class);

    expect($fulfilment->fresh()->getAttributes())->toBe($attributes)
        ->and($physical->fresh()->getAttributes())->toBe($stock)
        ->and($fulfilment->trackings()->count())->toBe(0)
        ->and(StockMovement::where('product_variant_id', $physical->id)->count())->toBe($movements);
});

test('N06 native nonvariant TracksStock model persists real commitment without variant physical movement', function () {
    $map = Relation::morphMap();

    try {
        Relation::morphMap(['stock-serialization-item' => StockSerializationTrackedItem::class]);
        $storage = Order::factory()->create(['meta' => [
            'tax_class_id' => TaxClass::factory()->create()->id,
            'on_hand' => 20,
            'committed' => 0,
        ]]);
        $item = StockSerializationTrackedItem::query()->findOrFail($storage->id);
        $order = Order::factory()->create(['placed_at' => now()]);
        $line = OrderLine::factory()->create([
            'order_id' => $order->id,
            'purchasable_type' => $item->getMorphClass(),
            'purchasable_id' => $item->getKey(),
            'requires_fulfilment' => true,
            'type' => 'physical',
            'quantity' => 3,
        ]);
        OrderLine::factory()->create([
            'order_id' => $order->id,
            'purchasable_type' => $item->getMorphClass(),
            'purchasable_id' => $item->getKey(),
            'requires_fulfilment' => true,
            'type' => 'physical',
            'quantity' => 2,
        ]);
        $fulfilment = Fulfilment::factory()->create([
            'order_id' => $order->id,
            'location_id' => $this->stockSerializationLocation->id,
        ]);
        FulfilmentLine::factory()->create([
            'fulfilment_id' => $fulfilment->id,
            'order_line_id' => $line->id,
            'quantity' => 1,
        ]);
        $item->syncStockCommitment();
        expect($item->fresh()->meta['committed'])->toBe(5)
            ->and($item)->toBeInstanceOf(Purchasable::class)
            ->and($item)->toBeInstanceOf(TracksStock::class)
            ->and($item instanceof ProductVariant)->toBeFalse()
            ->and(app(StockSerializationInspectableShip::class)->discoverStockVariantIds($fulfilment))->toBe([]);
        $movements = StockMovement::query()->count();

        $shipped = $fulfilment->ship(['tracking_number' => 'NONVARIANT']);

        expect((string) $shipped->state)->toBe('shipped')
            ->and($item->fresh()->meta['committed'])->toBe(4)
            ->and($item->fresh()->meta['on_hand'])->toBe(20)
            ->and(StockMovement::query()->count())->toBe($movements)
            ->and($shipped->trackings()->pluck('tracking_number')->all())->toBe(['NONVARIANT']);
    } finally {
        Relation::morphMap($map, false);
    }
});

test('N05 native shipment retains null orderLine and purchasable behavior without physical movement', function (string $path) {
    [$fulfilment, , $physical] = stockSerializationGraph($this->stockSerializationLocation);
    $fulfilment->load('lines.orderLine.purchasable', 'order');
    $line = $fulfilment->getRelation('lines')->first();
    if ($path === 'orderLine') {
        $line->setRelation('orderLine', null);
    } else {
        $line->getRelation('orderLine')->setRelation('purchasable', null);
    }
    $stock = $physical->fresh()->stock_on_hand;
    $movements = StockMovement::where('product_variant_id', $physical->id)->count();

    $shipped = app(ShipFulfilment::class)->execute($fulfilment, ['tracking_number' => 'NULL-PATH'], false);

    expect((string) $shipped->state)->toBe('shipped')
        ->and($shipped->trackings()->pluck('tracking_number')->all())->toBe(['NULL-PATH'])
        ->and($physical->fresh()->stock_on_hand)->toBe($stock)
        ->and(StockMovement::where('product_variant_id', $physical->id)->count())->toBe($movements);
})->with(['orderLine', 'purchasable']);

test('N05 null consumed order retains native type error and database rollback', function () {
    [$fulfilment, , $physical] = stockSerializationGraph($this->stockSerializationLocation);
    $fulfilment->setRelation('order', null);
    $attributes = $fulfilment->fresh()->getAttributes();
    $stock = $physical->fresh()->getAttributes();
    $movements = StockMovement::where('product_variant_id', $physical->id)->count();

    expect(fn () => app(ShipFulfilment::class)->execute($fulfilment, ['tracking_number' => 'NULL-ORDER'], false))
        ->toThrow(TypeError::class);

    expect($fulfilment->fresh()->getAttributes())->toBe($attributes)
        ->and($physical->fresh()->getAttributes())->toBe($stock)
        ->and($fulfilment->trackings()->count())->toBe(0)
        ->and(StockMovement::where('product_variant_id', $physical->id)->count())->toBe($movements);
});

test('N08 actual root locks and stock effects share the action transaction connection', function () {
    [$fulfilment, , $physical] = stockSerializationGraph($this->stockSerializationLocation);
    $connection = $physical->getConnection();
    $level = $connection->transactionLevel();
    $rootTable = $physical->getTable();
    $movementTable = (new StockMovement)->getTable();
    $levelTable = (new StockLevel)->getTable();
    $observed = [];
    $connection->listen(function (QueryExecuted $query) use (&$observed, $rootTable, $movementTable, $levelTable) {
        $sql = strtolower($query->sql);
        $rootLock = str_contains($query->sql, $rootTable) && str_contains($sql, 'for update');
        $stockEffect = (str_contains($query->sql, $movementTable) || str_contains($query->sql, $levelTable))
            && (str_starts_with($sql, 'insert') || str_starts_with($sql, 'update'));
        if ($rootLock || $stockEffect) {
            $observed[] = [$rootLock ? 'lock' : 'effect', $query->connection, $query->connection->transactionLevel()];
        }
    });

    $fulfilment->ship();

    expect(array_column($observed, 0))->toContain('lock', 'effect');
    foreach ($observed as [, $actual, $transactionLevel]) {
        expect($actual)->toBe($connection)
            ->and($transactionLevel)->toBeGreaterThan($level);
    }
    expect($connection->transactionLevel())->toBe($level);
});

test('N09 ordinary native shipment emits its real state event and activity', function () {
    [$fulfilment, $order] = stockSerializationGraph($this->stockSerializationLocation);
    $events = [];
    Event::listen(FulfilmentStatusUpdated::class, function (FulfilmentStatusUpdated $event) use (&$events) {
        $events[] = $event;
    });
    activity()->enableLogging();

    try {
        $fulfilment->ship(['tracking_number' => 'ORDINARY-EFFECTS']);

        $matchingEvents = array_filter($events, fn (FulfilmentStatusUpdated $event) => $event->fulfilment->is($fulfilment)
            && $event->previousStatus->category() === FulfilmentStateCategory::Outstanding
            && $event->newStatus->category() === FulfilmentStateCategory::Fulfilled);
        $activities = Activity::query()->get()->filter(fn (Activity $activity) => $activity->event === 'fulfilment-update'
            && $activity->subject !== null && $activity->subject->is($order)
            && $activity->properties->get('fulfilment_id') === $fulfilment->id
            && $activity->properties->get('from') === 'pending'
            && $activity->properties->get('to') === 'shipped');

        expect($matchingEvents)->not->toBeEmpty()
            ->and($activities)->not->toBeEmpty();
    } finally {
        activity()->disableLogging();
    }
});

test('N02 warm native ship uses persisted stock and refreshes loaded fulfilment relations', function () {
    [$fulfilment, , $physical] = stockSerializationGraph($this->stockSerializationLocation);
    $fulfilment->load('lines.orderLine.purchasable', 'order');
    $oldLines = $fulfilment->getRelation('lines');
    $loaded = $oldLines->first()->getRelation('orderLine')->getRelation('purchasable');
    $loaded->forceFill(['stock_on_hand' => 999, 'stock_committed' => 888, 'stock_available' => 111]);

    $shipped = $fulfilment->ship(['tracking_number' => 'WARM-REFRESH']);

    expect($shipped)->toBe($fulfilment)
        ->and($shipped->getRelation('lines'))->not->toBe($oldLines)
        ->and((string) $shipped->state)->toBe('shipped')
        ->and($physical->fresh()->stock_on_hand)->toBe(7)
        ->and($physical->fresh()->stock_committed)->toBe(0)
        ->and($physical->fresh()->stock_available)->toBe(7);
});

test('N04 native action locks and consumes loaded identities rather than unused foreign keys', function () {
    [$fulfilment, , $unusedPhysical, $unusedCommitment] = stockSerializationGraph($this->stockSerializationLocation);
    [, $consumedOrder, $loadedPhysical, $currentCommitment] = stockSerializationGraph($this->stockSerializationLocation);
    $fulfilment->load('lines.orderLine.purchasable');
    $fulfilment->getRelation('lines')->first()->getRelation('orderLine')->setRelation('purchasable', $loadedPhysical);
    $fulfilment->setRelation('order', $consumedOrder);
    $connection = $fulfilment->getConnection();
    $table = $loadedPhysical->getTable();
    $locks = [];
    $connection->listen(function (QueryExecuted $query) use (&$locks, $table) {
        if (str_contains($query->sql, $table) && str_contains(strtolower($query->sql), 'for update')) {
            $locks[] = array_map('strval', $query->bindings);
        }
    });

    $shipped = $fulfilment->ship();

    $expected = array_map(fn ($key) => [(string) $key], stockSerializationSortedKeys($loadedPhysical, $currentCommitment));
    expect(array_slice($locks, 0, count($expected)))->toBe($expected)
        ->and((string) $shipped->state)->toBe('shipped')
        ->and($loadedPhysical->fresh()->stock_on_hand)->toBe(7)
        ->and($unusedPhysical->fresh()->stock_on_hand)->toBe(10)
        ->and($unusedCommitment->fresh()->stock_on_hand)->toBe(10)
        ->and((int) StockMovement::where('product_variant_id', $unusedPhysical->id)
            ->where('type', StockMovementType::Shipped)->sum('quantity'))->toBe(0);
});

test('N10 genuine discovery query callback failure propagates before validation without erasing callback effects', function () {
    [$fulfilment, , $physical] = stockSerializationGraph($this->stockSerializationLocation);
    $connection = $fulfilment->getConnection();
    $level = $connection->transactionLevel();
    $attributes = $fulfilment->getAttributes();
    $stock = $physical->fresh()->getAttributes();
    $table = (new FulfilmentLine)->getTable();
    $callbackTouched = false;
    $connection->beforeExecuting(function (string $sql) use ($table, &$callbackTouched) {
        if (! $callbackTouched && str_contains($sql, $table) && str_starts_with(strtolower($sql), 'select')) {
            $callbackTouched = true;
            throw new RuntimeException('stock-serialization-discovery-callback');
        }
    });

    expect(fn () => app(ShipFulfilment::class)->execute($fulfilment, ['not-an-entry']))
        ->toThrow(RuntimeException::class, 'stock-serialization-discovery-callback');

    expect($callbackTouched)->toBeTrue()
        ->and($connection->transactionLevel())->toBe($level)
        ->and($fulfilment->fresh()->getAttributes())->toBe($attributes)
        ->and($physical->fresh()->getAttributes())->toBe($stock)
        ->and($fulfilment->trackings()->count())->toBe(0);
});

test('N09 native state event carries the actual requested notification intent', function (bool $notify) {
    [$fulfilment] = stockSerializationGraph($this->stockSerializationLocation);
    $events = [];
    Event::listen(FulfilmentStatusUpdated::class, function (FulfilmentStatusUpdated $event) use (&$events) {
        $events[] = $event;
    });

    $returned = app(ShipFulfilment::class)->execute($fulfilment, ['tracking_number' => 'NOTIFY-INTENT'], $notify);

    $matching = array_filter($events, fn (FulfilmentStatusUpdated $event) => $event->fulfilment->is($fulfilment)
        && $event->newStatus->category() === FulfilmentStateCategory::Fulfilled);
    expect($matching)->not->toBeEmpty()
        ->and($returned)->toBe($fulfilment)
        ->and($returned->trackings()->pluck('tracking_number')->all())->toBe(['NOTIFY-INTENT']);
    foreach ($matching as $event) {
        expect($event->notify)->toBe($notify);
    }
})->with([true, false]);

test('N09 native shipment constructs and dispatches only eligible requested fulfilment notifications', function (bool $notify, NotificationScope $scope, string $trigger, bool $expected) {
    [$fulfilment, $order, $physical] = stockSerializationGraph($this->stockSerializationLocation);
    $manifest = app(OrderNotificationManifest::class);
    $key = 'stock-serialization-shipment-probe';
    expect($manifest->get($key))->toBeNull();
    $baselineFulfilment = $manifest->triggeredBy('shipped', NotificationScope::Fulfilment);
    $baselineOrder = $manifest->triggeredBy('shipped', NotificationScope::Order);
    $originalDispatcher = app(Dispatcher::class);
    $originalConstructed = StockSerializationShipmentNotice::$constructed;
    // Observe the admitted send boundary; this does not exercise notification delivery.
    $dispatcher = new class
    {
        public array $sent = [];

        public function send($notifiable, $notification): void
        {
            $this->sent[] = [$notifiable, $notification];
        }
    };

    try {
        StockSerializationShipmentNotice::$constructed = [];
        app()->instance(Dispatcher::class, $dispatcher);
        $manifest->register(
            $key,
            StockSerializationShipmentNotice::class,
            on: [$trigger],
            manual: false,
            scope: $scope,
        );

        $returned = app(ShipFulfilment::class)->execute($fulfilment, ['tracking_number' => 'NOTIFY-DISPATCH'], $notify);
        $eligible = app(FulfilmentStateConfig::class)->notificationsFor($returned->state);
        $sent = array_values(array_filter($dispatcher->sent, fn (array $entry) => $entry[1] instanceof StockSerializationShipmentNotice));
        $isEligible = $scope === NotificationScope::Fulfilment && $trigger === 'shipped';

        expect(in_array(StockSerializationShipmentNotice::class, $eligible, true))->toBe($isEligible)
            ->and(StockSerializationShipmentNotice::$constructed)->toHaveCount($expected ? 1 : 0)
            ->and($sent)->toHaveCount($expected ? 1 : 0)
            ->and($returned)->toBe($fulfilment)
            ->and((string) $returned->state)->toBe('shipped')
            ->and($returned->shipped_at)->not->toBeNull()
            ->and($returned->trackings()->pluck('tracking_number')->all())->toBe(['NOTIFY-DISPATCH'])
            ->and($physical->fresh()->stock_on_hand)->toBe(7)
            ->and((int) StockMovement::where('product_variant_id', $physical->id)
                ->where('type', StockMovementType::Shipped)->sum('quantity'))->toBe(-3);

        if ($expected) {
            expect(StockSerializationShipmentNotice::$constructed[0])->toBe($fulfilment)
                ->and($sent[0][0])->toBeInstanceOf(Order::class)
                ->and($sent[0][0]->is($order))->toBeTrue()
                ->and($sent[0][1]->fulfilment)->toBe($fulfilment);
        }
    } finally {
        $manifest->forget($key);
        app()->instance(Dispatcher::class, $originalDispatcher);
        StockSerializationShipmentNotice::$constructed = $originalConstructed;
    }

    expect($manifest->triggeredBy('shipped', NotificationScope::Fulfilment))->toBe($baselineFulfilment)
        ->and($manifest->triggeredBy('shipped', NotificationScope::Order))->toBe($baselineOrder)
        ->and($manifest->get($key))->toBeNull();
})->with([
    'eligible requested' => [true, NotificationScope::Fulfilment, 'shipped', true],
    'eligible suppressed' => [false, NotificationScope::Fulfilment, 'shipped', false],
    'order scope excluded' => [true, NotificationScope::Order, 'shipped', false],
    'unmatched state excluded' => [true, NotificationScope::Fulfilment, 'stock-serialization-unmatched-state', false],
]);

test('N05 native level constraints retain null key and missing root rejection with rollback', function (string $path) {
    [$fulfilment, , $physical, $commitment] = stockSerializationGraph($this->stockSerializationLocation);
    $fulfilment->load('lines.orderLine.purchasable', 'order');
    $orderLine = $fulfilment->getRelation('lines')->first()->getRelation('orderLine');
    $selected = new ProductVariant;
    if ($path === 'missing root') {
        $selected = clone $physical;
        $selected->setAttribute($selected->getKeyName(), max($physical->id, $commitment->id) + 10000);
        expect(ProductVariant::query()->whereKey($selected->getKey())->exists())->toBeFalse();
    }
    $orderLine->setRelation('purchasable', $selected);
    $attributes = $fulfilment->getAttributes();
    $stock = $physical->fresh()->getAttributes();
    $movementCount = StockMovement::query()->count();
    $levelCount = StockLevel::query()->count();
    $connection = $fulfilment->getConnection();
    $level = $connection->transactionLevel();

    $keys = app(StockSerializationInspectableShip::class)->discoverStockVariantIds($fulfilment);
    $expected = $path === 'missing root'
        ? stockSerializationSortedKeys($physical, $commitment, $selected)
        : stockSerializationSortedKeys($physical, $commitment);
    expect($keys)->toBe($expected);

    // The native level schema rejects NULL or absent variant keys; no driver message is assumed.
    expect(fn () => app(ShipFulfilment::class)->execute($fulfilment, ['tracking_number' => 'INVALID-ROOT'], false))
        ->toThrow(QueryException::class);

    expect($fulfilment->fresh()->getAttributes())->toBe($attributes)
        ->and($physical->fresh()->getAttributes())->toBe($stock)
        ->and($fulfilment->trackings()->count())->toBe(0)
        ->and(StockMovement::query()->count())->toBe($movementCount)
        ->and(StockLevel::query()->count())->toBe($levelCount)
        ->and($connection->transactionLevel())->toBe($level);
})->with(['null key', 'missing root']);

test('N03 partial native shipment retains stock tracking and state effects', function (string $loaded) {
    [$fulfilment, , $physical] = stockSerializationGraph($this->stockSerializationLocation);
    $fulfilment->load($loaded);

    $shipped = $fulfilment->ship(['tracking_number' => 'PARTIAL-GRAPH']);

    expect((string) $shipped->state)->toBe('shipped')
        ->and($shipped->shipped_at)->not->toBeNull()
        ->and($physical->fresh()->stock_on_hand)->toBe(7)
        ->and($shipped->trackings()->pluck('tracking_number')->all())->toBe(['PARTIAL-GRAPH'])
        ->and((int) StockMovement::where('product_variant_id', $physical->id)
            ->where('type', StockMovementType::Shipped)->sum('quantity'))->toBe(-3);
})->with(['lines', 'lines.orderLine', 'lines.orderLine.purchasable', 'order']);

test('N05 null lines retain the original tracking validation failure without new discovery rejection', function () {
    [$fulfilment, , $physical] = stockSerializationGraph($this->stockSerializationLocation);
    $fulfilment->setRelation('lines', null);
    $attributes = $fulfilment->getAttributes();
    $stock = $physical->fresh()->getAttributes();
    $movements = StockMovement::query()->count();

    expect(fn () => app(ShipFulfilment::class)->execute($fulfilment, ['not-an-entry']))
        ->toThrow(TypeError::class);

    expect($fulfilment->getRelation('lines'))->toBeNull()
        ->and($fulfilment->fresh()->getAttributes())->toBe($attributes)
        ->and($physical->fresh()->getAttributes())->toBe($stock)
        ->and(StockMovement::query()->count())->toBe($movements)
        ->and($fulfilment->trackings()->count())->toBe(0);
});
