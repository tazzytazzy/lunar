<?php

use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Lunar\Core\Actions\Orders\ResolvePaymentStatus;
use Lunar\Core\Contracts\Actions\Orders\FinalizesOrderCapture;
use Lunar\Core\Contracts\Actions\Orders\FinalizesOrderPlacement;
use Lunar\Core\Contracts\Actions\Orders\FinalizesOrderRefund;
use Lunar\Core\Contracts\Actions\Orders\ResolvesPaymentStatus;
use Lunar\Core\DataObjects\FinalizeOrderCaptureRequest;
use Lunar\Core\DataObjects\FinalizeOrderPlacementRequest;
use Lunar\Core\DataObjects\FinalizeOrderRefundRequest;
use Lunar\Core\DataObjects\PaymentRefund;
use Lunar\Core\DataObjects\RefundRequest;
use Lunar\Core\Events\Orders\OrderPlaced;
use Lunar\Core\Events\Orders\OrderRefunded;
use Lunar\Core\Exceptions\OrderActionException;
use Lunar\Core\Facades\Payments;
use Lunar\Core\Models\Currency;
use Lunar\Core\Models\Language;
use Lunar\Core\Models\Order;
use Lunar\Core\Models\OrderLine;
use Lunar\Core\Models\RefundLine;
use Lunar\Core\Models\Transaction;
use Lunar\Core\Support\OrderFinalizationFingerprint as Fingerprint;
use Lunar\Tests\Core\TestCase;

// Mandatory native P1-P8 source deliverables. This suite is UNRUN in the
// source-only lane; guarded hosted P1-P9 and installed-driver proof are separate.
uses(TestCase::class, DatabaseTruncation::class);

beforeEach(function () {
    Language::factory()->create(['default' => true, 'code' => 'en']);
    Currency::factory()->create(['default' => true, 'code' => 'USD', 'decimal_places' => 2]);
    $this->refundRealEvents = Event::getFacadeRoot();
    Event::fake([OrderPlaced::class, OrderRefunded::class]);
    Payments::shouldReceive('driver')->never();
});

function nativeRefundEconomics(int $gross = 500, int $lineDiscount = 50, int $orderDiscount = 30, int $condition = 20, int $net = 400, int $tax = 40, int $total = 440): array
{
    return [
        'gross_basis_minor' => $gross, 'line_discount_minor' => $lineDiscount,
        'allocated_order_discount_minor' => $orderDiscount, 'condition_deduction_minor' => $condition,
        'net_minor' => $net, 'tax_minor' => $tax, 'total_minor' => $total,
    ];
}

function nativeRefundFixture(): array
{
    $order = Order::factory()->create(['total' => 1000, 'currency_code' => 'USD']);
    $lines = [];
    foreach (['A', 'B'] as $label) {
        $lines[$label] = OrderLine::factory()->for($order)->create([
            'quantity' => 1, 'sub_total' => 500, 'discount_total' => 100,
            'tax_total' => 40, 'total' => 440, 'refunded_quantity' => 0,
        ]);
    }
    $shipping = OrderLine::factory()->for($order)->create([
        'type' => 'shipping', 'quantity' => 1, 'sub_total' => 120,
        'discount_total' => 0, 'tax_total' => 0, 'total' => 120, 'refunded_quantity' => 0,
    ]);
    $capture = new FinalizeOrderCaptureRequest(
        Fingerprint::CONTRACT_VERSION, $order->public_id, Fingerprint::CAPTURE_TRANSITION,
        'payment:original', 'truelost_commerce', (string) Str::ulid(), 1000, 'USD', str_repeat('a', 64),
    );
    $placement = app(FinalizesOrderPlacement::class)->execute(new FinalizeOrderPlacementRequest(
        Fingerprint::CONTRACT_VERSION, $order->public_id, Fingerprint::PLACEMENT_TRANSITION,
        'checkout:original', str_repeat('b', 64), 1000, 'USD', $capture, null,
    ));

    return compact('order', 'lines', 'shipping', 'capture', 'placement');
}

function nativeRefundLine(array $fixture, string $label = 'A', bool $half = false, int $start = 0, int $delta = 1): array
{
    $line = $fixture['lines'][$label];
    $economics = $half ? nativeRefundEconomics(250, 25, 15, 10, 200, 20, 220) : nativeRefundEconomics();

    return [
        'original_order_line_sid' => $line->public_id,
        'original_allocation_identity' => $line->public_id,
        'quantity' => 1, 'economics' => $economics, 'new_unit_delta' => $delta,
        'units' => [[
            'unit_key' => 'original:'.$line->public_id.':1',
            'original_order_sid' => $fixture['order']->public_id,
            'original_order_line_sid' => $line->public_id,
            'original_allocation_identity' => $line->public_id,
            'ordinal' => 1, 'cardinality' => 1, 'economics' => nativeRefundEconomics(),
            'slices' => [[
                'original_allocation_identity' => $line->public_id,
                'offset_start_minor' => $start, 'offset_end_minor' => $start + ($half ? 200 : 400),
                'economics' => $economics,
            ]],
        ]],
    ];
}

function nativeRefundShipping(array $fixture, int $start = 0, int $amount = 60): array
{
    return [
        'type' => 'shipping', 'original_allocation_identity' => $fixture['shipping']->public_id,
        'original_order_sid' => $fixture['order']->public_id,
        'original_order_line_sid' => $fixture['shipping']->public_id, 'service_period_identity' => null,
        'original_amount_minor' => 120, 'offset_start_minor' => $start,
        'offset_end_minor' => $start + $amount, 'amount_minor' => $amount,
    ];
}

function nativeRefundRequest(array $fixture, array $lines, array $nonLines = [], array $overrides = []): FinalizeOrderRefundRequest
{
    $amount = array_sum(array_column(array_column($lines, 'economics'), 'total_minor')) + array_sum(array_column($nonLines, 'amount_minor'));
    $fields = [
        'contract_version' => Fingerprint::CONTRACT_VERSION,
        'lunar_order_sid' => $fixture['order']->public_id, 'transition_kind' => Fingerprint::REFUND_TRANSITION,
        'caller_finalization_identity' => 'operation:refund',
        'capture_transaction_identity' => $fixture['placement']->transaction_identity,
        'original_capture' => $fixture['capture'], 'compatibility_driver' => 'truelost_commerce',
        'compatibility_reference' => $fixture['capture']->compatibility_reference,
        'amount_minor' => $amount, 'currency' => 'USD', 'source_state_digest_sha256' => str_repeat('c', 64),
        'allocation_digest_sha256' => Fingerprint::refundAllocation($lines, $nonLines),
        'lines' => $lines, 'non_line_amounts' => $nonLines, 'notify' => false,
    ];

    return new FinalizeOrderRefundRequest(...array_replace($fields, $overrides));
}

function nativeRefundSnapshot(array $fixture): array
{
    $connection = $fixture['order']->getConnection();
    $orderId = $fixture['order']->getKey();
    $lineIds = $fixture['order']->lines()->pluck('id')->all();

    return [
        'order' => (array) $connection->table((new Order)->getTable())->where('id', $orderId)->first(),
        'transactions' => $connection->table((new Transaction)->getTable())->where('order_id', $orderId)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        'lines' => $connection->table((new OrderLine)->getTable())->where('order_id', $orderId)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        'refund_lines' => $connection->table((new RefundLine)->getTable())->whereIn('order_line_id', $lineIds)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
    ];
}

it('P1 projects mixed exact economics and non-line remainder without provider dispatch', function () {
    $fixture = nativeRefundFixture();
    $captureBefore = $fixture['order']->captures()->first()->getRawOriginal();
    $placementBefore = array_filter($fixture['order']->fresh()->getRawOriginal(), fn ($key) => str_starts_with($key, 'placement_'), ARRAY_FILTER_USE_KEY);
    $request = nativeRefundRequest($fixture, [nativeRefundLine($fixture)], [nativeRefundShipping($fixture)]);
    $first = app(FinalizesOrderRefund::class)->execute($request);
    $transaction = Transaction::where('public_id', $first->transaction_identity)->firstOrFail();

    expect($first->transaction_created)->toBeTrue()->and($first->transaction_replayed)->toBeFalse()
        ->and($first->payment_status)->toBe(\Lunar\Core\States\Order\Payment\PartiallyRefunded::$name)
        ->and((bool) $transaction->success)->toBeTrue()->and($transaction->type)->toBe('refund')
        ->and($transaction->status)->toBe('succeeded')->and($transaction->amount)->toBe(500)
        ->and($transaction->parent_transaction_id)->toBe($fixture['order']->captures()->first()->id)
        ->and($transaction->refundLines()->first()->quantity)->toBe(1)
        ->and($transaction->refundLines()->first()->amount)->toBe(440)
        ->and($transaction->meta['order_refund_finalization']['request'])->toBe(Fingerprint::refundRequest($request))
        ->and($fixture['lines']['A']->fresh()->refunded_quantity)->toBe(1)
        ->and($fixture['order']->captures()->first()->getRawOriginal())->toBe($captureBefore)
        ->and(array_filter($fixture['order']->fresh()->getRawOriginal(), fn ($key) => str_starts_with($key, 'placement_'), ARRAY_FILTER_USE_KEY))->toBe($placementBefore);

    $remainder = nativeRefundRequest($fixture, [], [nativeRefundShipping($fixture, 60)], ['caller_finalization_identity' => 'operation:shipping-remainder']);
    $second = app(FinalizesOrderRefund::class)->execute($remainder);
    expect(Transaction::where('public_id', $second->transaction_identity)->firstOrFail()->refundLines()->count())->toBe(0)
        ->and($fixture['shipping']->fresh()->refunded_quantity)->toBe(0);
    Event::assertDispatchedTimes(OrderRefunded::class, 2);
});

