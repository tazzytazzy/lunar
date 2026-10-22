<?php

namespace Lunar\Core\DataObjects;

final readonly class FinalizeOrderPlacementResult
{
    public function __construct(
        public string $lunar_order_sid,
        public string $transition_kind,
        public string $caller_finalization_identity,
        public string $placed_at_utc,
        public ?string $transaction_identity,
        public bool $transaction_created,
        public bool $transaction_replayed,
        public ?string $zero_total_proof_sha256,
        public string $order_placed_claim_identity,
        public bool $placement_replayed,
        public ?int $approved_writeoff_amount_minor = null,
        public ?string $approved_writeoff_proof_sha256 = null,
    ) {}
}
