<?php

namespace Lunar\Core\Console\Commands\Orders;

use Illuminate\Console\Command;
use Lunar\Core\Contracts\OrderPlacedEventDispatcher;
use Lunar\Core\Models\Order;

final class DispatchPendingOrderPlacedEvents extends Command
{
    protected $signature = 'lunar:orders:dispatch-pending-placed-events';

    protected $description = 'Dispatch pending provider-free OrderPlaced claims';

    public function __construct(
        private readonly OrderPlacedEventDispatcher $orderPlacedEventDispatcher,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        Order::query()
            ->whereNotNull('placed_at')
            ->whereNotNull('order_placed_claim_identity')
            ->whereNull('order_placed_claim_dispatched_at')
            ->orderBy('id')
            ->select(['id', 'public_id', 'order_placed_claim_identity'])
            ->chunkById(100, function ($orders): void {
                /** @var Order $order */
                foreach ($orders as $order) {
                    $this->orderPlacedEventDispatcher->dispatch(
                        $order->public_id,
                        (string) $order->order_placed_claim_identity,
                    );
                }
            });

        return self::SUCCESS;
    }
}
