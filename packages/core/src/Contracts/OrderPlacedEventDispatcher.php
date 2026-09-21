<?php

namespace Lunar\Core\Contracts;

interface OrderPlacedEventDispatcher
{
    public function dispatch(
        string $lunarOrderSid,
        string $orderPlacedClaimIdentity,
    ): void;
}