it('P1 projects complete original consideration to refunded status', function () {
    $fixture = nativeRefundFixture();
    $result = app(FinalizesOrderRefund::class)->execute(nativeRefundRequest($fixture,
        [nativeRefundLine($fixture, 'A'), nativeRefundLine($fixture, 'B')], [nativeRefundShipping($fixture, 0, 120)],
    ));
    expect($result->payment_status)->toBe('refunded')
        ->and($fixture['order']->refunds()->sum('amount'))->toBe(1000)
        ->and($fixture['order']->refunds()->first()->refundLines()->count())->toBe(2);
});

it('P1 accepts each closed non-line kind with exact nullable correlation', function (string $type) {
    $fixture = nativeRefundFixture();
    $record = nativeRefundShipping($fixture);
    $record['type'] = $type;
    $record['original_allocation_identity'] = (string) Str::ulid();
    $record['original_order_line_sid'] = null;
    $record['service_period_identity'] = $type === 'subscription_service_period' ? (string) Str::ulid() : null;
    $result = app(FinalizesOrderRefund::class)->execute(nativeRefundRequest($fixture, [], [$record]));
    expect($result->transaction_created)->toBeTrue()->and($fixture['order']->refunds()->first()->refundLines()->count())->toBe(0);
})->with(['shipping', 'packaging_fee', 'return_postage', 'subscription_service_period', 'approved_adjustment']);

it('P2 rejects weak scalar coercion before projection', function (string $field, mixed $value) {
    $fixture = nativeRefundFixture();
    $before = nativeRefundSnapshot($fixture);
    expect(fn () => nativeRefundRequest($fixture, [nativeRefundLine($fixture)], [], [$field => $value]))->toThrow(OrderActionException::class)
        ->and(nativeRefundSnapshot($fixture))->toBe($before);
    Event::assertNotDispatched(OrderRefunded::class);
})->with([
    ['amount_minor', '440'], ['amount_minor', 440.0], ['amount_minor', true],
    ['notify', 1], ['notify', 'false'], ['currency', null], ['lines', null],
]);

it('P2 denies invalid authority scalars with zero effects', function (array $overrides) {
    $fixture = nativeRefundFixture();
    $before = nativeRefundSnapshot($fixture);
    $request = nativeRefundRequest($fixture, [nativeRefundLine($fixture)], [], $overrides);
    expect(fn () => app(FinalizesOrderRefund::class)->execute($request))->toThrow(OrderActionException::class)
        ->and(nativeRefundSnapshot($fixture))->toBe($before);
    Event::assertNotDispatched(OrderRefunded::class);
})->with([
    [['contract_version' => 'v2']], [['transition_kind' => 'order_capture']],
    [['caller_finalization_identity' => '']], [['caller_finalization_identity' => str_repeat('x', 129)]],
    [['caller_finalization_identity' => "control\n"]], [['caller_finalization_identity' => "\x80"]],
    [['lunar_order_sid' => str_repeat('a', 26)]], [['capture_transaction_identity' => 'missing']],
    [['compatibility_driver' => 'foreign']], [['compatibility_reference' => 'foreign']],
    [['amount_minor' => 0]], [['amount_minor' => -1]], [['amount_minor' => 441]],
    [['currency' => 'CAD']], [['source_state_digest_sha256' => str_repeat('A', 64)]],
    [['allocation_digest_sha256' => str_repeat('d', 64)]],
]);

it('P2 rejects malformed closed allocation and overflow before writes', function (Closure $mutate) {
    $fixture = nativeRefundFixture();
    $before = nativeRefundSnapshot($fixture);
    $lines = [nativeRefundLine($fixture)];
    $nonLines = [nativeRefundShipping($fixture)];
    $mutate($lines, $nonLines);
    expect(fn () => nativeRefundRequest($fixture, $lines, $nonLines))->toThrow(OrderActionException::class)
        ->and(nativeRefundSnapshot($fixture))->toBe($before);
})->with([
    'unknown key' => [function (&$lines, &$nonLines) { $lines[0]['unknown'] = 1; }],
    'missing coordinate' => [function (&$lines, &$nonLines) { unset($nonLines[0]['service_period_identity']); }],
    'numeric string' => [function (&$lines, &$nonLines) { $lines[0]['economics']['tax_minor'] = '40'; }],
    'float quantity' => [function (&$lines, &$nonLines) { $lines[0]['quantity'] = 1.0; }],
    'bool offset' => [function (&$lines, &$nonLines) { $lines[0]['units'][0]['slices'][0]['offset_start_minor'] = false; }],
    'negative net' => [function (&$lines, &$nonLines) { $lines[0]['economics']['line_discount_minor'] = 501; }],
    'wrong total' => [function (&$lines, &$nonLines) { $lines[0]['economics']['total_minor'] = 441; }],
    'duplicate line' => [function (&$lines, &$nonLines) { $lines[] = $lines[0]; }],
    'duplicate unit' => [function (&$lines, &$nonLines) { $lines[0]['units'][] = $lines[0]['units'][0]; $lines[0]['quantity'] = 2; }],
    'duplicate slice' => [function (&$lines, &$nonLines) { $lines[0]['units'][0]['slices'][] = $lines[0]['units'][0]['slices'][0]; }],
    'bad ordinal' => [function (&$lines, &$nonLines) { $lines[0]['units'][0]['ordinal'] = 2; }],
    'foreign allocation' => [function (&$lines, &$nonLines) { $lines[0]['units'][0]['original_allocation_identity'] = (string) Str::ulid(); }],
    'illegal non-line' => [function (&$lines, &$nonLines) { $nonLines[0]['type'] = 'replacement_difference'; }],
    'empty nullable SID' => [function (&$lines, &$nonLines) { $nonLines[0]['service_period_identity'] = ''; }],
    'overflow' => [function (&$lines, &$nonLines) { $lines[0]['economics'] = nativeRefundEconomics(PHP_INT_MAX, 0, 0, 0, PHP_INT_MAX, 1, PHP_INT_MAX); }],
]);

it('P2 denies foreign parent, line and unit plus native parent corruption', function (string $case) {
    $fixture = nativeRefundFixture();
    $foreign = nativeRefundFixture();
    $lines = [nativeRefundLine($fixture)];
    $overrides = [];
    $parent = $fixture['order']->captures()->first();
    switch ($case) {
        case 'parent': $overrides['capture_transaction_identity'] = $foreign['placement']->transaction_identity; break;
        case 'line': $lines = [nativeRefundLine($foreign)]; break;
        case 'unit': $lines[0]['units'][0]['original_order_sid'] = $foreign['order']->public_id; break;
        case 'cardinality': $lines[0]['units'][0]['cardinality'] = 2; break;
        case 'unplaced': $fixture['order']->forceFill(['placed_at' => null])->saveQuietly(); break;
        case 'success': $parent->forceFill(['success' => false])->saveQuietly(); break;
        case 'type': $parent->forceFill(['type' => 'intent'])->saveQuietly(); break;
        case 'status': $parent->forceFill(['status' => 'failed'])->saveQuietly(); break;
        case 'fingerprint': $parent->forceFill(['finalization_fingerprint_sha256' => str_repeat('f', 64)])->saveQuietly(); break;
        case 'capture scalar':
            $fields = get_object_vars($fixture['capture']);
            $fields['caller_finalization_identity'] = 'other:original';
            $overrides['original_capture'] = new FinalizeOrderCaptureRequest(...$fields);
            break;
    }
    $before = nativeRefundSnapshot($fixture);
    $request = nativeRefundRequest($fixture, $lines, [], $overrides);
    expect(fn () => app(FinalizesOrderRefund::class)->execute($request))->toThrow(OrderActionException::class)
        ->and(nativeRefundSnapshot($fixture))->toBe($before);
})->with(['parent', 'line', 'unit', 'cardinality', 'unplaced', 'success', 'type', 'status', 'fingerprint', 'capture scalar']);

