<?php

namespace Lunar\Core\DataObjects;

use Lunar\Core\Exceptions\OrderActionException;

/**
 * Closed proof records (all keys required, no aliases). Money and counts are
 * actual PHP integers. Offsets are half-open original net-minor-unit intervals.
 * Every slice carries its exact economics; no tax or price is calculated here.
 *
 * @phpstan-type Economics array{gross_basis_minor: int, line_discount_minor: int,
 *   allocated_order_discount_minor: int, condition_deduction_minor: int,
 *   net_minor: int, tax_minor: int, total_minor: int}
 * @phpstan-type Slice array{original_allocation_identity: string,
 *   offset_start_minor: int, offset_end_minor: int, economics: Economics}
 * @phpstan-type Unit array{unit_key: string, original_order_sid: string,
 *   original_order_line_sid: string, original_allocation_identity: string,
 *   ordinal: int, cardinality: int, economics: Economics, slices: list<Slice>}
 * @phpstan-type Line array{original_order_line_sid: string,
 *   original_allocation_identity: string, quantity: int, economics: Economics,
 *   new_unit_delta: int, units: list<Unit>}
 * @phpstan-type NonLine array{type: 'shipping'|'packaging_fee'|'return_postage'|'subscription_service_period'|'approved_adjustment',
 *   original_allocation_identity: string, original_order_sid: string,
 *   original_order_line_sid: string|null, service_period_identity: string|null,
 *   original_amount_minor: int, offset_start_minor: int, offset_end_minor: int,
 *   amount_minor: int}
 */
final readonly class FinalizeOrderRefundRequest
{
    public string $contract_version;
    public string $lunar_order_sid;
    public string $transition_kind;
    public string $caller_finalization_identity;
    public string $capture_transaction_identity;
    public FinalizeOrderCaptureRequest $original_capture;
    public string $compatibility_driver;
    public string $compatibility_reference;
    public int $amount_minor;
    public string $currency;
    public string $source_state_digest_sha256;
    public string $allocation_digest_sha256;
    /** @var list<Line> */
    public array $lines;
    /** @var list<NonLine> */
    public array $non_line_amounts;
    public bool $notify;

    // mixed parameters prevent weak PHP callers from coercing strings/floats/bools.
    public function __construct(
        mixed $contract_version,
        mixed $lunar_order_sid,
        mixed $transition_kind,
        mixed $caller_finalization_identity,
        mixed $capture_transaction_identity,
        mixed $original_capture,
        mixed $compatibility_driver,
        mixed $compatibility_reference,
        mixed $amount_minor,
        mixed $currency,
        mixed $source_state_digest_sha256,
        mixed $allocation_digest_sha256,
        mixed $lines,
        mixed $non_line_amounts,
        mixed $notify,
    ) {
        foreach (compact(
            'contract_version', 'lunar_order_sid', 'transition_kind', 'caller_finalization_identity',
            'capture_transaction_identity', 'original_capture', 'compatibility_driver', 'compatibility_reference',
            'amount_minor', 'currency', 'source_state_digest_sha256', 'allocation_digest_sha256',
            'lines', 'non_line_amounts', 'notify',
        ) as $name => $value) {
            $valid = match ($name) {
                'amount_minor' => is_int($value),
                'notify' => is_bool($value),
                'lines', 'non_line_amounts' => is_array($value),
                'original_capture' => $value instanceof FinalizeOrderCaptureRequest,
                default => is_string($value),
            };

            if (! $valid) {
                throw new OrderActionException("The refund {$name} has an invalid PHP type.");
            }

            $this->{$name} = $value;
        }
    }
}
