<?php

namespace Lunar\Core\Actions\Orders;

use Carbon\CarbonImmutable;
use Lunar\Core\Contracts\Actions\Orders\FinalizesOrderCapture;
use Lunar\Core\Contracts\Actions\Orders\FinalizesOrderPlacement;
use Lunar\Core\Contracts\Actions\Orders\ResolvesPaymentStatus;
use Lunar\Core\Contracts\OrderPlacedEventDispatcher;
use Lunar\Core\DataObjects\FinalizeOrderCaptureRequest;
use Lunar\Core\DataObjects\FinalizeOrderPlacementRequest;
use Lunar\Core\DataObjects\FinalizeOrderPlacementResult;
use Lunar\Core\Exceptions\OrderActionException;
use Lunar\Core\Models\Order;
use Lunar\Core\Models\Transaction;
use Lunar\Core\States\Order\Payment\Paid;
use Lunar\Core\Support\OrderFinalizationFingerprint;

final class FinalizeOrderPlacement implements FinalizesOrderPlacement
{
    public function __construct(
        private readonly FinalizesOrderCapture $finalizeOrderCapture,
        private readonly ResolvesPaymentStatus $resolvePaymentStatus,
        private readonly OrderPlacedEventDispatcher $orderPlacedEventDispatcher,
    ) {}

    public function execute(
        FinalizeOrderPlacementRequest $request,
    ): FinalizeOrderPlacementResult {
        $this->validateRequest($request);
        $fingerprint = OrderFinalizationFingerprint::placement($request);
        $claimIdentity = OrderFinalizationFingerprint::orderPlacedClaim(
            $request->lunar_order_sid,
            $request->transition_kind,
            $request->caller_finalization_identity,
        );
        $connection = (new Order)->getConnection();

        return $connection->transaction(function () use (
            $request,
            $fingerprint,
            $claimIdentity,
            $connection,
        ): FinalizeOrderPlacementResult {
            /** @var Order|null $order */
            $order = Order::query()
                ->where('public_id', $request->lunar_order_sid)
                ->lockForUpdate()
                ->first();

            if ($order === null) {
                throw new OrderActionException('The Lunar order does not exist.');
            }

            if ($order->placement_finalization_identity !== null) {
                $result = $this->replay($order, $request, $fingerprint, $claimIdentity);
                $this->dispatchAfterCommitWhenPending($order, $connection);

                return $result;
            }

            $this->assertOrderEligible($order, $request);
            $this->assertTransactionLedger($order, $request->approved_writeoff_amount_minor !== null);

            $captureResult = null;
            $placementTransactionId = null;
            $zeroTotalProof = null;

            if ($request->capture !== null) {
                if ($order->captures()->whereSuccess(true)->exists()) {
                    throw new OrderActionException('Paid placement requires an order with no prior successful capture.');
                }

                $captureResult = $this->finalizeOrderCapture->execute($request->capture);

                if ($captureResult->payment_status !== 'paid') {
                    throw new OrderActionException('Paid placement must resolve the order payment status to paid.');
                }

                /** @var Transaction|null $captureTransaction */
                $captureTransaction = $order->transactions()
                    ->where('public_id', $captureResult->transaction_identity)
                    ->lockForUpdate()
                    ->first();

                if ($captureTransaction === null) {
                    throw new OrderActionException('The finalized capture transaction could not be linked to placement.');
                }

                $placementTransactionId = $captureTransaction->getKey();
            } elseif ($request->order_total_minor === 0) {
                if ($order->captures()->whereSuccess(true)->exists()) {
                    throw new OrderActionException('Zero-total placement forbids a prior successful capture.');
                }

                $paymentStatus = $this->resolvePaymentStatus->execute($order);

                if ($paymentStatus !== Paid::class) {
                    throw new OrderActionException('Zero-total placement must resolve the order payment status to paid.');
                }

                $order->forceFill(['payment_status' => $paymentStatus])->saveQuietly();
                $zeroTotalProof = $request->zero_total_proof_sha256;
            }

            $placedAt = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');

            $order->newModelQuery()->whereKey($order->getKey())->toBase()->update([
                'placed_at' => $placedAt,
                'placement_transition_kind' => $request->transition_kind,
                'placement_finalization_identity' => $request->caller_finalization_identity,
                'placement_source_state_digest_sha256' => $request->source_state_digest_sha256,
                'placement_fingerprint_sha256' => $fingerprint,
                'placement_transaction_id' => $placementTransactionId,
                'placement_zero_total_proof_sha256' => $zeroTotalProof,
                'placement_writeoff_amount_minor' => $request->approved_writeoff_amount_minor,
                'placement_writeoff_proof_sha256' => $request->approved_writeoff_proof_sha256,
                'order_placed_claim_identity' => $claimIdentity,
                'order_placed_claim_dispatched_at' => null,
                'updated_at' => now(),
            ]);

            $order->refresh();

            if ($request->approved_writeoff_amount_minor !== null) {
                OrderFinalizationFingerprint::assertPlacementWriteoff($order);
                $paymentStatus = $this->resolvePaymentStatus->execute($order);
                if ($paymentStatus !== Paid::class) {
                    throw new OrderActionException('Approved-writeoff placement must resolve payment status to paid.');
                }
                $order->forceFill(['payment_status' => $paymentStatus])->saveQuietly();
            }

            $this->dispatchAfterCommitWhenPending($order, $connection);

            return new FinalizeOrderPlacementResult(
                lunar_order_sid: $request->lunar_order_sid,
                transition_kind: $request->transition_kind,
                caller_finalization_identity: $request->caller_finalization_identity,
                placed_at_utc: $this->placedAtUtc($order),
                transaction_identity: $captureResult?->transaction_identity,
                transaction_created: $captureResult?->transaction_created ?? false,
                transaction_replayed: $captureResult?->transaction_replayed ?? false,
                zero_total_proof_sha256: $zeroTotalProof,
                order_placed_claim_identity: $claimIdentity,
                placement_replayed: false,
                approved_writeoff_amount_minor: $request->approved_writeoff_amount_minor,
                approved_writeoff_proof_sha256: $request->approved_writeoff_proof_sha256,
            );
        });
    }