it('P2 canonicalizes valid record permutations and keeps notification intent immutable', function () {
    $fixture = nativeRefundFixture();
    $lines = [nativeRefundLine($fixture, 'A'), nativeRefundLine($fixture, 'B')];
    $first = nativeRefundRequest($fixture, $lines, [nativeRefundShipping($fixture)]);
    $permuted = nativeRefundRequest($fixture, array_reverse($lines), [array_reverse(nativeRefundShipping($fixture), true)]);
    expect(Fingerprint::refund($first))->toBe(Fingerprint::refund($permuted))
        ->and(Fingerprint::refund($first))->not->toBe(Fingerprint::refund(nativeRefundRequest($fixture, $lines, [nativeRefundShipping($fixture)], ['notify' => true])));
    $created = app(FinalizesOrderRefund::class)->execute($first);
    expect(app(FinalizesOrderRefund::class)->execute($permuted)->transaction_identity)->toBe($created->transaction_identity);
});

function nativeRefundReverseProof(array $record): array
{
    $reversed = array_reverse($record, ! array_is_list($record));
    foreach ($reversed as $key => $value) {
        if (is_array($value)) {
            $reversed[$key] = nativeRefundReverseProof($value);
        }
    }

    return $reversed;
}

/** Reference framing of explicitly ordered oracle records, without candidate sorting/normalization. */
function nativeRefundOracleFrame(mixed $value): string
{
    if ($value === null) { return 'n0:'; }
    if (is_bool($value)) { return $value ? 'b1:1' : 'b1:0'; }
    if (is_int($value)) { return 'i'.strlen((string) $value).':'.$value; }
    if (is_string($value)) { return 's'.strlen($value).':'.$value; }
    if (! is_array($value)) { throw new RuntimeException('Invalid reference frame input.'); }
    $list = array_is_list($value);
    $body = count($value).':';
    foreach ($value as $key => $field) {
        if (! $list) { $body .= nativeRefundOracleFrame($key); }
        $body .= nativeRefundOracleFrame($field);
    }

    return ($list ? 'l' : 'r').strlen($body).':'.$body;
}

it('P2 preserves legal multi-unit multi-slice and multiple non-line permutations against independent canonical oracles', function () {
    $order = Order::factory()->create(['public_id' => '01J00000000000000000000000', 'total' => 1000, 'currency_code' => 'USD']);
    $lines = [];
    foreach (['A' => ['01J00000000000000000000010', 2], 'B' => ['01J00000000000000000000020', 1]] as $label => [$sid, $quantity]) {
        $lines[$label] = OrderLine::factory()->for($order)->create([
            'public_id' => $sid, 'quantity' => $quantity, 'sub_total' => 500,
            'discount_total' => 100, 'tax_total' => 40, 'total' => 440, 'refunded_quantity' => 0,
        ]);
    }
    $shipping = OrderLine::factory()->for($order)->create([
        'public_id' => '01J00000000000000000000030', 'type' => 'shipping', 'quantity' => 1,
        'sub_total' => 120, 'discount_total' => 0, 'tax_total' => 0, 'total' => 120, 'refunded_quantity' => 0,
    ]);
    $capture = new FinalizeOrderCaptureRequest(
        'tc-lunar-semantic-v1', $order->public_id, 'order_capture', 'payment:original',
        'truelost_commerce', '01J00000000000000000000001', 1000, 'USD', str_repeat('a', 64),
    );
    $placement = app(FinalizesOrderPlacement::class)->execute(new FinalizeOrderPlacementRequest(
        'tc-lunar-semantic-v1', $order->public_id, 'order_placement', 'checkout:original',
        str_repeat('b', 64), 1000, 'USD', $capture, null,
    ));
    $fixture = compact('order', 'lines', 'shipping', 'capture', 'placement');
    $units = [];
    foreach ([1, 2] as $ordinal) {
        $units[] = [
            'unit_key' => 'original:01J00000000000000000000010:'.$ordinal,
            'original_order_sid' => $order->public_id,
            'original_order_line_sid' => $lines['A']->public_id,
            'original_allocation_identity' => $lines['A']->public_id,
            'ordinal' => $ordinal, 'cardinality' => 2,
            'economics' => nativeRefundEconomics(250, 20, 20, 10, 200, 20, 220),
            'slices' => [
                ['original_allocation_identity' => $lines['A']->public_id, 'offset_start_minor' => 0,
                    'offset_end_minor' => 100, 'economics' => nativeRefundEconomics(125, 10, 10, 5, 100, 10, 110)],
                ['original_allocation_identity' => $lines['A']->public_id, 'offset_start_minor' => 100,
                    'offset_end_minor' => 200, 'economics' => nativeRefundEconomics(125, 10, 10, 5, 100, 10, 110)],
            ],
        ];
    }
    // These records are explicitly in canonical type/SID/unit-key/offset order.
    $canonicalLines = [
        ['original_order_line_sid' => $lines['A']->public_id, 'original_allocation_identity' => $lines['A']->public_id,
            'quantity' => 2, 'economics' => nativeRefundEconomics(500, 40, 40, 20, 400, 40, 440),
            'new_unit_delta' => 2, 'units' => $units],
        nativeRefundLine($fixture, 'B'),
    ];
    $canonicalNonLines = [];
    foreach (['packaging_fee' => '01J00000000000000000000031', 'shipping' => $shipping->public_id] as $type => $allocationSid) {
        $canonicalNonLines[] = [
            'type' => $type, 'original_allocation_identity' => $allocationSid,
            'original_order_sid' => $order->public_id, 'original_order_line_sid' => $shipping->public_id,
            'service_period_identity' => null, 'original_amount_minor' => 60,
            'offset_start_minor' => 0, 'offset_end_minor' => 60, 'amount_minor' => 60,
        ];
    }
    $proof = ['lines' => $canonicalLines, 'non_line_amounts' => $canonicalNonLines];
    $allocationOracle = 'a74bf69e61aab6a49f731b72c06a027328787fadade5346425f6eafc878f9be9';
    expect(hash('sha256', nativeRefundOracleFrame('lunar_order_refund_allocation_v1').nativeRefundOracleFrame($proof)))->toBe($allocationOracle);
    $expected = [
        'contract_version' => 'tc-lunar-semantic-v1', 'lunar_order_sid' => $order->public_id,
        'transition_kind' => 'order_refund', 'caller_finalization_identity' => 'operation:refund',
        'capture_transaction_identity' => '01J00000000000000000000002',
        'original_capture' => [
            'contract_version' => 'tc-lunar-semantic-v1', 'lunar_order_sid' => $order->public_id,
            'transition_kind' => 'order_capture', 'caller_finalization_identity' => 'payment:original',
            'compatibility_driver' => 'truelost_commerce', 'compatibility_reference' => '01J00000000000000000000001',
            'amount_minor' => 1000, 'currency' => 'USD', 'source_state_digest_sha256' => str_repeat('a', 64),
        ],
        'compatibility_driver' => 'truelost_commerce', 'compatibility_reference' => '01J00000000000000000000001',
        'amount_minor' => 1000, 'currency' => 'USD', 'source_state_digest_sha256' => str_repeat('c', 64),
        'allocation_digest_sha256' => $allocationOracle,
        'lines' => $canonicalLines, 'non_line_amounts' => $canonicalNonLines, 'notify' => false,
    ];
    // Frozen Python-derived full vector validates this test-local encoder. The
    // real request then binds the unchanged SID returned by the real placement.
    expect(hash('sha256', nativeRefundOracleFrame('lunar_order_refund_finalization_v1').nativeRefundOracleFrame($expected)))
        ->toBe('d400f55296e1a0aefde0abfb194fbd9e86b3c828e067522904fd02318e4fd890');
    $expected['capture_transaction_identity'] = $placement->transaction_identity;
    $fingerprintOracle = hash('sha256', nativeRefundOracleFrame('lunar_order_refund_finalization_v1').nativeRefundOracleFrame($expected));
    $claimOracle = hash('sha256', nativeRefundOracleFrame('lunar_order_refunded_event_v1').nativeRefundOracleFrame($expected));
    $request = nativeRefundRequest($fixture, $canonicalLines, $canonicalNonLines);
    $permutedProof = nativeRefundReverseProof($proof);
    $permuted = nativeRefundRequest($fixture, $permutedProof['lines'], $permutedProof['non_line_amounts']);
    expect($permutedProof['lines'][1]['units'][0]['ordinal'])->toBe(2)
        ->and($permutedProof['lines'][1]['units'][0]['slices'][0]['offset_start_minor'])->toBe(100)
        ->and($permutedProof['non_line_amounts'][0]['type'])->toBe('shipping')
        ->and(array_keys($permutedProof['lines'][1]))->toBe(array_reverse(array_keys($canonicalLines[0])))
        ->and(Fingerprint::refundAllocation($permutedProof['lines'], $permutedProof['non_line_amounts']))->toBe($allocationOracle)
        ->and(Fingerprint::refund($request))->toBe($fingerprintOracle)
        ->and(Fingerprint::refund($permuted))->toBe($fingerprintOracle)
        ->and(Fingerprint::orderRefundedClaim($permuted))->toBe($claimOracle);
    $created = app(FinalizesOrderRefund::class)->execute($request);
    $transaction = Transaction::where('public_id', $created->transaction_identity)->firstOrFail();
    $receipt = $transaction->meta['order_refund_finalization'];
    expect($created->payment_status)->toBe('refunded')
        ->and($receipt['request'])->toBe($expected)->and($receipt['fingerprint'])->toBe($fingerprintOracle)
        ->and($receipt['claim']['identity'])->toBe($claimOracle)->and($receipt['claim']['acknowledged_at'])->not->toBeNull()
        ->and($receipt['request']['lines'][0]['units'])->toHaveCount(2)
        ->and($receipt['request']['lines'][0]['units'][0]['slices'])->toHaveCount(2)
        ->and($receipt['request']['lines'][0]['units'][1]['slices'])->toHaveCount(2)
        ->and($receipt['request']['non_line_amounts'])->toHaveCount(2)
        ->and($lines['A']->fresh()->refunded_quantity)->toBe(2)
        ->and($lines['B']->fresh()->refunded_quantity)->toBe(1)
        ->and($shipping->fresh()->refunded_quantity)->toBe(0)
        ->and($transaction->refundLines()->where('order_line_id', $lines['A']->id)->firstOrFail()->quantity)->toBe(2)
        ->and($transaction->refundLines()->where('order_line_id', $lines['A']->id)->firstOrFail()->amount)->toBe(440)
        ->and($transaction->refundLines()->where('order_line_id', $lines['B']->id)->firstOrFail()->quantity)->toBe(1)
        ->and($transaction->refundLines()->where('order_line_id', $lines['B']->id)->firstOrFail()->amount)->toBe(440)
        ->and($transaction->refundLines()->count())->toBe(2);
    $beforeReplay = nativeRefundSnapshot($fixture);
    $replayed = app(FinalizesOrderRefund::class)->execute($permuted);
    expect($replayed->transaction_identity)->toBe($created->transaction_identity)
        ->and($replayed->transaction_created)->toBeFalse()->and($replayed->transaction_replayed)->toBeTrue()
        ->and($replayed->order_refunded_claim_identity)->toBe($claimOracle)
        ->and($replayed->order_refunded_claim_pending)->toBeFalse()
        ->and($transaction->fresh()->meta['order_refund_finalization'])->toBe($receipt)
        ->and(nativeRefundSnapshot($fixture))->toBe($beforeReplay);
    Event::assertDispatchedTimes(OrderRefunded::class, 1);
});

