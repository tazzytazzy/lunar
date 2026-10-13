<?php

declare(strict_types=1);

namespace Lunar\Core\Actions\Orders;

use Illuminate\Database\Connection;
use Lunar\Core\Contracts\Actions\Orders\FinalizesOrderRefund;
use Lunar\Core\Contracts\Actions\Orders\ResolvesPaymentStatus;
use Lunar\Core\DataObjects\FinalizeOrderCaptureRequest;
use Lunar\Core\DataObjects\FinalizeOrderRefundRequest;
use Lunar\Core\DataObjects\FinalizeOrderRefundResult;
use Lunar\Core\Events\Orders\OrderRefunded;
use Lunar\Core\Exceptions\OrderActionException;
use Lunar\Core\Models\Order;
use Lunar\Core\Models\Transaction;
use Lunar\Core\Support\OrderFinalizationFingerprint as Fingerprint;

final class FinalizeOrderRefund implements FinalizesOrderRefund
{
    public function __construct(private readonly ResolvesPaymentStatus $resolvePaymentStatus) {}

    public function execute(FinalizeOrderRefundRequest $request): FinalizeOrderRefundResult
    {
        $proof = Fingerprint::refundRequest($request);
        $fingerprint = Fingerprint::refund($request);
        $claim = Fingerprint::orderRefundedClaim($request);
        $connection = (new Order)->getConnection();

        return $connection->transaction(function () use ($request, $proof, $fingerprint, $claim, $connection) {
            $order = Order::query()->where('public_id', $request->lunar_order_sid)->lockForUpdate()->first();
            if ($order === null) {
                throw new OrderActionException('The Lunar order does not exist.');
            }
            $state = $this->lockedState($order);
            $parent = $state['transactions']->firstWhere('public_id', $request->capture_transaction_identity);
            $this->assertParent($order, $parent, $request);
            $existing = $state['transactions']->first(fn ($row) => $row->finalization_transition_kind === $request->transition_kind
                && $row->caller_finalization_identity === $request->caller_finalization_identity);

            if ($existing !== null) {
                $receipt = $state['receipts'][$existing->public_id] ?? null;
                if ($receipt === null || $receipt['request'] !== $proof || $receipt['fingerprint'] !== $fingerprint) {
                    throw new OrderActionException('The caller finalization identity conflicts with an existing refund.');
                }
                $this->schedule($connection, $order->public_id, $existing->public_id, $claim, $receipt['claim']['acknowledged_at'] === null);

                return $this->result($order, $existing, $request, $claim, false, $receipt['claim']['acknowledged_at'] === null);
            }

            $parentRefunded = $state['parent_totals'][$parent->public_id] ?? 0;
            if (Fingerprint::refundAdd($parentRefunded, $request->amount_minor) > $request->original_capture->amount_minor
                || Fingerprint::refundAdd($state['refunded'], $request->amount_minor) > $state['captured']) {
                throw new OrderActionException('The refund exceeds successful parent or Order capture projection bounds.');
            }
            $next = $state;
            $this->unionProof($order, $next, $proof, true);

            $receipt = [
                'version' => Fingerprint::REFUND_RECEIPT_VERSION,
                'request' => $proof,
                'fingerprint' => $fingerprint,
                'claim' => ['identity' => $claim, 'acknowledged_at' => null],
            ];
            $transaction = $order->transactions()->createQuietly([
                'parent_transaction_id' => $parent->getKey(),
                'type' => 'refund', 'success' => true, 'status' => 'succeeded',
                'driver' => $request->compatibility_driver, 'reference' => $request->compatibility_reference,
                'amount' => $request->amount_minor,
                'finalization_transition_kind' => $request->transition_kind,
                'caller_finalization_identity' => $request->caller_finalization_identity,
                'source_state_digest_sha256' => $request->source_state_digest_sha256,
                'finalization_fingerprint_sha256' => $fingerprint,
                'meta' => ['order_refund_finalization' => $receipt],
            ]);
            foreach ($proof['lines'] as $record) {
                $line = $state['lines']->get($record['original_order_line_sid']);
                $transaction->refundLines()->createQuietly([
                    'order_line_id' => $line->getKey(), 'quantity' => $record['quantity'],
                    'amount' => $record['economics']['total_minor'],
                ]);
                $line->forceFill(['refunded_quantity' => count($next['units'][$line->public_id])])->saveQuietly();
            }
            $order->forceFill(['payment_status' => $this->resolvePaymentStatus->execute($order)])->saveQuietly();
            $order->refresh();
            $this->schedule($connection, $order->public_id, $transaction->public_id, $claim, true);

            return $this->result($order, $transaction, $request, $claim, true, true);
        });
    }

