<?php

namespace Lunar\Core\Actions\Fulfilment;

use Lunar\Core\Contracts\Actions\Fulfilment\ShipsFulfilment;
use Lunar\Core\Contracts\Actions\Fulfilment\TransitionsFulfilment;
use Lunar\Core\Contracts\CarrierManifest;
use Lunar\Core\Exceptions\FulfilmentException;
use Lunar\Core\Facades\DB;
use Lunar\Core\Models\Fulfilment;
use Lunar\Core\Models\ProductVariant;

/**
 * Mark a fulfilment shipped: advance it to its method's `fulfilledState()`,
 * stamping the handed-over timestamp and recording any tracking references.
 *
 * The tracking-bearing terminal — only valid for methods that carry tracking;
 * collection/digital use `fulfil()` instead, and calling `ship()` on a
 * non-tracking method throws. The transition is delegated to
 * `TransitionFulfilment` (so it routes through the guarded, per-method
 * `FulfilmentState` graph and the timestamp is stamped by category); an illegal
 * transition throws and the action is a no-op.
 */
class ShipFulfilment implements ShipsFulfilment
{
    public function __construct(
        protected CarrierManifest $carriers,
        protected TransitionsFulfilment $transitionFulfilment,
    ) {}

    /**
     * @param  array<string, mixed>|array<int, array<string, mixed>>  $tracking
     *                                                                           a single tracking entry, or a list of them
     */
    public function execute(Fulfilment $fulfilment, array $tracking = [], bool $notify = true): Fulfilment
    {
        /** @var Fulfilment $fulfilment */
        if ($fulfilment->isOnHold()) {
            throw new FulfilmentException(__('lunar::exceptions.fulfilment_on_hold'));
        }

        if (! $fulfilment->method()->usesTracking()) {
            throw new FulfilmentException(__('lunar::exceptions.fulfilment_method_no_tracking', [
                'method' => $fulfilment->method()->getLabel(),
            ]));
        }

        $stockVariantIds = $this->stockVariantIds($fulfilment);

        return DB::transaction(function () use ($fulfilment, $tracking, $notify, $stockVariantIds) {
            foreach ($stockVariantIds as $variantId) {
                ProductVariant::query()->whereKey($variantId)->lockForUpdate()->first();
            }

            // Validate tracking first so a bad number aborts before the
            // transition; the surrounding transaction rolls it all back.
            $entries = $this->normaliseTracking($tracking);

            $this->transitionFulfilment->execute($fulfilment, $fulfilment->method()->fulfilledState(), $notify);

            foreach ($entries as $entry) {
                $fulfilment->trackings()->create($entry);
            }

            return $fulfilment->refresh();
        });
    }

    /**
     * Discover consumed identities without populating the caller's relation cache.
     *
     * @return array<int, int|string>
     */
    protected function stockVariantIds(Fulfilment $fulfilment): array
    {
        $variantIds = [];
        $lines = $fulfilment->relationLoaded('lines')
            ? $fulfilment->getRelation('lines')
            : $fulfilment->lines()->with('orderLine.purchasable')->get();

        foreach ($lines ?? [] as $line) {
            $orderLine = $line->relationLoaded('orderLine')
                ? $line->getRelation('orderLine')
                : $line->orderLine()->with('purchasable')->first();

            if ($orderLine === null) {
                continue;
            }

            $variant = $orderLine->relationLoaded('purchasable')
                ? $orderLine->getRelation('purchasable')
                : $orderLine->purchasable()->getResults();

            if ($variant instanceof ProductVariant && $variant->getKey() !== null) {
                $variantIds[] = $variant->getKey();
            }
        }

        $order = $fulfilment->relationLoaded('order')
            ? $fulfilment->getRelation('order')
            : $fulfilment->order()->first();

        if ($order !== null) {
            foreach ($order->lines()->where('requires_fulfilment', true)->with('purchasable')->get() as $line) {
                $variant = $line->purchasable;

                if ($variant instanceof ProductVariant && $variant->getKey() !== null) {
                    $variantIds[] = $variant->getKey();
                }
            }
        }

        $variantIds = array_values(array_unique($variantIds, SORT_STRING));
        sort($variantIds, SORT_STRING);

        return $variantIds;
    }

    /**
     * Whether the fulfilment can be shipped — its method carries tracking and
     * its state can advance to that method's fulfilled state.
     */
    public static function canRun(Fulfilment $fulfilment): bool
    {
        /** @var Fulfilment $fulfilment */
        return ! $fulfilment->isOnHold()
            && $fulfilment->method()->usesTracking()
            && $fulfilment->state->canTransitionTo($fulfilment->method()->fulfilledState());
    }

    /**
     * Accept either a single tracking entry or a list, keep only known fields,
     * and drop entirely-empty entries.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function normaliseTracking(array $tracking): array
    {
        if ($tracking === []) {
            return [];
        }

        $entries = array_is_list($tracking) ? $tracking : [$tracking];

        return collect($entries)
            ->map(fn (array $entry) => array_intersect_key(
                $entry,
                array_flip(['carrier', 'tracking_number', 'tracking_url', 'shipping_method']),
            ))
            ->filter(fn (array $entry) => filled($entry['tracking_number'] ?? null)
                || filled($entry['tracking_url'] ?? null)
                || filled($entry['shipping_method'] ?? null))
            ->each(fn (array $entry) => $this->validateTrackingNumber($entry))
            ->values()
            ->all();
    }

    /**
     * Reject a tracking number that does not match the carrier's expected
     * format, when both a carrier and a number are present.
     *
     * @param  array<string, mixed>  $entry
     */
    protected function validateTrackingNumber(array $entry): void
    {
        $number = $entry['tracking_number'] ?? null;
        $carrier = $this->carriers->get($entry['carrier'] ?? null);

        if (filled($number) && $carrier && ! $carrier->validateTrackingNumber($number)) {
            throw new FulfilmentException(__('lunar::exceptions.fulfilment_tracking_invalid_number', [
                'carrier' => $carrier->getName(),
            ]));
        }
    }
}
