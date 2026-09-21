<?php

namespace Lunar\Core\Support;

use Lunar\Core\DataObjects\FinalizeOrderCaptureRequest;
use Lunar\Core\DataObjects\FinalizeOrderPlacementRequest;
use Lunar\Core\Exceptions\OrderActionException;

final class OrderFinalizationFingerprint
{
    public const CONTRACT_VERSION = 'tc-lunar-semantic-v1';

    public const CAPTURE_TRANSITION = 'order_capture';

    public const PLACEMENT_TRANSITION = 'order_placement';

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