    /** Order is already locked. All native child locks have stable public identity order. */
    private function lockedState(Order $order): array
    {
        if ($order->placed_at === null || $order->placement_finalization_identity === null
            || $order->placement_transition_kind !== Fingerprint::PLACEMENT_TRANSITION) {
            throw new OrderActionException('A refund requires its original placed Order.');
        }
        $transactions = $order->transactions()->orderBy('public_id')->lockForUpdate()->get();
        $lines = $order->lines()->orderBy('public_id')->lockForUpdate()->get()->keyBy('public_id');
        $state = [
            'transactions' => $transactions, 'lines' => $lines, 'receipts' => [],
            'captured' => 0, 'refunded' => 0, 'parent_totals' => [],
            'units' => [], 'unit_lines' => [], 'allocation_lines' => [], 'non_lines' => [], 'deltas' => [],
        ];
        foreach ($transactions as $transaction) {
            $amount = $this->persisted($transaction, 'amount');
            if ($transaction->type === 'capture' && $transaction->success) {
                if ($transaction->status !== 'succeeded') {
                    throw new OrderActionException('Successful capture status is inconsistent.');
                }
                $state['captured'] = Fingerprint::refundAdd($state['captured'], $amount);
            }
        }
        if ($state['captured'] > $this->persisted($order, 'total')) {
            throw new OrderActionException('Successful captures exceed original Order money.');
        }
        $expectedLineIds = [];
        foreach ($transactions as $transaction) {
            $meta = $transaction->meta?->getArrayCopy() ?? [];
            $hasReceipt = array_key_exists('order_refund_finalization', $meta);
            if ($transaction->type !== 'refund' && ! $hasReceipt && $transaction->finalization_transition_kind !== Fingerprint::REFUND_TRANSITION) {
                continue;
            }
            if (! $hasReceipt || $transaction->type !== 'refund' || ! $transaction->success || $transaction->status !== 'succeeded') {
                throw new OrderActionException('A native refund has missing or contradictory successful receipt evidence.');
            }
            $receipt = $meta['order_refund_finalization'];
            $this->closed($receipt, ['version', 'request', 'fingerprint', 'claim']);
            $this->closed($receipt['claim'], ['identity', 'acknowledged_at']);
            if ($receipt['version'] !== Fingerprint::REFUND_RECEIPT_VERSION
                || ! is_string($receipt['fingerprint'])
                || ! is_string($receipt['claim']['identity'])
                || ($receipt['claim']['acknowledged_at'] !== null
                    && (! is_string($receipt['claim']['acknowledged_at'])
                        || ! preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}\.[0-9]{6}Z\z/D', $receipt['claim']['acknowledged_at'])))) {
                throw new OrderActionException('The private refund receipt version or claim is malformed.');
            }
            $request = $this->storedRequest($receipt['request']);
            $proof = Fingerprint::refundRequest($request);
            $parent = $transactions->firstWhere('public_id', $request->capture_transaction_identity);
            $this->assertParent($order, $parent, $request);
            if ($receipt['request'] !== $proof
                || $receipt['fingerprint'] !== Fingerprint::refund($request)
                || $receipt['claim']['identity'] !== Fingerprint::orderRefundedClaim($request)
                || (string) $transaction->parent_transaction_id !== (string) $parent->getKey()
                || $this->persisted($transaction, 'amount') !== $request->amount_minor
                || $transaction->driver !== $request->compatibility_driver
                || $transaction->reference !== $request->compatibility_reference
                || $transaction->finalization_transition_kind !== $request->transition_kind
                || $transaction->caller_finalization_identity !== $request->caller_finalization_identity
                || $transaction->source_state_digest_sha256 !== $request->source_state_digest_sha256
                || $transaction->finalization_fingerprint_sha256 !== $receipt['fingerprint']) {
                throw new OrderActionException('The stored refund projection contradicts its immutable receipt.');
            }
            $refundLines = $transaction->refundLines()->orderBy('public_id')->lockForUpdate()->get();
            if ($refundLines->count() !== count($proof['lines'])) {
                throw new OrderActionException('The stored refund line count contradicts its receipt.');
            }
            $used = [];
            foreach ($proof['lines'] as $record) {
                $line = $lines->get($record['original_order_line_sid']);
                if ($line === null) {
                    throw new OrderActionException('A stored refund line belongs to another Order.');
                }
                $matches = $refundLines->where('order_line_id', $line->getKey());
                if ($matches->count() !== 1) {
                    throw new OrderActionException('Stored refund line allocation is missing or duplicated.');
                }
                $allocation = $matches->first();
                if ($this->persisted($allocation, 'quantity') !== $record['quantity']
                    || $this->persisted($allocation, 'amount') !== $record['economics']['total_minor']) {
                    throw new OrderActionException('Stored refund line money or quantity contradicts its receipt.');
                }
                $used[] = $allocation->getKey();
            }
            $expectedLineIds = array_merge($expectedLineIds, $used);
            $this->unionProof($order, $state, $proof, false);
            $state['receipts'][$transaction->public_id] = $receipt;
            $state['refunded'] = Fingerprint::refundAdd($state['refunded'], $request->amount_minor);
            $parentTotal = Fingerprint::refundAdd($state['parent_totals'][$parent->public_id] ?? 0, $request->amount_minor);
            if ($parentTotal > $request->original_capture->amount_minor) {
                throw new OrderActionException('Stored refunds exceed their original successful capture.');
            }
            $state['parent_totals'][$parent->public_id] = $parentTotal;
        }
        if ($state['refunded'] > $state['captured']) {
            throw new OrderActionException('Stored refunds exceed Order successful captures.');
        }
        $actualLineIds = [];
        foreach ($lines as $line) {
            if ($this->persisted($line, 'refunded_quantity') !== count($state['units'][$line->public_id] ?? [])) {
                throw new OrderActionException('Original line refunded quantity is unexplained by valid unit receipts.');
            }
            if (($state['deltas'][$line->public_id] ?? 0) !== count($state['units'][$line->public_id] ?? [])) {
                throw new OrderActionException('Stored new-unit deltas contradict distinct original-unit receipts.');
            }
            foreach ($line->refundLines()->orderBy('public_id')->lockForUpdate()->get() as $allocation) {
                $actualLineIds[] = $allocation->getKey();
            }
        }
        sort($actualLineIds);
        sort($expectedLineIds);
        if ($actualLineIds !== $expectedLineIds) {
            throw new OrderActionException('An original line has foreign or unexplained refund projection.');
        }

        return $state;
    }

    private function assertParent(Order $order, ?Transaction $parent, FinalizeOrderRefundRequest $request): void
    {
        $capture = $request->original_capture;
        if ($parent === null || $parent->type !== 'capture' || ! $parent->success || $parent->status !== 'succeeded'
            || $parent->parent_transaction_id !== null
            || $order->public_id !== $request->lunar_order_sid || $order->currency_code !== $request->currency
            || $parent->finalization_transition_kind !== $capture->transition_kind
            || $parent->caller_finalization_identity !== $capture->caller_finalization_identity
            || $parent->source_state_digest_sha256 !== $capture->source_state_digest_sha256
            || $parent->finalization_fingerprint_sha256 !== Fingerprint::capture($capture)
            || $parent->driver !== $capture->compatibility_driver || $parent->reference !== $capture->compatibility_reference
            || $this->persisted($parent, 'amount') !== $capture->amount_minor) {
            throw new OrderActionException('The original successful capture authority does not match its native parent.');
        }
    }

    /** Rebuild union from receipts without recalculating any historical claimed delta. */
    private function unionProof(Order $order, array &$state, array $proof, bool $new): void
    {
        foreach ($proof['lines'] as $record) {
            $sid = $record['original_order_line_sid'];
            $line = $state['lines']->get($sid);
            if ($line === null || $line->type === 'shipping') {
                throw new OrderActionException('Refund merchandise correlation requires an original non-shipping OrderLine.');
            }
            $allocation = $record['original_allocation_identity'];
            if (isset($state['non_lines'][$allocation])) {
                throw new OrderActionException('A merchandise allocation reuses prior non-line allocation authority.');
            }
            if (isset($state['allocation_lines'][$allocation]) && $state['allocation_lines'][$allocation] !== $sid) {
                throw new OrderActionException('An original allocation is correlated to contradictory native lines.');
            }
            $state['allocation_lines'][$allocation] = $sid;
            $unseen = 0;
            foreach ($record['units'] as $unit) {
                $key = $unit['unit_key'];
                $original = $unit;
                unset($original['slices']);
                $quantity = $this->persisted($line, 'quantity');
                if ($unit['cardinality'] !== $quantity
                    || $unit['economics']['gross_basis_minor'] > $this->persisted($line, 'sub_total')
                    || $unit['economics']['net_minor'] > $this->nativeNet($line)
                    || $unit['economics']['tax_minor'] > $this->persisted($line, 'tax_total')
                    || $unit['economics']['total_minor'] > $this->persisted($line, 'total')) {
                    throw new OrderActionException('Original unit evidence exceeds native line quantity or original economics.');
                }
                if (isset($state['unit_lines'][$key]) && $state['unit_lines'][$key] !== $sid) {
                    throw new OrderActionException('An original unit key has foreign line correlation.');
                }
                $state['unit_lines'][$key] = $sid;
                $prior = $state['units'][$sid][$key] ?? null;
                if ($prior === null) {
                    foreach ($state['units'][$sid] ?? [] as $other) {
                        if ($other['original']['ordinal'] === $unit['ordinal']) {
                            throw new OrderActionException('An original unit ordinal has been re-keyed.');
                        }
                    }
                    $unseen++;
                    $prior = ['original' => $original, 'slices' => [], 'net' => 0, 'tax' => 0, 'total' => 0];
                } elseif ($prior['original'] !== $original) {
                    throw new OrderActionException('Same-key original unit evidence conflicts with a prior receipt.');
                }
                foreach ($unit['slices'] as $slice) {
                    foreach ($prior['slices'] as $existing) {
                        if ($slice['offset_start_minor'] < $existing['offset_end_minor']
                            && $existing['offset_start_minor'] < $slice['offset_end_minor']) {
                            throw new OrderActionException('Original reserved unit evidence is reused or overlaps another refund.');
                        }
                    }
                    foreach (['net', 'tax', 'total'] as $field) {
                        $prior[$field] = Fingerprint::refundAdd($prior[$field], $slice['economics'][$field.'_minor']);
                        if ($prior[$field] > $original['economics'][$field.'_minor']) {
                            throw new OrderActionException('Refund slices exceed original unit net, tax or total evidence.');
                        }
                    }
                    $prior['slices'][] = $slice;
                }
                $state['units'][$sid][$key] = $prior;
            }
            if ($new && $record['new_unit_delta'] !== $unseen) {
                throw new OrderActionException('The claimed new original-unit delta is stale or contradictory.');
            }
            $state['deltas'][$sid] = Fingerprint::refundAdd($state['deltas'][$sid] ?? 0, $record['new_unit_delta']);
            if (count($state['units'][$sid]) > $this->persisted($line, 'quantity')) {
                throw new OrderActionException('Distinct refunded originals exceed native line quantity.');
            }
            $totals = ['gross_basis_minor' => 0, 'net_minor' => 0, 'tax_minor' => 0, 'total_minor' => 0];
            foreach ($state['units'][$sid] as $unit) {
                foreach ($totals as $field => $sum) {
                    $totals[$field] = Fingerprint::refundAdd($sum, $unit['original']['economics'][$field]);
                }
            }
            if ($totals['gross_basis_minor'] > $this->persisted($line, 'sub_total')
                || $totals['net_minor'] > $this->nativeNet($line)
                || $totals['tax_minor'] > $this->persisted($line, 'tax_total')
                || $totals['total_minor'] > $this->persisted($line, 'total')) {
                throw new OrderActionException('The distinct original unit basis exceeds original native line evidence.');
            }
            if (count($state['units'][$sid]) === $this->persisted($line, 'quantity')
                && ($totals['gross_basis_minor'] !== $this->persisted($line, 'sub_total')
                    || $totals['net_minor'] !== $this->nativeNet($line)
                    || $totals['tax_minor'] !== $this->persisted($line, 'tax_total')
                    || $totals['total_minor'] !== $this->persisted($line, 'total'))) {
                throw new OrderActionException('Complete original unit evidence does not equal its native line basis.');
            }
        }
        foreach ($proof['non_line_amounts'] as $record) {
            $sid = $record['original_order_line_sid'];
            if ($sid !== null) {
                $line = $state['lines']->get($sid);
                if ($line === null || (in_array($record['type'], ['shipping', 'packaging_fee'], true) && $line->type !== 'shipping')) {
                    throw new OrderActionException('Non-line proof has foreign native line correlation.');
                }
            }
            $identity = $record['original_allocation_identity'];
            if (isset($state['allocation_lines'][$identity])) {
                throw new OrderActionException('A non-line allocation reuses merchandise allocation authority.');
            }
            $original = $record;
            unset($original['offset_start_minor'], $original['offset_end_minor'], $original['amount_minor']);
            $prior = $state['non_lines'][$identity] ?? ['original' => $original, 'slices' => []];
            if ($prior['original'] !== $original) {
                throw new OrderActionException('Non-line original allocation evidence conflicts with a prior receipt.');
            }
            foreach ($prior['slices'] as $slice) {
                if ($record['offset_start_minor'] < $slice['offset_end_minor'] && $slice['offset_start_minor'] < $record['offset_end_minor']) {
                    throw new OrderActionException('Original non-line allocation evidence is reused or overlaps.');
                }
            }
            $prior['slices'][] = $record;
            $state['non_lines'][$identity] = $prior;
        }
        // One combined native Shipping row: attribution stays private, with one total bound.
        $nonLineTotals = [];
        foreach ($state['non_lines'] as $allocation) {
            $sid = $allocation['original']['original_order_line_sid'];
            if ($sid === null) {
                continue;
            }
            foreach ($allocation['slices'] as $slice) {
                $nonLineTotals[$sid] = Fingerprint::refundAdd($nonLineTotals[$sid] ?? 0, $slice['amount_minor']);
            }
        }
        foreach ($nonLineTotals as $sid => $amount) {
            $merchandise = 0;
            foreach ($state['units'][$sid] ?? [] as $unit) {
                $merchandise = Fingerprint::refundAdd($merchandise, $unit['total']);
            }
            if (Fingerprint::refundAdd($amount, $merchandise) > $this->persisted($state['lines']->get($sid), 'total')) {
                throw new OrderActionException('Native line and non-line projections exceed their shared original total.');
            }
        }
    }

    private function storedRequest(mixed $proof): FinalizeOrderRefundRequest
    {
        $this->closed($proof, ['contract_version', 'lunar_order_sid', 'transition_kind', 'caller_finalization_identity', 'capture_transaction_identity', 'original_capture', 'compatibility_driver', 'compatibility_reference', 'amount_minor', 'currency', 'source_state_digest_sha256', 'allocation_digest_sha256', 'lines', 'non_line_amounts', 'notify']);
        $capture = $proof['original_capture'];
        $this->closed($capture, ['contract_version', 'lunar_order_sid', 'transition_kind', 'caller_finalization_identity', 'compatibility_driver', 'compatibility_reference', 'amount_minor', 'currency', 'source_state_digest_sha256']);
        foreach ($capture as $field => $value) {
            if ($field === 'amount_minor' ? ! is_int($value) : ! is_string($value)) {
                throw new OrderActionException('Stored original capture has malformed scalar types.');
            }
        }
        $proof['original_capture'] = new FinalizeOrderCaptureRequest(...$capture);

        return new FinalizeOrderRefundRequest(...$proof);
    }

    private function closed(mixed $record, array $keys): void
    {
        if (! is_array($record) || count($record) !== count($keys) || array_diff($keys, array_keys($record)) !== []) {
            throw new OrderActionException('Stored refund receipt has a malformed closed shape.');
        }
    }

    private function persisted($model, string $field): int
    {
        return Fingerprint::nonNegativeInteger($model->getRawOriginal($field), 'The original native '.$field);
    }

    private function nativeNet($line): int
    {
        $total = $this->persisted($line, 'total');
        $tax = $this->persisted($line, 'tax_total');
        if ($tax > $total) {
            throw new OrderActionException('Original native line tax exceeds its total.');
        }

        return $total - $tax;
    }

    private function schedule(Connection $connection, string $orderSid, string $transactionSid, string $claim, bool $pending): void
    {
        if ($pending) {
            $connection->afterCommit(fn () => $this->dispatchClaim($orderSid, $transactionSid, $claim));
        }
    }

    private function dispatchClaim(string $orderSid, string $transactionSid, string $claim): void
    {
        $connection = (new Order)->getConnection();
        $connection->transaction(function () use ($orderSid, $transactionSid, $claim) {
            $order = Order::query()->where('public_id', $orderSid)->lockForUpdate()->first();
            if ($order === null) {
                throw new OrderActionException('The committed refund Order is missing.');
            }
            $state = $this->lockedState($order);
            $receipt = $state['receipts'][$transactionSid] ?? null;
            if ($receipt === null || $receipt['claim']['identity'] !== $claim) {
                throw new OrderActionException('The committed refund eligibility is missing or contradictory.');
            }
            if ($receipt['claim']['acknowledged_at'] !== null) {
                return;
            }
            event(new OrderRefunded($order, $receipt['request']['notify']));
            $transaction = $state['transactions']->firstWhere('public_id', $transactionSid);
            $meta = $transaction->meta->getArrayCopy();
            $meta['order_refund_finalization']['claim']['acknowledged_at'] = now('UTC')->format('Y-m-d\TH:i:s.u\Z');
            $transaction->forceFill(['meta' => $meta])->saveQuietly();
        });
    }

    private function result(Order $order, Transaction $transaction, FinalizeOrderRefundRequest $request, string $claim, bool $created, bool $pending): FinalizeOrderRefundResult
    {
        return new FinalizeOrderRefundResult(
            lunar_order_sid: $order->public_id, transition_kind: $request->transition_kind,
            caller_finalization_identity: $request->caller_finalization_identity,
            transaction_identity: $transaction->public_id,
            transaction_created: $created, transaction_replayed: ! $created,
            payment_status: (string) $order->payment_status,
            order_refunded_claim_identity: $claim, order_refunded_claim_pending: $pending,
        );
    }
}
