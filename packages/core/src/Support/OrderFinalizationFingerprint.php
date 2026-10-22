<?php

namespace Lunar\Core\Support;

use Lunar\Core\DataObjects\FinalizeOrderCaptureRequest;
use Lunar\Core\DataObjects\FinalizeOrderPlacementRequest;
use Lunar\Core\DataObjects\FinalizeOrderRefundRequest;
use Lunar\Core\Exceptions\OrderActionException;
use Lunar\Core\Models\Order;

final class OrderFinalizationFingerprint
{
    public const CONTRACT_VERSION = 'tc-lunar-semantic-v1';

    public const CAPTURE_TRANSITION = 'order_capture';

    public const PLACEMENT_TRANSITION = 'order_placement';

    public const REFUND_TRANSITION = 'order_refund';

    public const REFUND_RECEIPT_VERSION = 'lunar_order_refund_receipt_v1';

    private const ECONOMICS = [
        'gross_basis_minor', 'line_discount_minor', 'allocated_order_discount_minor',
        'condition_deduction_minor', 'net_minor', 'tax_minor', 'total_minor',
    ];

    /** Immutable normalized request, also stored verbatim in the private receipt. */
    public static function refundRequest(FinalizeOrderRefundRequest $request): array
    {
        self::assertCommonRequest(
            $request->contract_version, $request->lunar_order_sid, $request->transition_kind,
            self::REFUND_TRANSITION, $request->caller_finalization_identity,
            $request->currency, $request->source_state_digest_sha256,
        );
        self::refundSid($request->capture_transaction_identity);
        self::assertSha256($request->allocation_digest_sha256, 'The allocation digest');
        $capture = $request->original_capture;
        self::assertCommonRequest(
            $capture->contract_version, $capture->lunar_order_sid, $capture->transition_kind,
            self::CAPTURE_TRANSITION, $capture->caller_finalization_identity,
            $capture->currency, $capture->source_state_digest_sha256,
        );

        foreach ([$request->compatibility_driver, $request->compatibility_reference,
            $capture->compatibility_driver, $capture->compatibility_reference] as $value) {
            if ($value === '' || strlen($value) > 255) {
                throw new OrderActionException('Refund enrollment must be non-empty and at most 255 bytes.');
            }
        }

        if ($request->amount_minor <= 0 || $capture->amount_minor <= 0
            || $capture->lunar_order_sid !== $request->lunar_order_sid
            || $capture->currency !== $request->currency
            || $capture->compatibility_driver !== $request->compatibility_driver
            || $capture->compatibility_reference !== $request->compatibility_reference) {
            throw new OrderActionException('Refund original capture authority does not match the request.');
        }

        $proof = self::refundProof($request->lines, $request->non_line_amounts);
        $total = 0;
        foreach ($proof['lines'] as $line) {
            $total = self::refundAdd($total, $line['economics']['total_minor']);
            foreach ($line['units'] as $unit) {
                if ($unit['original_order_sid'] !== $request->lunar_order_sid) {
                    throw new OrderActionException('A refund unit belongs to another original Order.');
                }
            }
        }
        foreach ($proof['non_line_amounts'] as $record) {
            $total = self::refundAdd($total, $record['amount_minor']);
            if ($record['original_order_sid'] !== $request->lunar_order_sid) {
                throw new OrderActionException('A non-line refund belongs to another original Order.');
            }
        }
        if ($total !== $request->amount_minor
            || ! self::equals(self::refundAllocation($request->lines, $request->non_line_amounts), $request->allocation_digest_sha256)) {
            throw new OrderActionException('The refund allocation amount or digest does not match its complete proof.');
        }

        return [
            'contract_version' => $request->contract_version,
            'lunar_order_sid' => $request->lunar_order_sid,
            'transition_kind' => $request->transition_kind,
            'caller_finalization_identity' => $request->caller_finalization_identity,
            'capture_transaction_identity' => $request->capture_transaction_identity,
            'original_capture' => get_object_vars($capture),
            'compatibility_driver' => $request->compatibility_driver,
            'compatibility_reference' => $request->compatibility_reference,
            'amount_minor' => $request->amount_minor,
            'currency' => $request->currency,
            'source_state_digest_sha256' => $request->source_state_digest_sha256,
            'allocation_digest_sha256' => $request->allocation_digest_sha256,
            'lines' => $proof['lines'],
            'non_line_amounts' => $proof['non_line_amounts'],
            'notify' => $request->notify,
        ];
    }

