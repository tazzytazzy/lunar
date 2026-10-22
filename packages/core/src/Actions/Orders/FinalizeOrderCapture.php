<?php

namespace Lunar\Core\Actions\Orders;

use Lunar\Core\Contracts\Actions\Orders\FinalizesOrderCapture;
use Lunar\Core\Contracts\Actions\Orders\ResolvesPaymentStatus;
use Lunar\Core\DataObjects\FinalizeOrderCaptureRequest;
use Lunar\Core\DataObjects\FinalizeOrderCaptureResult;
use Lunar\Core\Exceptions\OrderActionException;
use Lunar\Core\Models\Order;
use Lunar\Core\Models\Transaction;
use Lunar\Core\Support\OrderFinalizationFingerprint;

final class FinalizeOrderCapture implements FinalizesOrderCapture
{
    public function __construct(
        private readonly ResolvesPaymentStatus $resolvePaymentStatus,
    ) {}

    public function execute(
        FinalizeOrderCaptureRequest $request,
    ): FinalizeOrderCaptureResult {
        $this->validateRequest($request);
        $fingerprint = OrderFinalizationFingerprint::capture($request);
        $connection = (new Order)->getConnection();

        return $connection->transaction(function () use ($request, $fingerprint): FinalizeOrderCaptureResult {
            /** @var Order|null $order */
            $order = Order::query()
                ->where('public_id', $request->lunar_order_sid)
                ->lockForUpdate()
                ->first();

            if ($order === null) {
                throw new OrderActionException('The Lunar order does not exist.');
            }

            if (OrderFinalizationFingerprint::hasPlacementWriteoff($order)) {
                throw new OrderActionException('An approved-writeoff order cannot be collected.');
            }

            /** @var Transaction|null $existing */
            $existing = $order->transactions()
                ->where('finalization_transition_kind', $request->transition_kind)
                ->where('caller_finalization_identity', $request->caller_finalization_identity)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                return $this->replay($order, $existing, $request, $fingerprint);
            }

            $this->assertOrderEligible($order, $request);
            $capturedTotal = $this->capturedTotal($order);

            if ($request->amount_minor > $this->checkedSubtract(
                OrderFinalizationFingerprint::nonNegativeInteger($order->getRawOriginal('total'), 'The order total'),
                $capturedTotal,
            )) {
                throw new OrderActionException('The capture amount exceeds the remaining successful-capture capacity.');
            }

            /** @var Transaction $transaction */
            $transaction = $order->transactions()->createQuietly([
                'success' => true,
                'type' => 'capture',
                'driver' => $request->compatibility_driver,
                'amount' => $request->amount_minor,
                'reference' => $request->compatibility_reference,
                'status' => 'succeeded',
                'captured_at' => now(),
                'finalization_transition_kind' => $request->transition_kind,
                'caller_finalization_identity' => $request->caller_finalization_identity,
                'source_state_digest_sha256' => $request->source_state_digest_sha256,
                'finalization_fingerprint_sha256' => $fingerprint,
            ]);

            $paymentStatus = $this->resolvePaymentStatus->execute($order);
            $order->forceFill(['payment_status' => $paymentStatus])->saveQuietly();
            $order->refresh();

            return new FinalizeOrderCaptureResult(
                lunar_order_sid: $request->lunar_order_sid,
                transition_kind: $request->transition_kind,
                caller_finalization_identity: $request->caller_finalization_identity,
                transaction_identity: $transaction->public_id,
                transaction_created: true,
                transaction_replayed: false,
                payment_status: (string) $order->payment_status,
            );
        });
    }

    private function validateRequest(FinalizeOrderCaptureRequest $request): void
    {
        OrderFinalizationFingerprint::assertCommonRequest(
            contractVersion: $request->contract_version,
            lunarOrderSid: $request->lunar_order_sid,
            transitionKind: $request->transition_kind,
            expectedTransitionKind: OrderFinalizationFingerprint::CAPTURE_TRANSITION,
            callerFinalizationIdentity: $request->caller_finalization_identity,
            currency: $request->currency,
            sourceStateDigestSha256: $request->source_state_digest_sha256,
        );

        if ($request->compatibility_driver === '' || strlen($request->compatibility_driver) > 255) {
            throw new OrderActionException('The compatibility driver must be non-empty and at most 255 bytes.');
        }

        if ($request->compatibility_reference === '' || strlen($request->compatibility_reference) > 255) {
            throw new OrderActionException('The compatibility reference must be non-empty and at most 255 bytes.');
        }

        if ($request->amount_minor <= 0) {
            throw new OrderActionException('The capture amount must be a positive PHP integer.');
        }
    }

    private function assertOrderEligible(Order $order, FinalizeOrderCaptureRequest $request): void
    {
        $total = OrderFinalizationFingerprint::nonNegativeInteger($order->getRawOriginal('total'), 'The order total');

        if ($order->isCancelled() || $order->isClosed()) {
            throw new OrderActionException('A cancelled or closed order cannot be captured.');
        }

        if ($total <= 0) {
            throw new OrderActionException('A capture requires a positive order total.');
        }

        if (! OrderFinalizationFingerprint::equals($order->currency_code, $request->currency)) {
            throw new OrderActionException('The capture currency does not match the order currency.');
        }
    }

    private function capturedTotal(Order $order): int
    {
        $capturedTotal = 0;

        /** @var Transaction $transaction */
        foreach ($order->transactions()->lockForUpdate()->get() as $transaction) {
            $amount = OrderFinalizationFingerprint::nonNegativeInteger(
                $transaction->getRawOriginal('amount'),
                'A persisted transaction amount',
            );

            if ($transaction->type !== 'capture' || ! $transaction->success) {
                continue;
            }

            if ($capturedTotal > PHP_INT_MAX - $amount) {
                throw new OrderActionException('Successful capture amounts exceed the PHP integer range.');
            }

            $capturedTotal += $amount;
        }

        return $capturedTotal;
    }

    private function checkedSubtract(int $total, int $captured): int
    {
        if ($captured > $total) {
            throw new OrderActionException('Successful captures exceed the order total.');
        }

        return $total - $captured;
    }

    private function replay(
        Order $order,
        Transaction $transaction,
        FinalizeOrderCaptureRequest $request,
        string $fingerprint,
    ): FinalizeOrderCaptureResult {
        $storedAmount = OrderFinalizationFingerprint::nonNegativeInteger(
            $transaction->getRawOriginal('amount'),
            'The persisted finalization transaction amount',
        );

        $matches = OrderFinalizationFingerprint::equals((string) $transaction->finalization_transition_kind, $request->transition_kind)
            && OrderFinalizationFingerprint::equals((string) $transaction->caller_finalization_identity, $request->caller_finalization_identity)
            && OrderFinalizationFingerprint::equals((string) $transaction->driver, $request->compatibility_driver)
            && OrderFinalizationFingerprint::equals((string) $transaction->reference, $request->compatibility_reference)
            && $storedAmount === $request->amount_minor
            && OrderFinalizationFingerprint::equals($order->currency_code, $request->currency)
            && OrderFinalizationFingerprint::equals((string) $transaction->source_state_digest_sha256, $request->source_state_digest_sha256)
            && OrderFinalizationFingerprint::equals((string) $transaction->finalization_fingerprint_sha256, $fingerprint);

        if (! $matches || $transaction->type !== 'capture' || ! $transaction->success || $transaction->status !== 'succeeded') {
            throw new OrderActionException('The caller finalization identity conflicts with an existing capture.');
        }

        return new FinalizeOrderCaptureResult(
            lunar_order_sid: $request->lunar_order_sid,
            transition_kind: $request->transition_kind,
            caller_finalization_identity: $request->caller_finalization_identity,
            transaction_identity: $transaction->public_id,
            transaction_created: false,
            transaction_replayed: true,
            payment_status: (string) $order->payment_status,
        );
    }
}