it('P2 freezes refund typed framing domains null coordinates and capture authority', function () {
    $sid = '01J00000000000000000000000';
    $capture = new FinalizeOrderCaptureRequest(
        Fingerprint::CONTRACT_VERSION, $sid, Fingerprint::CAPTURE_TRANSITION,
        'payment:original', 'truelost_commerce', '01J00000000000000000000001', 1000, 'USD', str_repeat('a', 64),
    );
    $nonLine = [
        'type' => 'approved_adjustment', 'original_allocation_identity' => '01J00000000000000000000003',
        'original_order_sid' => $sid, 'original_order_line_sid' => null, 'service_period_identity' => null,
        'original_amount_minor' => 60, 'offset_start_minor' => 0, 'offset_end_minor' => 60, 'amount_minor' => 60,
    ];
    $request = new FinalizeOrderRefundRequest(
        Fingerprint::CONTRACT_VERSION, $sid, Fingerprint::REFUND_TRANSITION, 'operation:refund',
        '01J00000000000000000000002', $capture, 'truelost_commerce', '01J00000000000000000000001',
        60, 'USD', str_repeat('c', 64), '6629aee8dd19a6f3c83bbc919130d53cf9d8888b67b2872180f9bc46f2036c27', [], [$nonLine], false,
    );
    // Independent vectors bind recursive typed decimal-length frames and fixed record order.
    expect(Fingerprint::refundAllocation([], [$nonLine]))->toBe('6629aee8dd19a6f3c83bbc919130d53cf9d8888b67b2872180f9bc46f2036c27')
        ->and(Fingerprint::refund($request))->toBe('a94865d54e9e09566ebf2b80ee32f54bc8f844a80aec494e02c9fac41d1d555f')
        ->and(Fingerprint::orderRefundedClaim($request))->toBe('1c8a16b2921b38fd61962de27484c28b28a1ccd9c28b779f024acc1733ea2bee');
    $withSid = $nonLine;
    $withSid['service_period_identity'] = '01J00000000000000000000004';
    expect(Fingerprint::refundAllocation([], [$withSid]))->not->toBe(Fingerprint::refundAllocation([], [$nonLine]));
    $withEmpty = $nonLine;
    $withEmpty['service_period_identity'] = '';
    expect(fn () => Fingerprint::refundAllocation([], [$withEmpty]))->toThrow(OrderActionException::class);
    $withString = $nonLine;
    $withString['amount_minor'] = '60';
    expect(fn () => Fingerprint::refundAllocation([], [$withString]))->toThrow(OrderActionException::class);
    $captureFields = get_object_vars($capture);
    $captureFields['caller_finalization_identity'] = 'payment:changed-original';
    $fields = get_object_vars($request);
    $fields['original_capture'] = new FinalizeOrderCaptureRequest(...$captureFields);
    expect(Fingerprint::refund(new FinalizeOrderRefundRequest(...$fields)))->not->toBe(Fingerprint::refund($request));
});

it('P2 enforces checked original parent and Order successful-refund ceilings', function () {
    $fixture = nativeRefundFixture();
    $record = nativeRefundShipping($fixture);
    $record['original_order_line_sid'] = null;
    $record['original_allocation_identity'] = (string) Str::ulid();
    $record['original_amount_minor'] = $record['offset_end_minor'] = $record['amount_minor'] = 900;
    app(FinalizesOrderRefund::class)->execute(nativeRefundRequest($fixture, [], [$record]));
    $record['original_allocation_identity'] = (string) Str::ulid();
    $record['original_amount_minor'] = $record['offset_end_minor'] = $record['amount_minor'] = 101;
    $request = nativeRefundRequest($fixture, [], [$record], ['caller_finalization_identity' => 'operation:over-parent']);
    $before = nativeRefundSnapshot($fixture);
    expect(fn () => app(FinalizesOrderRefund::class)->execute($request))->toThrow(OrderActionException::class, 'projection bounds')
        ->and(nativeRefundSnapshot($fixture))->toBe($before);
});

it('P3 exactly replays the immutable receipt and returns current status', function () {
    $fixture = nativeRefundFixture();
    $request = nativeRefundRequest($fixture, [nativeRefundLine($fixture)]);
    $first = app(FinalizesOrderRefund::class)->execute($request);
    $before = nativeRefundSnapshot($fixture);
    $replay = app(FinalizesOrderRefund::class)->execute($request);
    expect($replay->transaction_identity)->toBe($first->transaction_identity)
        ->and($replay->transaction_created)->toBeFalse()->and($replay->transaction_replayed)->toBeTrue()
        ->and(nativeRefundSnapshot($fixture))->toBe($before);
    app(FinalizesOrderRefund::class)->execute(nativeRefundRequest($fixture, [nativeRefundLine($fixture, 'B')], [nativeRefundShipping($fixture, 0, 120)], ['caller_finalization_identity' => 'operation:complete']));
    expect(app(FinalizesOrderRefund::class)->execute($request)->payment_status)->toBe('refunded');
    Event::assertDispatchedTimes(OrderRefunded::class, 2);
});