    public static function refund(FinalizeOrderRefundRequest $request): string
    {
        return self::refundHash('lunar_order_refund_finalization_v1', self::refundRequest($request));
    }

    public static function refundAllocation(array $lines, array $nonLineAmounts): string
    {
        return self::refundHash('lunar_order_refund_allocation_v1', self::refundProof($lines, $nonLineAmounts));
    }

    public static function orderRefundedClaim(FinalizeOrderRefundRequest $request): string
    {
        return self::refundHash('lunar_order_refunded_event_v1', self::refundRequest($request));
    }

    /** Fixed field order; canonical list sorting preserves distinct records. */
    public static function refundProof(array $lines, array $nonLineAmounts): array
    {
        self::refundList($lines);
        self::refundList($nonLineAmounts);
        $normalizedLines = [];
        $lineIds = $allocationIds = $unitKeys = [];
        foreach ($lines as $line) {
            $line = self::refundRecord($line, ['original_order_line_sid', 'original_allocation_identity', 'quantity', 'economics', 'new_unit_delta', 'units']);
            self::refundSid($line['original_order_line_sid']);
            self::refundSid($line['original_allocation_identity']);
            self::refundUnique($lineIds, $line['original_order_line_sid']);
            self::refundUnique($allocationIds, $line['original_allocation_identity']);
            $quantity = self::refundInteger($line['quantity'], true);
            $delta = self::refundInteger($line['new_unit_delta']);
            if ($delta > $quantity) {
                throw new OrderActionException('The new original-unit delta exceeds operation quantity.');
            }
            $line['economics'] = self::refundEconomics($line['economics']);
            self::refundList($line['units']);
            if (count($line['units']) !== $quantity) {
                throw new OrderActionException('Operation quantity must equal its distinct original unit count.');
            }
            $units = [];
            $ordinals = [];
            $lineSums = array_fill_keys(self::ECONOMICS, 0);
            foreach ($line['units'] as $unit) {
                $unit = self::refundRecord($unit, ['unit_key', 'original_order_sid', 'original_order_line_sid', 'original_allocation_identity', 'ordinal', 'cardinality', 'economics', 'slices']);
                self::refundIdentity($unit['unit_key']);
                self::refundUnique($unitKeys, $unit['unit_key']);
                self::refundSid($unit['original_order_sid']);
                if ($unit['original_order_line_sid'] !== $line['original_order_line_sid']
                    || $unit['original_allocation_identity'] !== $line['original_allocation_identity']) {
                    throw new OrderActionException('Original unit correlation does not match its line allocation.');
                }
                $ordinal = self::refundInteger($unit['ordinal'], true);
                $cardinality = self::refundInteger($unit['cardinality'], true);
                if ($ordinal > $cardinality) {
                    throw new OrderActionException('The original unit ordinal exceeds cardinality.');
                }
                self::refundUnique($ordinals, (string) $ordinal);
                $unit['economics'] = self::refundEconomics($unit['economics']);
                self::refundList($unit['slices']);
                if ($unit['slices'] === []) {
                    throw new OrderActionException('An original unit requires exact reserved slices.');
                }
                $slices = [];
                $sums = array_fill_keys(self::ECONOMICS, 0);
                foreach ($unit['slices'] as $slice) {
                    $slice = self::refundRecord($slice, ['original_allocation_identity', 'offset_start_minor', 'offset_end_minor', 'economics']);
                    if ($slice['original_allocation_identity'] !== $unit['original_allocation_identity']) {
                        throw new OrderActionException('A reserved slice has foreign original allocation correlation.');
                    }
                    $slice['economics'] = self::refundEconomics($slice['economics']);
                    self::refundInterval($slice, $unit['economics']['net_minor']);
                    if ($slice['economics']['net_minor'] !== $slice['offset_end_minor'] - $slice['offset_start_minor']) {
                        throw new OrderActionException('Slice net money does not match its exact original interval.');
                    }
                    foreach (self::ECONOMICS as $field) {
                        $sums[$field] = self::refundAdd($sums[$field], $slice['economics'][$field]);
                    }
                    $slices[] = $slice;
                }
                usort($slices, fn ($a, $b) => $a['offset_start_minor'] <=> $b['offset_start_minor']);
                $end = -1;
                foreach ($slices as $slice) {
                    if ($slice['offset_start_minor'] < $end) {
                        throw new OrderActionException('Original unit reserved slices overlap.');
                    }
                    $end = $slice['offset_end_minor'];
                }
                foreach (self::ECONOMICS as $field) {
                    if (in_array($field, ['net_minor', 'tax_minor', 'total_minor'], true)
                        && $sums[$field] > $unit['economics'][$field]) {
                        throw new OrderActionException('Reserved slice economics exceed original unit evidence.');
                    }
                    $lineSums[$field] = self::refundAdd($lineSums[$field], $sums[$field]);
                }
                $unit['slices'] = $slices;
                $units[] = $unit;
            }
            if ($lineSums !== $line['economics']) {
                throw new OrderActionException('Line economics must equal the complete original unit slice economics.');
            }
            usort($units, fn ($a, $b) => strcmp($a['unit_key'], $b['unit_key']));
            $line['units'] = $units;
            $normalizedLines[] = $line;
        }
        usort($normalizedLines, fn ($a, $b) => strcmp($a['original_order_line_sid'], $b['original_order_line_sid'])
            ?: strcmp($a['original_allocation_identity'], $b['original_allocation_identity']));
        $nonLines = [];
        $nonLineIds = [];
        foreach ($nonLineAmounts as $record) {
            $record = self::refundRecord($record, ['type', 'original_allocation_identity', 'original_order_sid', 'original_order_line_sid', 'service_period_identity', 'original_amount_minor', 'offset_start_minor', 'offset_end_minor', 'amount_minor']);
            if (! in_array($record['type'], ['shipping', 'packaging_fee', 'return_postage', 'subscription_service_period', 'approved_adjustment'], true)) {
                throw new OrderActionException('The refund non-line type is invalid.');
            }
            self::refundSid($record['original_allocation_identity']);
            self::refundSid($record['original_order_sid']);
            foreach (['original_order_line_sid', 'service_period_identity'] as $field) {
                if ($record[$field] !== null) {
                    self::refundSid($record[$field]);
                }
            }
            if (isset($allocationIds[$record['original_allocation_identity']])) {
                throw new OrderActionException('A non-line allocation reuses a merchandise allocation.');
            }
            self::refundUnique($nonLineIds, $record['original_allocation_identity']);
            self::refundInteger($record['original_amount_minor'], true);
            self::refundInteger($record['amount_minor'], true);
            self::refundInterval($record, $record['original_amount_minor']);
            if ($record['amount_minor'] !== $record['offset_end_minor'] - $record['offset_start_minor']) {
                throw new OrderActionException('Non-line amount does not match its original reserved interval.');
            }
            $nonLines[] = $record;
        }
        usort($nonLines, fn ($a, $b) => strcmp($a['type'], $b['type'])
            ?: self::refundNullableCompare($a['original_order_line_sid'], $b['original_order_line_sid'])
            ?: strcmp($a['original_allocation_identity'], $b['original_allocation_identity'])
            ?: self::refundNullableCompare($a['service_period_identity'], $b['service_period_identity']));

        return ['lines' => $normalizedLines, 'non_line_amounts' => $nonLines];
    }

