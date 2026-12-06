<?php

namespace Lunar\Core\Actions\Orders;

use Illuminate\Database\Eloquent\Collection;
use Lunar\Core\Contracts\Actions\Orders\CapturesOrder;
use Lunar\Core\DataObjects\PaymentCapture;
use Lunar\Core\Exceptions\OrderActionException;
use Lunar\Core\Models\Order;
use Lunar\Core\Models\Transaction;
use Lunar\Core\Support\OrderFinalizationFingerprint;

/**
 * Capture a pending payment intent against an order.
 *
 * Validates the requested amount, then dispatches the capture through the
 * underlying transaction's payment driver. Returns the driver's
 * `PaymentCapture` result unchanged.
 */
class CaptureOrder implements CapturesOrder
{
    /**
     * Major-unit amount (decimal) to capture. Converted to minor units using
     * the order's currency factor before being handed to the driver.
     */
    public function execute(
        Order $order,
        int|string $transactionId,
        float|int|string $amount,
    ): PaymentCapture {
        [$transaction, $minorAmount] = $order->getConnection()->transaction(function () use ($order, $transactionId, $amount): array {
            /** @var Order $current */
            $current = $order->newModelQuery()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            if (OrderFinalizationFingerprint::hasPlacementWriteoff($current)) {
                throw new OrderActionException('An approved-writeoff order cannot be collected.');
            }

            /** @var Transaction $transaction */
            $transaction = $current->transactions()->whereKey($transactionId)->lockForUpdate()->firstOrFail();

            if ($transaction->type !== 'intent' || ! $transaction->success) {
                throw new OrderActionException('Transaction is not a successful payment intent and cannot be captured.');
            }

            if ($current->transactions()->whereType('capture')->whereSuccess(true)->exists()) {
                throw new OrderActionException('Order has already been captured.');
            }

            $minorAmount = (int) bcmul((string) $amount, (string) $current->currency->factor);

            if ($minorAmount <= 0) {
                throw new OrderActionException('Capture amount must be greater than zero.');
            }

            if ($minorAmount > $transaction->amount) {
                throw new OrderActionException('Capture amount exceeds the transaction amount.');
            }

            return [$transaction, $minorAmount];
        });

        if ($order->getConnection()->transactionLevel() !== 0) {
            throw new OrderActionException('Legacy capture requires an outside-transaction provider boundary.');
        }

        return $transaction->capture($minorAmount);
    }

    /**
     * Whether any capture is possible against the order — i.e. there is at
     * least one successful intent transaction and no successful capture yet.
     */
    public static function canRun(Order $order): bool
    {
        return $order->getConnection()->transaction(function () use ($order): bool {
            /** @var Order|null $current */
            $current = $order->newModelQuery()->whereKey($order->getKey())->lockForUpdate()->first();
            if ($current === null || OrderFinalizationFingerprint::hasPlacementWriteoff($current)) {
                return false;
            }

            if (self::intents($current)->isEmpty()) {
                return false;
            }

            return ! $current->transactions()->whereType('capture')->whereSuccess(true)->exists();
        });
    }

    /**
     * Successful payment-intent transactions for an order.
     *
     * @return Collection<int, Transaction>
     */
    public static function intents(Order $order): Collection
    {
        /** @var Order $order */
        /** @var Collection<int, Transaction> $intents */
        $intents = $order->transactions()->whereType('intent')->whereSuccess(true)->get();

        return $intents;
    }
}