    private function validateRequest(FinalizeOrderPlacementRequest $request): void
    {
        OrderFinalizationFingerprint::assertCommonRequest(
            contractVersion: $request->contract_version,
            lunarOrderSid: $request->lunar_order_sid,
            transitionKind: $request->transition_kind,
            expectedTransitionKind: OrderFinalizationFingerprint::PLACEMENT_TRANSITION,
            callerFinalizationIdentity: $request->caller_finalization_identity,
            currency: $request->currency,
            sourceStateDigestSha256: $request->source_state_digest_sha256,
        );

        if ($request->order_total_minor < 0) {
            throw new OrderActionException('The placement total must be a non-negative PHP integer.');
        }

        if ($request->approved_writeoff_amount_minor !== null || $request->approved_writeoff_proof_sha256 !== null) {
            if ($request->capture !== null || $request->zero_total_proof_sha256 !== null
                || $request->order_total_minor <= 0
                || $request->approved_writeoff_amount_minor !== $request->order_total_minor) {
                throw new OrderActionException('Approved-writeoff placement requires the exact positive total and forbids capture or zero-total proof.');
            }
            OrderFinalizationFingerprint::assertSha256($request->approved_writeoff_proof_sha256, 'The approved writeoff proof');

            return;
        }

        if ($request->capture !== null) {
            if (! OrderFinalizationFingerprint::equals($request->capture->lunar_order_sid, $request->lunar_order_sid)) {
                throw new OrderActionException('The nested capture Lunar order SID must match the placement order SID.');
            }

            $this->validateNestedCapture($request->capture);
        }

        if ($request->order_total_minor === 0) {
            if ($request->capture !== null) {
                throw new OrderActionException('Zero-total placement cannot include a capture.');
            }

            OrderFinalizationFingerprint::assertSha256(
                $request->zero_total_proof_sha256,
                'The zero-total proof',
            );

            return;
        }

        if ($request->capture === null || $request->zero_total_proof_sha256 !== null) {
            throw new OrderActionException('Paid placement requires one capture and forbids a zero-total proof.');
        }
    }