    public static function refundAdd(int $left, int $right): int
    {
        if ($left < 0 || $right < 0 || $left > PHP_INT_MAX - $right) {
            throw new OrderActionException('Refund arithmetic exceeds the non-negative PHP integer range.');
        }

        return $left + $right;
    }

    private static function refundInteger(mixed $value, bool $positive = false): int
    {
        if (! is_int($value) || $value < ($positive ? 1 : 0)) {
            throw new OrderActionException('Refund proof requires actual non-negative PHP integers.');
        }

        return $value;
    }

    private static function refundEconomics(mixed $value): array
    {
        $value = self::refundRecord($value, self::ECONOMICS);
        foreach ($value as $amount) {
            self::refundInteger($amount);
        }
        $net = $value['gross_basis_minor'];
        foreach (['line_discount_minor', 'allocated_order_discount_minor', 'condition_deduction_minor'] as $field) {
            if ($value[$field] > $net) {
                throw new OrderActionException('Refund deductions exceed the remaining gross basis.');
            }
            $net -= $value[$field];
        }
        if ($net !== $value['net_minor'] || self::refundAdd($net, $value['tax_minor']) !== $value['total_minor']) {
            throw new OrderActionException('Refund integer economics do not conserve net and total.');
        }

        return $value;
    }

    private static function refundRecord(mixed $value, array $fields): array
    {
        if (! is_array($value) || count($value) !== count($fields)
            || array_diff($fields, array_keys($value)) !== [] || array_diff(array_keys($value), $fields) !== []) {
            throw new OrderActionException('Refund proof records must have exactly the documented keys.');
        }

        return array_replace(array_fill_keys($fields, null), $value);
    }

