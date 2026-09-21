<?php

namespace Lunar\Core\Orders;

use Lunar\Core\Contracts\OrderPlacedEventDispatcher as OrderPlacedEventDispatcherContract;
use Lunar\Core\Events\Orders\OrderPlaced;
use Lunar\Core\Exceptions\OrderActionException;
use Lunar\Core\Models\Order;
use Lunar\Core\Support\OrderFinalizationFingerprint;

final class OrderPlacedEventDispatcher implements OrderPlacedEventDispatcherContract
{
    public function dispatch(
        string $lunarOrderSid,
        string $orderPlacedClaimIdentity,
    ): void {
        $connection = (new Order)->getConnection();

        $connection->transaction(function () use ($lunarOrderSid, $orderPlacedClaimIdentity): void {
            /** @var Order|null $order */
            $order = Order::query()
                ->where('public_id', $lunarOrderSid)
                ->lockForUpdate()
                ->first();

            if ($order === null) {
                throw new OrderActionException('The Lunar order for the placement claim does not exist.');
            }

            if (! OrderFinalizationFingerprint::equals(
                (string) $order->order_placed_claim_identity,
                $orderPlacedClaimIdentity,
            )) {
                throw new OrderActionException('The order placement claim identity does not match the stored claim.');
            }

            if ($order->order_placed_claim_dispatched_at !== null) {
                return;
            }

            if (! $order->isPlaced()
                || $order->placement_finalization_identity === null
                || $order->placement_fingerprint_sha256 === null) {
                throw new OrderActionException('The order placement claim is not backed by valid placement state.');
            }

            OrderPlaced::dispatch($order, $orderPlacedClaimIdentity);

            $order->forceFill([
                'order_placed_claim_dispatched_at' => now(),
            ])->saveQuietly();
        });
    }
}
