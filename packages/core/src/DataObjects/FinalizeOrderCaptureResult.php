<?php

namespace Lunar\Core\DataObjects;

final readonly class FinalizeOrderCaptureResult
{
    public function __construct(
        public string $lunar_order_sid,
        public string $transition_kind,
        public string $caller_finalization_identity,
        public string $transaction_identity,
        public bool $transaction_created,
        public bool $transaction_replayed,
        public string $payment_status,
    ) {}
}
