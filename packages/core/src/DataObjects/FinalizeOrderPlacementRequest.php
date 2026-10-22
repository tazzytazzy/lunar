<?php

namespace Lunar\Core\DataObjects;

final readonly class FinalizeOrderPlacementRequest
{
    public function __construct(
        public string $contract_version,
        public string $lunar_order_sid,
        public string $transition_kind,
        public string $caller_finalization_identity,
        public string $source_state_digest_sha256,
        public int $order_total_minor,
        public string $currency,
        public ?FinalizeOrderCaptureRequest $capture,
        public ?string $zero_total_proof_sha256,
        public ?int $approved_writeoff_amount_minor = null,
        public ?string $approved_writeoff_proof_sha256 = null,
    ) {}
}
