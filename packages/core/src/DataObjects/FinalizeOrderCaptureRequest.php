<?php

namespace Lunar\Core\DataObjects;

final readonly class FinalizeOrderCaptureRequest
{
    public function __construct(
        public string $contract_version,
        public string $lunar_order_sid,
        public string $transition_kind,
        public string $caller_finalization_identity,
        public string $compatibility_driver,
        public string $compatibility_reference,
        public int $amount_minor,
        public string $currency,
        public string $source_state_digest_sha256,
    ) {}
}