    private function validateNestedCapture(FinalizeOrderCaptureRequest $capture): void
    {
        OrderFinalizationFingerprint::assertCommonRequest(
            contractVersion: $capture->contract_version,
            lunarOrderSid: $capture->lunar_order_sid,
            transitionKind: $capture->transition_kind,
            expectedTransitionKind: OrderFinalizationFingerprint::CAPTURE_TRANSITION,
            callerFinalizationIdentity: $capture->caller_finalization_identity,
            currency: $capture->currency,
            sourceStateDigestSha256: $capture->source_state_digest_sha256,
        );

        if ($capture->compatibility_driver === '' || strlen($capture->compatibility_driver) > 255
            || $capture->compatibility_reference === '' || strlen($capture->compatibility_reference) > 255
            || $capture->amount_minor <= 0) {
            throw new OrderActionException('The nested capture is invalid.');
        }
    }

    private function assertOrderEligible(Order $order, FinalizeOrderPlacementRequest $request): void
    {
        if (OrderFinalizationFingerprint::hasPlacementWriteoff($order)) {
            throw new OrderActionException('An unplaced order cannot carry placement writeoff provenance.');
        }

        $storedTotal = OrderFinalizationFingerprint::nonNegativeInteger(
            $order->getRawOriginal('total'),
            'The order total',
        );

        if (! $order->isDraft() || ! $order->isOpen() || $order->isCancelled()) {
            throw new OrderActionException('Only an open, non-cancelled draft order may be placed.');
        }

        if ($storedTotal !== $request->order_total_minor) {
            throw new OrderActionException('The placement total does not match the locked order total.');
        }

        if (! OrderFinalizationFingerprint::equals($order->currency_code, $request->currency)) {
            throw new OrderActionException('The placement currency does not match the locked order currency.');
        }

        if ($request->capture !== null
            && ($request->capture->amount_minor !== $storedTotal
                || ! OrderFinalizationFingerprint::equals($request->capture->currency, $order->currency_code))) {
            throw new OrderActionException('Paid placement requires an exact-total capture in the order currency.');
        }
    }

    private function assertTransactionLedger(Order $order, bool $forbidSuccessfulCollection = false): void
    {
        /** @var Transaction $transaction */
        foreach ($order->transactions()->lockForUpdate()->get() as $transaction) {
            OrderFinalizationFingerprint::nonNegativeInteger(
                $transaction->getRawOriginal('amount'),
                'A persisted transaction amount',
            );
            if ($forbidSuccessfulCollection && $transaction->success
                && in_array($transaction->type, ['intent', 'capture', 'refund'], true)) {
                throw new OrderActionException('Approved-writeoff placement forbids successful intent, capture or refund authority.');
            }
        }
    }