    private static function refundList(mixed $value): void
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new OrderActionException('Refund proof collections must be lists.');
        }
    }

    private static function refundSid(mixed $value): void
    {
        if (! is_string($value) || ! preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/D', $value)) {
            throw new OrderActionException('Refund original public identities must be uppercase ULIDs.');
        }
    }

    private static function refundIdentity(mixed $value): void
    {
        if (! is_string($value) || ! preg_match('/\A[\x20-\x7E]{1,128}\z/D', $value)) {
            throw new OrderActionException('Refund original unit identities must be printable ASCII, 1..128 bytes.');
        }
    }

    private static function refundUnique(array &$seen, string $identity): void
    {
        if (isset($seen[$identity])) {
            throw new OrderActionException('Refund proof contains a duplicate original identity.');
        }
        $seen[$identity] = true;
    }

    private static function refundInterval(array $slice, int $maximum): void
    {
        self::refundInteger($slice['offset_start_minor']);
        self::refundInteger($slice['offset_end_minor'], true);
        if ($slice['offset_end_minor'] <= $slice['offset_start_minor'] || $slice['offset_end_minor'] > $maximum) {
            throw new OrderActionException('Refund original reserved interval is invalid.');
        }
    }

    private static function refundNullableCompare(?string $left, ?string $right): int
    {
        return $left === null ? ($right === null ? 0 : -1) : ($right === null ? 1 : strcmp($left, $right));
    }

    /** Typed, recursively length-framed bytes; record keys and list lengths bind structure. */
    private static function refundHash(string $domain, array $value): string
    {
        return hash('sha256', self::refundEncode($domain).self::refundEncode($value));
    }

    private static function refundEncode(mixed $value): string
    {
        $tag = match (true) {
            $value === null => 'n', is_bool($value) => 'b', is_int($value) => 'i',
            is_string($value) => 's', is_array($value) && array_is_list($value) => 'l',
            is_array($value) => 'r',
            default => throw new OrderActionException('Invalid refund encoding type.'),
        };
        $bytes = match ($tag) {
            'n' => '', 'b' => $value ? '1' : '0', 'i' => (string) $value, 's' => $value,
            default => (string) count($value).':',
        };
        if (is_array($value)) {
            foreach ($value as $key => $field) {
                $bytes .= ($tag === 'r' ? self::refundEncode($key) : '').self::refundEncode($field);
            }
        }

        return $tag.strlen($bytes).':'.$bytes;
    }

    public static function capture(FinalizeOrderCaptureRequest $request): string
    {
        return self::hash([
            'lunar_order_capture_finalization_v1',
            $request->lunar_order_sid,
            $request->transition_kind,
            $request->caller_finalization_identity,
            $request->compatibility_driver,
            $request->compatibility_reference,
            (string) $request->amount_minor,
            $request->currency,
            $request->source_state_digest_sha256,
        ]);
    }

    public static function placement(FinalizeOrderPlacementRequest $request): string
    {
        $compatibilityFields = $request->capture === null
            ? ['zero_total', 'zero_total', $request->zero_total_proof_sha256]
            : [
                $request->capture->lunar_order_sid,
                $request->capture->transition_kind,
                $request->capture->caller_finalization_identity,
                $request->capture->compatibility_driver,
                $request->capture->compatibility_reference,
                (string) $request->capture->amount_minor,
                $request->capture->currency,
                $request->capture->source_state_digest_sha256,
            ];

        if ($request->approved_writeoff_amount_minor !== null || $request->approved_writeoff_proof_sha256 !== null) {
            $compatibilityFields = [
                'approved_writeoff',
                (string) $request->approved_writeoff_amount_minor,
                $request->approved_writeoff_proof_sha256,
            ];
        }

        return self::hash([
            'lunar_order_placement_finalization_v1',
            $request->lunar_order_sid,
            $request->transition_kind,
            $request->caller_finalization_identity,
            (string) $request->order_total_minor,
            $request->currency,
            $request->source_state_digest_sha256,
            ...$compatibilityFields,
        ]);
    }

    public static function hasPlacementWriteoff(Order $order): bool
    {
        return $order->getRawOriginal('placement_writeoff_amount_minor') !== null
            || $order->getRawOriginal('placement_writeoff_proof_sha256') !== null
            || ($order->placement_finalization_identity !== null
                && $order->placement_transaction_id === null
                && self::nonNegativeInteger($order->getRawOriginal('total'), 'The order total') > 0);
    }

    /** Validates native binding only; TC owns approval and provider-confirmation authority. */
    public static function assertPlacementWriteoff(Order $order): void
    {
        $order->getConnection()->transaction(function () use ($order): void {
            /** @var Order $order */
            $order = $order->newModelQuery()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            $amount = self::nonNegativeInteger($order->getRawOriginal('placement_writeoff_amount_minor'), 'The placement writeoff amount');
            $total = self::nonNegativeInteger($order->getRawOriginal('total'), 'The order total');
            self::assertCommonRequest(
                self::CONTRACT_VERSION, (string) $order->public_id,
                (string) $order->placement_transition_kind, self::PLACEMENT_TRANSITION,
                (string) $order->placement_finalization_identity, (string) $order->currency_code,
                (string) $order->placement_source_state_digest_sha256,
            );
            self::assertSha256($order->placement_writeoff_proof_sha256, 'The placement writeoff proof');

            $request = new FinalizeOrderPlacementRequest(
                self::CONTRACT_VERSION, $order->public_id, $order->placement_transition_kind,
                $order->placement_finalization_identity, $order->placement_source_state_digest_sha256,
                $total, $order->currency_code, null, null, $amount, $order->placement_writeoff_proof_sha256,
            );

            if ($amount <= 0 || $amount !== $total || ! $order->isPlaced()
                || $order->placement_transaction_id !== null || $order->placement_zero_total_proof_sha256 !== null
                || ! self::equals((string) $order->placement_fingerprint_sha256, self::placement($request))
                || ! self::equals((string) $order->order_placed_claim_identity, self::orderPlacedClaim(
                    $order->public_id, $order->placement_transition_kind, $order->placement_finalization_identity,
                ))) {
                throw new OrderActionException('The stored approved-writeoff placement provenance is invalid.');
            }

            foreach ($order->transactions()->lockForUpdate()->get() as $transaction) {
                self::nonNegativeInteger($transaction->getRawOriginal('amount'), 'A persisted transaction amount');
                if ($transaction->success && in_array($transaction->type, ['intent', 'capture', 'refund'], true)) {
                    throw new OrderActionException('The stored approved-writeoff placement has conflicting collection authority.');
                }
            }
        });
    }

    public static function orderPlacedClaim(
        string $lunarOrderSid,
        string $transitionKind,
        string $callerFinalizationIdentity,
    ): string {
        return self::hash([
            'lunar_order_placed_event_v1',
            $lunarOrderSid,
            $transitionKind,
            $callerFinalizationIdentity,
        ]);
    }

    public static function assertCommonRequest(
        string $contractVersion,
        string $lunarOrderSid,
        string $transitionKind,
        string $expectedTransitionKind,
        string $callerFinalizationIdentity,
        string $currency,
        string $sourceStateDigestSha256,
    ): void {
        if ($contractVersion !== self::CONTRACT_VERSION) {
            throw new OrderActionException('The order finalization contract version is invalid.');
        }

        if (! preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/D', $lunarOrderSid)) {
            throw new OrderActionException('The Lunar order SID must be an uppercase ULID.');
        }

        if ($transitionKind !== $expectedTransitionKind) {
            throw new OrderActionException('The order finalization transition kind is invalid.');
        }

        if (! preg_match('/\A[\x20-\x7E]{1,128}\z/D', $callerFinalizationIdentity)) {
            throw new OrderActionException('The caller finalization identity must be printable ASCII and at most 128 bytes.');
        }

        if (! preg_match('/\A[A-Z]{3}\z/D', $currency)) {
            throw new OrderActionException('The order finalization currency must be an uppercase three-letter code.');
        }

        self::assertSha256($sourceStateDigestSha256, 'The source state digest');
    }

    public static function assertSha256(?string $value, string $label): void
    {
        if ($value === null || ! preg_match('/\A[0-9a-f]{64}\z/D', $value)) {
            throw new OrderActionException("{$label} must be a lowercase SHA-256 value.");
        }
    }

    public static function nonNegativeInteger(mixed $value, string $label): int
    {
        if (is_int($value)) {
            if ($value < 0) {
                throw new OrderActionException("{$label} must be a non-negative PHP integer.");
            }

            return $value;
        }

        if (! is_string($value) || ! preg_match('/\A(?:0|[1-9][0-9]*)\z/D', $value)) {
            throw new OrderActionException("{$label} must be a non-negative PHP integer.");
        }

        $maximum = (string) PHP_INT_MAX;

        if (strlen($value) > strlen($maximum)
            || (strlen($value) === strlen($maximum) && strcmp($value, $maximum) > 0)) {
            throw new OrderActionException("{$label} exceeds the PHP integer range.");
        }

        return (int) $value;
    }

    public static function equals(string $left, string $right): bool
    {
        return strlen($left) === strlen($right) && hash_equals($left, $right);
    }

    /**
     * @param  array<int, int|string|null>  $fields
     */
    private static function hash(array $fields): string
    {
        $encoded = '';

        foreach ($fields as $field) {
            $bytes = $field === null ? '' : (string) $field;
            $encoded .= pack('N', strlen($bytes)).$bytes;
        }

        return hash('sha256', $encoded);
    }
}