it('P3 conflicts on coherent semantic mutations with no new effects', function (string $field) {
    $fixture = nativeRefundFixture();
    $line = nativeRefundLine($fixture, 'B', true);
    $request = nativeRefundRequest($fixture, [$line]);
    app(FinalizesOrderRefund::class)->execute($request);
    $fields = get_object_vars($request);
    if ($field === 'source') { $fields['source_state_digest_sha256'] = str_repeat('d', 64); }
    if ($field === 'notify') { $fields['notify'] = true; }
    if ($field === 'slice') { $fields['lines'] = [nativeRefundLine($fixture, 'B', true, 200, 0)]; }
    if ($field === 'unit') { $fields['lines'][0]['units'][0]['unit_key'] = 'changed:original'; }
    if ($field === 'economics') {
        $fields['lines'][0]['economics']['gross_basis_minor']++;
        $fields['lines'][0]['economics']['condition_deduction_minor']++;
        $fields['lines'][0]['units'][0]['slices'][0]['economics'] = $fields['lines'][0]['economics'];
    }
    if ($field === 'delta') { $fields['lines'][0]['new_unit_delta'] = 0; }
    $fields['allocation_digest_sha256'] = Fingerprint::refundAllocation($fields['lines'], $fields['non_line_amounts']);
    $changed = new FinalizeOrderRefundRequest(...$fields);
    expect(Fingerprint::refund($changed))->not->toBe(Fingerprint::refund($request));
    $before = nativeRefundSnapshot($fixture);
    expect(fn () => app(FinalizesOrderRefund::class)->execute($changed))->toThrow(OrderActionException::class)
        ->and(nativeRefundSnapshot($fixture))->toBe($before);
})->with(['source', 'notify', 'slice', 'unit', 'economics', 'delta']);

it('P3 fails closed on stored receipt or projection corruption without healing', function (string $case) {
    $fixture = nativeRefundFixture();
    $request = nativeRefundRequest($fixture, [nativeRefundLine($fixture)]);
    $result = app(FinalizesOrderRefund::class)->execute($request);
    $transaction = Transaction::where('public_id', $result->transaction_identity)->firstOrFail();
    $meta = $transaction->meta->getArrayCopy();
    switch ($case) {
        case 'missing': unset($meta['order_refund_finalization']); break;
        case 'version': $meta['order_refund_finalization']['version'] = 'other'; break;
        case 'proof': $meta['order_refund_finalization']['request']['notify'] = true; break;
        case 'claim': $meta['order_refund_finalization']['claim']['identity'] = str_repeat('0', 64); break;
        case 'amount': $transaction->forceFill(['amount' => 441])->saveQuietly(); break;
        case 'parent': $transaction->forceFill(['parent_transaction_id' => null])->saveQuietly(); break;
        case 'type': $transaction->forceFill(['type' => 'capture'])->saveQuietly(); break;
        case 'success': $transaction->forceFill(['success' => false])->saveQuietly(); break;
        case 'status': $transaction->forceFill(['status' => 'failed'])->saveQuietly(); break;
        case 'line amount': $transaction->refundLines()->first()->forceFill(['amount' => 441])->saveQuietly(); break;
        case 'line quantity': $transaction->refundLines()->first()->forceFill(['quantity' => 2])->saveQuietly(); break;
        case 'line missing': $transaction->refundLines()->first()->deleteQuietly(); break;
        case 'line extra': $transaction->refundLines()->createQuietly(['order_line_id' => $fixture['lines']['A']->id, 'quantity' => 1, 'amount' => 1]); break;
        case 'rollup': $fixture['lines']['A']->forceFill(['refunded_quantity' => 0])->saveQuietly(); break;
    }
    $transaction->forceFill(['meta' => $meta])->saveQuietly();
    $before = nativeRefundSnapshot($fixture);
    expect(fn () => app(FinalizesOrderRefund::class)->execute($request))->toThrow(OrderActionException::class)
        ->and(nativeRefundSnapshot($fixture))->toBe($before);
    $next = nativeRefundRequest($fixture, [nativeRefundLine($fixture, 'B')], [], ['caller_finalization_identity' => 'operation:next']);
    expect(fn () => app(FinalizesOrderRefund::class)->execute($next))->toThrow(OrderActionException::class)
        ->and(nativeRefundSnapshot($fixture))->toBe($before);
})->with(['missing', 'version', 'proof', 'claim', 'amount', 'parent', 'type', 'success', 'status', 'line amount', 'line quantity', 'line missing', 'line extra', 'rollup']);

it('P4 counts original B once across successive disjoint slices and historical replays', function () {
    $fixture = nativeRefundFixture();
    $x = nativeRefundRequest($fixture, [nativeRefundLine($fixture, 'B', true, 0, 1)], [], ['caller_finalization_identity' => 'operation:X']);
    $y = nativeRefundRequest($fixture, [nativeRefundLine($fixture, 'B', true, 200, 0)], [], ['caller_finalization_identity' => 'operation:Y']);
    $first = app(FinalizesOrderRefund::class)->execute($x);
    $second = app(FinalizesOrderRefund::class)->execute($y);
    expect($fixture['lines']['B']->fresh()->refunded_quantity)->toBe(1)
        ->and($fixture['lines']['B']->refundLines()->pluck('quantity')->all())->toBe([1, 1])
        ->and($fixture['lines']['B']->refundLines()->pluck('amount')->all())->toBe([220, 220]);
    $before = nativeRefundSnapshot($fixture);
    expect(app(FinalizesOrderRefund::class)->execute($x)->transaction_identity)->toBe($first->transaction_identity)
        ->and(app(FinalizesOrderRefund::class)->execute($y)->transaction_identity)->toBe($second->transaction_identity)
        ->and(nativeRefundSnapshot($fixture))->toBe($before);
    $stale = nativeRefundRequest($fixture, [nativeRefundLine($fixture, 'B', true, 200, 1)], [], ['caller_finalization_identity' => 'operation:stale']);
    expect(fn () => app(FinalizesOrderRefund::class)->execute($stale))->toThrow(OrderActionException::class)
        ->and(nativeRefundSnapshot($fixture))->toBe($before);
});

it('P4 denies stale delta, re-keyed evidence and unexplained prior projections', function (string $case) {
    $fixture = nativeRefundFixture();
    $first = nativeRefundRequest($fixture, [nativeRefundLine($fixture, 'B', true)], [], ['caller_finalization_identity' => 'operation:X']);
    app(FinalizesOrderRefund::class)->execute($first);
    $line = nativeRefundLine($fixture, 'B', true, 200, 0);
    if ($case === 'stale delta') { $line['new_unit_delta'] = 1; }
    if ($case === 'reused slice') { $line = nativeRefundLine($fixture, 'B', true, 0, 0); }
    if ($case === 'rekeyed unit') { $line['units'][0]['unit_key'] = 'rekeyed'; $line['new_unit_delta'] = 1; }
    if ($case === 'changed original') { $line['units'][0]['economics']['gross_basis_minor']++; $line['units'][0]['economics']['condition_deduction_minor']++; }
    if ($case === 'anonymous refund') { $fixture['order']->transactions()->createQuietly(['type' => 'refund', 'success' => true, 'status' => 'succeeded', 'driver' => 'foreign', 'reference' => 'foreign', 'amount' => 1]); }
    if ($case === 'unexplained rollup') { $fixture['lines']['A']->forceFill(['refunded_quantity' => 1])->saveQuietly(); }
    $request = nativeRefundRequest($fixture, [$line], [], ['caller_finalization_identity' => 'operation:Y']);
    $before = nativeRefundSnapshot($fixture);
    expect(fn () => app(FinalizesOrderRefund::class)->execute($request))->toThrow(OrderActionException::class)
        ->and(nativeRefundSnapshot($fixture))->toBe($before);
})->with(['stale delta', 'reused slice', 'rekeyed unit', 'changed original', 'anonymous refund', 'unexplained rollup']);

it('P6 rolls back after each reached native write boundary and retries exactly once', function (string $stage) {
    $fixture = nativeRefundFixture();
    $request = nativeRefundRequest($fixture, [nativeRefundLine($fixture)]);
    $connection = $fixture['order']->getConnection();
    expect($connection)->toBe((new Transaction)->getConnection())->toBe((new OrderLine)->getConnection());
    $before = nativeRefundSnapshot($fixture);
    $armed = true;
    $reached = false;
    $table = match ($stage) {
        'after transaction' => (new RefundLine)->getTable(),
        'after refund line' => (new OrderLine)->getTable(),
        default => (new Order)->getTable(),
    };
    $connection->beforeExecuting(function (string $query, array $bindings, $executing) use (&$armed, &$reached, $table, $stage, $fixture) {
        $sql = strtolower($query);
        if (! $armed || ! str_contains($sql, '`'.$table.'`')
            || ! (str_starts_with($sql, 'insert') || str_starts_with($sql, 'update'))) {
            return;
        }
        $armed = false;
        expect($executing)->toBe($fixture['order']->getConnection());
        expect($fixture['order']->refunds()->count())->toBe(1);
        if ($stage !== 'after transaction') { expect($fixture['lines']['A']->refundLines()->count())->toBe(1); }
        if ($stage === 'after rollup') { expect($fixture['lines']['A']->fresh()->refunded_quantity)->toBe(1); }
        $reached = true;
        throw new RuntimeException('refund-fault:'.$stage);
    });
    expect(fn () => app(FinalizesOrderRefund::class)->execute($request))->toThrow(RuntimeException::class, 'refund-fault:'.$stage)
        ->and($reached)->toBeTrue()->and(nativeRefundSnapshot($fixture))->toBe($before);
    Event::assertNotDispatched(OrderRefunded::class);
    $first = app(FinalizesOrderRefund::class)->execute($request);
    expect($first->transaction_created)->toBeTrue()
        ->and(app(FinalizesOrderRefund::class)->execute($request)->transaction_identity)->toBe($first->transaction_identity);
})->with(['after transaction', 'after refund line', 'after rollup']);