    private function replay(
        Order $order,
        FinalizeOrderPlacementRequest $request,
        string $fingerprint,
        string $claimIdentity,
    ): FinalizeOrderPlacementResult {
        $matches = OrderFinalizationFingerprint::equals((string) $order->placement_transition_kind, $request->transition_kind)
            && OrderFinalizationFingerprint::equals((string) $order->placement_finalization_identity, $request->caller_finalization_identity)
            && OrderFinalizationFingerprint::equals((string) $order->placement_source_state_digest_sha256, $request->source_state_digest_sha256)
            && OrderFinalizationFingerprint::equals((string) $order->placement_fingerprint_sha256, $fingerprint)
            && OrderFinalizationFingerprint::equals((string) $order->order_placed_claim_identity, $claimIdentity)
            && OrderFinalizationFingerprint::nonNegativeInteger($order->getRawOriginal('total'), 'The order total') === $request->order_total_minor
            && OrderFinalizationFingerprint::equals($order->currency_code, $request->currency)
            && $order->isPlaced();

        if (! $matches) {
            throw new OrderActionException('The order has already been placed with a conflicting finalization identity.');
        }

        $transactionIdentity = null;
        $transactionReplayed = false;
        $storedProof = $order->placement_zero_total_proof_sha256;

        if ($request->approved_writeoff_amount_minor !== null) {
            OrderFinalizationFingerprint::assertPlacementWriteoff($order);
            if ($order->placement_writeoff_amount_minor !== $request->approved_writeoff_amount_minor
                || ! OrderFinalizationFingerprint::equals((string) $order->placement_writeoff_proof_sha256, (string) $request->approved_writeoff_proof_sha256)) {
                throw new OrderActionException('The stored writeoff placement conflicts with the replay request.');
            }
        } elseif (OrderFinalizationFingerprint::hasPlacementWriteoff($order)) {
            throw new OrderActionException('The stored placement writeoff conflicts with the replay request.');
        } elseif ($request->capture !== null) {
            if ($order->placement_transaction_id === null || $storedProof !== null) {
                throw new OrderActionException('The stored paid placement state is invalid.');
            }

            /** @var Transaction|null $transaction */
            $transaction = $order->transactions()
                ->whereKey($order->placement_transaction_id)
                ->lockForUpdate()
                ->first();

            if ($transaction === null
                || ! OrderFinalizationFingerprint::equals((string) $transaction->finalization_fingerprint_sha256, OrderFinalizationFingerprint::capture($request->capture))) {
                throw new OrderActionException('The stored paid placement transaction conflicts with the replay request.');
            }

            $transactionIdentity = $transaction->public_id;
            $transactionReplayed = true;
        } elseif ($order->placement_transaction_id !== null
            || ! OrderFinalizationFingerprint::equals((string) $storedProof, (string) $request->zero_total_proof_sha256)) {
            throw new OrderActionException('The stored zero-total placement state conflicts with the replay request.');
        }

        return new FinalizeOrderPlacementResult(
            lunar_order_sid: $request->lunar_order_sid,
            transition_kind: $request->transition_kind,
            caller_finalization_identity: $request->caller_finalization_identity,
            placed_at_utc: $this->placedAtUtc($order),
            transaction_identity: $transactionIdentity,
            transaction_created: false,
            transaction_replayed: $transactionReplayed,
            zero_total_proof_sha256: $storedProof,
            order_placed_claim_identity: $claimIdentity,
            placement_replayed: true,
            approved_writeoff_amount_minor: $order->placement_writeoff_amount_minor,
            approved_writeoff_proof_sha256: $order->placement_writeoff_proof_sha256,
        );
    }

    private function dispatchAfterCommitWhenPending(Order $order, $connection): void
    {
        if ($order->order_placed_claim_dispatched_at !== null) {
            return;
        }

        $lunarOrderSid = $order->public_id;
        $claimIdentity = (string) $order->order_placed_claim_identity;

        $connection->afterCommit(fn () => $this->orderPlacedEventDispatcher->dispatch(
            $lunarOrderSid,
            $claimIdentity,
        ));
    }

    private function placedAtUtc(Order $order): string
    {
        $stored = $order->getRawOriginal('placed_at');

        if (! is_string($stored) || $stored === '') {
            throw new OrderActionException('The stored placement timestamp is invalid.');
        }

        $format = str_contains($stored, '.') ? 'Y-m-d H:i:s.u' : 'Y-m-d H:i:s';
        $placedAt = CarbonImmutable::createFromFormat($format, $stored, 'UTC');

        if ($placedAt === false) {
            throw new OrderActionException('The stored placement timestamp is invalid.');
        }

        return $placedAt->format('Y-m-d\TH:i:s.u\Z');
    }
}
