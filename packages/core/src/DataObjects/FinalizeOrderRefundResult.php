<?php

namespace Lunar\Core\DataObjects;

final readonly class FinalizeOrderRefundResult
{
    public function __construct(
        public string $lunar_order_sid,
        public string $transition_kind,
        public string $caller_finalization_identity,
        public string $transaction_identity,
        public bool $transaction_created,
        public bool $transaction_replayed,
        public string $payment_status,
        public string $order_refunded_claim_identity,
        // A read snapshot; this does not assure external notification delivery.
        public bool $order_refunded_claim_pending,
    ) {}
}