it('P6 rolls back complete projection and eligibility through the owning outer transaction', function () {
    $fixture = nativeRefundFixture();
    $request = nativeRefundRequest($fixture, [nativeRefundLine($fixture)]);
    $connection = $fixture['order']->getConnection();
    $before = nativeRefundSnapshot($fixture);
    expect(fn () => $connection->transaction(function () use ($fixture, $request, $connection) {
        expect($connection->transactionLevel())->toBe(1);
        app(FinalizesOrderRefund::class)->execute($request);
        expect($connection->transactionLevel())->toBe(1)
            ->and($fixture['order']->refunds()->count())->toBe(1)
            ->and((string) $fixture['order']->fresh()->payment_status)->toBe(\Lunar\Core\States\Order\Payment\PartiallyRefunded::$name);
        Event::assertNotDispatched(OrderRefunded::class);
        throw new RuntimeException('outer-after-status-and-claim');
    }))->toThrow(RuntimeException::class, 'outer-after-status-and-claim')
        ->and(nativeRefundSnapshot($fixture))->toBe($before);
    Event::assertNotDispatched(OrderRefunded::class);
    expect(app(FinalizesOrderRefund::class)->execute($request)->transaction_created)->toBeTrue();
});

it('P6 rolls back when the real status resolver fails after observing complete projection', function () {
    $fixture = nativeRefundFixture();
    $request = nativeRefundRequest($fixture, [nativeRefundLine($fixture)]);
    $before = nativeRefundSnapshot($fixture);
    $reached = false;
    app()->bind(ResolvesPaymentStatus::class, function () use (&$reached) { return new class($reached) implements ResolvesPaymentStatus {
        public function __construct(private bool &$reached) {}
        public function execute(Order $order): string
        {
            expect($order->refunds()->count())->toBe(1)->and($order->lines()->where('refunded_quantity', 1)->count())->toBe(1);
            expect((new ResolvePaymentStatus)->execute($order))->toBe(\Lunar\Core\States\Order\Payment\PartiallyRefunded::class);
            $this->reached = true;
            throw new RuntimeException('status-resolver-fault');
        }
    }; });
    expect(fn () => app(FinalizesOrderRefund::class)->execute($request))->toThrow(RuntimeException::class, 'status-resolver-fault')
        ->and($reached)->toBeTrue()->and(nativeRefundSnapshot($fixture))->toBe($before);
    Event::assertNotDispatched(OrderRefunded::class);
});

function nativeRefundIndependentObserver(): \Illuminate\Database\Connection
{
    $owning = (new Order)->getConnection();
    if (! in_array($owning->getDriverName(), ['mysql', 'mariadb'], true)
        || ! method_exists(DB::getFacadeRoot(), 'build')) {
        throw new RuntimeException('P7 independent committed observer requires separately admitted MariaDB and DatabaseManager::build; no alternate runner or skipped proof.');
    }
    if ($owning->transactionLevel() !== 0) {
        throw new RuntimeException('P7 original fixture must be committed before opening the independent observer.');
    }
    $configuration = $owning->getConfig();
    // A distinct name is essential: build() must not replace the owning session.
    $configuration['name'] = 'native_refund_observer_'.strtolower((string) Str::ulid());
    $observer = DB::build($configuration);
    $observer->useWriteConnectionWhenReading();
    try {
        expect($observer)->not->toBe($owning)
            ->and((int) $observer->selectOne('SELECT CONNECTION_ID() AS id', [], false)->id)
            ->not->toBe((int) $owning->selectOne('SELECT CONNECTION_ID() AS id', [], false)->id);
    } catch (Throwable $failure) {
        DB::purge($observer->getName());
        throw $failure;
    }

    return $observer;
}

function nativeRefundObserveCommittedProjection(
    \Illuminate\Database\Connection $observer,
    OrderRefunded $event,
    array $fixture,
    FinalizeOrderRefundRequest $request,
    array $before,
): array {
    $owning = $event->order->getConnection();
    $ownerSession = (int) $owning->selectOne('SELECT CONNECTION_ID() AS id', [], false)->id;
    $observerSession = (int) $observer->selectOne('SELECT CONNECTION_ID() AS id', [], false)->id;
    expect($observerSession)->not->toBe($ownerSession)
        ->and($observer)->not->toBe($owning)
        ->and($event->order)->not->toBe($fixture['order'])
        ->and($event->notify)->toBe($request->notify)
        ->and($event->order->public_id)->toBe($request->lunar_order_sid);

    // Plain reads in a new independent transaction cannot see the owning
    // session's uncommitted projection. The claim transaction may have depth 1.
    $snapshot = $observer->transaction(function () use ($observer, $fixture) {
        $orderId = $fixture['order']->getKey();
        $lines = $observer->table((new OrderLine)->getTable())->where('order_id', $orderId)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();

        return [
            'order' => (array) $observer->table((new Order)->getTable())->where('id', $orderId)->first(),
            'transactions' => $observer->table((new Transaction)->getTable())->where('order_id', $orderId)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            'lines' => $lines,
            'refund_lines' => $observer->table((new RefundLine)->getTable())->whereIn('order_line_id', array_column($lines, 'id'))->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        ];
    });
    $refunds = array_values(array_filter($snapshot['transactions'], fn ($row) => $row['type'] === 'refund'));
    $captures = array_values(array_filter($snapshot['transactions'], fn ($row) => $row['type'] === 'capture'));
    expect($refunds)->toHaveCount(1)->and($captures)->toBe($before['transactions']);
    $refund = $refunds[0];
    expect((int) $refund['order_id'])->toBe($fixture['order']->id)
        ->and((int) $refund['parent_transaction_id'])->toBe((int) $captures[0]['id'])
        ->and((bool) $refund['success'])->toBeTrue()->and($refund['status'])->toBe('succeeded')
        ->and((int) $refund['amount'])->toBe(440)
        ->and($refund['driver'])->toBe($request->compatibility_driver)
        ->and($refund['reference'])->toBe($request->compatibility_reference)
        ->and($refund['finalization_transition_kind'])->toBe($request->transition_kind)
        ->and($refund['caller_finalization_identity'])->toBe($request->caller_finalization_identity)
        ->and($refund['source_state_digest_sha256'])->toBe($request->source_state_digest_sha256)
        ->and($refund['finalization_fingerprint_sha256'])->toBe(Fingerprint::refund($request));
    $meta = json_decode($refund['meta'], true, flags: JSON_THROW_ON_ERROR);
    $receipt = $meta['order_refund_finalization'];
    expect($receipt)->toBe([
        'version' => Fingerprint::REFUND_RECEIPT_VERSION,
        'request' => Fingerprint::refundRequest($request), 'fingerprint' => Fingerprint::refund($request),
        'claim' => ['identity' => Fingerprint::orderRefundedClaim($request), 'acknowledged_at' => null],
    ])->and($receipt['request']['notify'])->toBe($event->notify);
    $expectedOrder = $before['order'];
    $expectedOrder['payment_status'] = \Lunar\Core\States\Order\Payment\PartiallyRefunded::$name;
    $actualOrder = $snapshot['order'];
    unset($expectedOrder['updated_at'], $actualOrder['updated_at']);
    expect($actualOrder)->toBe($expectedOrder);
    $expectedLines = $before['lines'];
    $actualLines = $snapshot['lines'];
    foreach ($expectedLines as $index => &$line) {
        $line['refunded_quantity'] = $line['public_id'] === $fixture['lines']['A']->public_id ? 1 : 0;
        $actualLines[$index]['refunded_quantity'] = (int) $actualLines[$index]['refunded_quantity'];
        unset($line['updated_at'], $actualLines[$index]['updated_at']);
    }
    unset($line);
    expect($actualLines)->toBe($expectedLines)->and($snapshot['refund_lines'])->toHaveCount(1);
    $allocation = $snapshot['refund_lines'][0];
    expect((int) $allocation['transaction_id'])->toBe((int) $refund['id'])
        ->and((int) $allocation['order_line_id'])->toBe($fixture['lines']['A']->id)
        ->and((int) $allocation['quantity'])->toBe(1)->and((int) $allocation['amount'])->toBe(440);

    return [
        'owner_session' => $ownerSession, 'observer_session' => $observerSession,
        'claim_transaction_depth' => $owning->transactionLevel(), 'snapshot' => $snapshot,
        'transaction_sid' => $refund['public_id'], 'claim_identity' => $receipt['claim']['identity'],
    ];
}

it('P7 independently observes committed pending claim repair without repeated projection', function () {
    $fixture = nativeRefundFixture();
    Event::swap($this->refundRealEvents);
    $request = nativeRefundRequest($fixture, [nativeRefundLine($fixture)]);
    $observer = nativeRefundIndependentObserver();
    $before = nativeRefundSnapshot($fixture);
    $observations = [];
    $throw = true;
    Event::listen(OrderRefunded::class, function (OrderRefunded $event) use (&$observations, &$throw, $observer, $fixture, $request, $before) {
        $observations[] = nativeRefundObserveCommittedProjection($observer, $event, $fixture, $request, $before);
        if ($throw) { throw new RuntimeException('listener-fault'); }
    });
    try {
        expect(fn () => app(FinalizesOrderRefund::class)->execute($request))->toThrow(RuntimeException::class, 'listener-fault');
        $transaction = $fixture['order']->refunds()->firstOrFail();
        $receipt = $transaction->meta['order_refund_finalization'];
        expect($receipt['claim']['acknowledged_at'])->toBeNull()->and($fixture['lines']['A']->fresh()->refunded_quantity)->toBe(1);
        $throw = false;
        $replay = app(FinalizesOrderRefund::class)->execute($request);
        expect($replay->transaction_replayed)->toBeTrue()->and($replay->transaction_identity)->toBe($transaction->public_id)
            ->and($transaction->fresh()->meta['order_refund_finalization']['request'])->toBe($receipt['request'])
            ->and($transaction->fresh()->meta['order_refund_finalization']['claim']['identity'])->toBe($receipt['claim']['identity'])
            ->and($transaction->fresh()->meta['order_refund_finalization']['claim']['acknowledged_at'])->not->toBeNull();
        $before = nativeRefundSnapshot($fixture);
        app(FinalizesOrderRefund::class)->execute($request);
        expect($observations)->toHaveCount(2)
            ->and($observations[0]['transaction_sid'])->toBe($transaction->public_id)
            ->and($observations[1]['snapshot'])->toBe($observations[0]['snapshot'])
            ->and($observations[1]['claim_identity'])->toBe($observations[0]['claim_identity'])
            ->and(nativeRefundSnapshot($fixture))->toBe($before);
    } finally {
        Event::forget(OrderRefunded::class);
        DB::purge($observer->getName());
    }
});

it('P7 independently sees complete committed projection only after owning commit and never after rollback', function () {
    $fixture = nativeRefundFixture();
    $connection = $fixture['order']->getConnection();
    $request = nativeRefundRequest($fixture, [nativeRefundLine($fixture)], [], ['notify' => true]);
    $observer = nativeRefundIndependentObserver();
    $before = nativeRefundSnapshot($fixture);
    $observations = [];
    Event::swap($this->refundRealEvents);
    Notification::fake();
    Event::listen(OrderRefunded::class, function (OrderRefunded $event) use ($observer, $fixture, $request, $before, &$observations) {
        $observations[] = nativeRefundObserveCommittedProjection($observer, $event, $fixture, $request, $before);
    });
    try {
        expect(fn () => $connection->transaction(function () use ($request, &$observations, $connection) {
            app(FinalizesOrderRefund::class)->execute($request);
            expect($observations)->toBe([])->and($connection->transactionLevel())->toBe(1);
            throw new RuntimeException('outer-observer-rollback');
        }))->toThrow(RuntimeException::class, 'outer-observer-rollback');
        expect($observations)->toBe([])->and(nativeRefundSnapshot($fixture))->toBe($before);
        $created = $connection->transaction(function () use ($request, &$observations, $connection) {
            $result = app(FinalizesOrderRefund::class)->execute($request);
            expect($observations)->toBe([])->and($connection->transactionLevel())->toBe(1);

            return $result;
        });
        expect($observations)->toHaveCount(1)
            ->and($observations[0]['transaction_sid'])->toBe($created->transaction_identity)
            ->and($observations[0]['claim_identity'])->toBe($created->order_refunded_claim_identity);
        $after = nativeRefundSnapshot($fixture);
        app(FinalizesOrderRefund::class)->execute($request);
        expect($observations)->toHaveCount(1)->and(nativeRefundSnapshot($fixture))->toBe($after);
    } finally {
        Event::forget(OrderRefunded::class);
        DB::purge($observer->getName());
    }
});

it('P8 preserves caller-authorized refunds on a previously closed or cancelled placed Order', function (string $field) {
    $fixture = nativeRefundFixture();
    $fixture['order']->forceFill([$field => now()])->saveQuietly();
    expect(app(FinalizesOrderRefund::class)->execute(nativeRefundRequest($fixture, [nativeRefundLine($fixture)]))->transaction_created)->toBeTrue();
})->with(['closed_at', 'cancelled_at']);

it('P8 preserves the three manual signatures when the enrolled driver fails', function () {
    $fixture = nativeRefundFixture();
    // Native signature coverage only. Actual managed manager/config and original
    // provider-port failure spies belong to the separately admitted HOST proof.
    $manager = Mockery::mock();
    $driver = Mockery::mock();
    $manager->shouldReceive('driver')->with('truelost_commerce')->times(3)->andReturn($driver);
    $driver->shouldReceive('refund')->times(3)->andReturn(new PaymentRefund(success: false));
    Payments::swap($manager);
    $parent = $fixture['order']->captures()->firstOrFail();
    $before = nativeRefundSnapshot($fixture);
    expect($fixture['order']->refund(new RefundRequest($parent->id, [['order_line_id' => $fixture['lines']['A']->id, 'quantity' => 1]]))->success)->toBeFalse()
        ->and($fixture['order']->refund(new RefundRequest($parent->id, [], adjustment: '1.00'))->success)->toBeFalse()
        ->and($parent->refund(100, 'manual notes')->success)->toBeFalse()
        ->and(nativeRefundSnapshot($fixture))->toBe($before);
    Event::assertNotDispatched(OrderRefunded::class);
});

function nativeRefundReadSocket($socket): array
{
    stream_set_timeout($socket, 10);
    $line = fgets($socket);
    if ($line === false) {
        throw new RuntimeException('Refund barrier timed out or reached EOF.');
    }

    return json_decode($line, true, flags: JSON_THROW_ON_ERROR);
}

function nativeRefundRace(FinalizeOrderRefundRequest $winner, FinalizeOrderRefundRequest $contender): array
{
    $connection = (new Order)->getConnection();
    if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
        throw new RuntimeException('P5 requires an independently admitted MariaDB runtime; no alternate database or skipped race credit.');
    }
    foreach (['pcntl_fork', 'pcntl_waitpid', 'pcntl_wexitstatus', 'posix_kill', 'stream_socket_pair'] as $function) {
        if (! function_exists($function)) {
            throw new RuntimeException('P5 requires '.$function.'; no skipped race credit.');
        }
    }
    if ($connection->transactionLevel() !== 0) {
        throw new RuntimeException('P5 fixture must be committed before independent sessions.');
    }
    DB::purge($connection->getName());
    $winnerSockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    $contenderSockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    if ($winnerSockets === false || $contenderSockets === false) {
        throw new RuntimeException('P5 socket barrier allocation failed.');
    }
    $pids = [];
    $reaped = [];
    $results = [];
    try {
        foreach ([[$winner, $winnerSockets, true], [$contender, $contenderSockets, false]] as [$request, $sockets, $holds]) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new RuntimeException('P5 fork failed.');
            }
            if ($pid === 0) {
                fclose($sockets[0]);
                $socket = $sockets[1];
                try {
                    DB::purge();
                    $connection = (new Order)->getConnection();
                    $id = (int) $connection->selectOne('SELECT CONNECTION_ID() AS id')->id;
                    fwrite($socket, json_encode(['ready' => true, 'session' => $id], JSON_THROW_ON_ERROR)."\n");
                    nativeRefundReadSocket($socket);
                    if ($holds) { $connection->beginTransaction(); }
                    $attested = false;
                    $connection->beforeExecuting(function (string $query, array $bindings, $executing) use ($socket, &$attested, $request) {
                        if (! $attested && str_contains(strtolower($query), 'for update')
                            && str_contains($query, (new Order)->getTable())) {
                            $attested = true;
                            fwrite($socket, json_encode([
                                'order_lock' => true, 'depth' => $executing->transactionLevel(),
                                'order_sid' => $request->lunar_order_sid,
                            ], JSON_THROW_ON_ERROR)."\n");
                        }
                    });
                    $result = app(FinalizesOrderRefund::class)->execute($request);
                    $payload = [
                        'sid' => $result->transaction_identity, 'created' => $result->transaction_created,
                        'replayed' => $result->transaction_replayed,
                    ];
                    if ($holds) {
                        expect($connection->transactionLevel())->toBe(1);
                        fwrite($socket, json_encode(['projected_held' => true, 'result' => $payload], JSON_THROW_ON_ERROR)."\n");
                        nativeRefundReadSocket($socket);
                        $connection->commit();
                    }
                    fwrite($socket, json_encode(['finished' => true, 'result' => $payload], JSON_THROW_ON_ERROR)."\n");
                    fclose($socket);
                    exit(0);
                } catch (Throwable $error) {
                    while (isset($connection) && $connection->transactionLevel() > 0) { $connection->rollBack(); }
                    fwrite($socket, json_encode(['finished' => true, 'error' => $error::class, 'message' => $error->getMessage()], JSON_THROW_ON_ERROR)."\n");
                    fclose($socket);
                    exit($error instanceof OrderActionException ? 0 : 1);
                }
            }
            $pids[] = $pid;
            fclose($sockets[1]);
        }
        $winnerReady = nativeRefundReadSocket($winnerSockets[0]);
        $contenderReady = nativeRefundReadSocket($contenderSockets[0]);
        $observer = (new Order)->getConnection();
        $observerId = (int) $observer->selectOne('SELECT CONNECTION_ID() AS id')->id;
        expect(count(array_unique([$winnerReady['session'], $contenderReady['session'], $observerId])))->toBe(3);
        fwrite($winnerSockets[0], "{}\n");
        expect(nativeRefundReadSocket($winnerSockets[0])['order_lock'])->toBeTrue();
        $held = nativeRefundReadSocket($winnerSockets[0]);
        expect($held['projected_held'])->toBeTrue();
        fwrite($contenderSockets[0], "{}\n");
        $attestation = nativeRefundReadSocket($contenderSockets[0]);
        expect($attestation['order_lock'])->toBeTrue()->and($attestation['order_sid'])->toBe($winner->lunar_order_sid);
        $waiting = false;
        $deadline = microtime(true) + 5;
        do {
            foreach ($observer->select('SHOW FULL PROCESSLIST') as $process) {
                if ((int) $process->Id === $contenderReady['session']
                    && str_contains(strtolower((string) $process->Info), 'for update')
                    && str_contains((string) $process->Info, (new Order)->getTable())
                    && str_contains((string) $process->Info, $winner->lunar_order_sid)) {
                    $waiting = true;
                }
            }
            if (! $waiting) { usleep(10_000); }
        } while (! $waiting && microtime(true) < $deadline);
        expect($waiting)->toBeTrue();
        $read = [$contenderSockets[0]];
        $write = $except = [];
        expect(stream_select($read, $write, $except, 0, 100_000))->toBe(0);
        fwrite($winnerSockets[0], "{}\n");
        $results = [nativeRefundReadSocket($winnerSockets[0]), nativeRefundReadSocket($contenderSockets[0])];
        foreach ($pids as $pid) {
            $status = null;
            $deadline = microtime(true) + 5;
            do {
                $done = pcntl_waitpid($pid, $status, WNOHANG);
                if ($done === 0) { usleep(10_000); }
            } while ($done === 0 && microtime(true) < $deadline);
            if ($done !== $pid) { throw new RuntimeException('P5 child did not finish within cleanup deadline.'); }
            $reaped[$pid] = true;
            expect(pcntl_wifexited($status))->toBeTrue()->and(pcntl_wexitstatus($status))->toBe(0);
        }
    } finally {
        foreach ($pids as $pid) {
            if (! isset($reaped[$pid])) { posix_kill($pid, SIGKILL); pcntl_waitpid($pid, $status); }
        }
        foreach ([$winnerSockets[0], $contenderSockets[0]] as $socket) {
            if (is_resource($socket)) { fclose($socket); }
        }
        DB::purge();
    }

    return $results;
}

it('P5 serializes real independent refund sessions in both original slice commit orders', function (string $pair, bool $reverse) {
    $fixture = nativeRefundFixture();
    $first = nativeRefundRequest($fixture, [nativeRefundLine($fixture, 'B', true, $reverse ? 200 : 0, 1)], [], ['caller_finalization_identity' => 'operation:winner']);
    $second = nativeRefundRequest($fixture, [nativeRefundLine($fixture, 'B', true, $reverse ? 0 : 200, 0)], [], ['caller_finalization_identity' => 'operation:contender']);
    if ($pair === 'same caller') { $second = $first; }
    if ($pair === 'changed same caller') {
        $fields = get_object_vars($first); $fields['notify'] = true;
        $second = new FinalizeOrderRefundRequest(...$fields);
    }
    if ($pair === 'different originals') {
        $second = nativeRefundRequest($fixture, [nativeRefundLine($fixture, 'A', true)], [], ['caller_finalization_identity' => 'operation:contender']);
    }
    if ($reverse && in_array($pair, ['different originals', 'changed same caller'], true)) {
        [$first, $second] = [$second, $first];
    }
    if ($pair === 'reused slice') {
        $second = nativeRefundRequest($fixture, [nativeRefundLine($fixture, 'B', true, $reverse ? 200 : 0, 0)], [], ['caller_finalization_identity' => 'operation:contender']);
    }
    if ($pair === 'stale delta') {
        $second = nativeRefundRequest($fixture, [nativeRefundLine($fixture, 'B', true, $reverse ? 0 : 200, 1)], [], ['caller_finalization_identity' => 'operation:contender']);
    }
    if ($pair === 'parent bound') {
        $records = [];
        foreach ([$reverse ? 200 : 900, $reverse ? 900 : 200] as $amount) {
            $record = nativeRefundShipping($fixture);
            $record['original_allocation_identity'] = (string) Str::ulid();
            $record['original_order_line_sid'] = null;
            $record['original_amount_minor'] = $record['offset_end_minor'] = $record['amount_minor'] = $amount;
            $records[] = $record;
        }
        $first = nativeRefundRequest($fixture, [], [$records[0]], ['caller_finalization_identity' => 'operation:bound-first']);
        $second = nativeRefundRequest($fixture, [], [$records[1]], ['caller_finalization_identity' => 'operation:bound-second']);
    }
    [$winner, $contender] = nativeRefundRace($first, $second);
    expect($winner['result']['created'])->toBeTrue();
    if (in_array($pair, ['changed same caller', 'reused slice', 'stale delta', 'parent bound'], true)) {
        expect($contender['error'])->toBe(OrderActionException::class)
            ->and($fixture['order']->refunds()->count())->toBe(1)
            ->and((int) $fixture['order']->refunds()->sum('amount'))->toBe($first->amount_minor);
    } elseif ($pair === 'same caller') {
        expect($contender['result']['replayed'])->toBeTrue()
            ->and($contender['result']['sid'])->toBe($winner['result']['sid'])
            ->and($fixture['order']->refunds()->count())->toBe(1);
    } else {
        expect($contender['result']['created'])->toBeTrue()
            ->and($fixture['order']->refunds()->count())->toBe(2)
            ->and((int) $fixture['order']->refunds()->sum('amount'))->toBe(440);
    }
    expect($fixture['lines']['B']->fresh()->refunded_quantity)->toBe($pair === 'parent bound' ? 0 : 1);
    if ($pair === 'different originals') { expect($fixture['lines']['A']->fresh()->refunded_quantity)->toBe(1); }
    $before = nativeRefundSnapshot($fixture);
    expect(app(FinalizesOrderRefund::class)->execute($first)->transaction_replayed)->toBeTrue()
        ->and(nativeRefundSnapshot($fixture))->toBe($before);
})->with([
    ['same caller', false], ['same caller', true], ['changed same caller', false], ['changed same caller', true],
    ['different originals', false], ['different originals', true], ['disjoint B slices', false], ['disjoint B slices', true],
    ['reused slice', false], ['reused slice', true], ['stale delta', false], ['stale delta', true],
    ['parent bound', false], ['parent bound', true],
]);
