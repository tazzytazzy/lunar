<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Lunar\Core\Database\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $usesAsciiBinaryCollation = in_array(
            Schema::getConnection()->getDriverName(),
            ['mysql', 'mariadb'],
            true,
        );

        Schema::create($this->prefix.'orders', function (Blueprint $table) use ($usesAsciiBinaryCollation) {
            $table->bigIncrements('id');
            $table->ulid('public_id')->unique();
            $table->userForeignKey(nullable: true);
            $table->foreignId('channel_id')->constrained($this->prefix.'channels');
            $table->unsignedBigInteger('region_id')->nullable()->index();
            $table->string('payment_status')->default('pending')->index();
            $table->string('fulfilment_status')->default('unfulfilled')->index();
            $table->string('payment_terms')->default('checkout');
            $table->unsignedBigInteger('pickup_location_id')->nullable()->index();
            $table->string('reference')->nullable()->unique();
            $table->string('customer_reference')->nullable();
            $table->unsignedBigInteger('sub_total');
            $table->unsignedBigInteger('discount_total');
            $table->unsignedBigInteger('shipping_total');
            $table->jsonb('tax_breakdown');
            $table->unsignedBigInteger('tax_total');
            $table->unsignedBigInteger('total');
            $table->text('notes')->nullable();
            $table->text('internal_notes')->nullable();
            $table->string('currency_code', 3);
            $table->string('compare_currency_code', 3)->nullable();
            $table->decimal('exchange_rate', 10, 4)->default(1);
            $table->dateTime('placed_at', 6)->nullable()->index();
            $table->dateTime('closed_at')->nullable()->index();
            $table->dateTime('cancelled_at')->nullable()->index();
            $table->string('cancel_reason')->nullable();
            $table->text('cancel_note')->nullable();
            $table->jsonb('meta')->nullable();
            $table->timestamps();
            $table->foreignId('customer_id')->nullable()->constrained($this->prefix.'customers');
            $table->boolean('new_customer')->default(false)->index();
            $table->jsonb('discount_breakdown')->nullable();
            $table->jsonb('shipping_breakdown')->nullable();
            // FK to lunar_carts added in a follow-up migration (circular orders <-> carts dependency).
            $table->unsignedBigInteger('cart_id')->nullable()->index();
            $table->string('fingerprint')->nullable()->index();

            $placementTransitionKind = $table->string('placement_transition_kind', 32)->nullable();
            $placementIdentity = $table->string('placement_finalization_identity', 128)->nullable();
            $placementSourceDigest = $table->char('placement_source_state_digest_sha256', 64)->nullable();
            $placementFingerprint = $table->char('placement_fingerprint_sha256', 64)->nullable();
            $placementZeroTotalProof = $table->char('placement_zero_total_proof_sha256', 64)->nullable();
            $placementWriteoffProof = $table->char('placement_writeoff_proof_sha256', 64)->nullable();
            $table->unsignedBigInteger('placement_writeoff_amount_minor')->nullable();
            $orderPlacedClaimIdentity = $table->char('order_placed_claim_identity', 64)->nullable();

            if ($usesAsciiBinaryCollation) {
                foreach ([
                    $placementTransitionKind,
                    $placementIdentity,
                    $placementSourceDigest,
                    $placementFingerprint,
                    $placementZeroTotalProof,
                    $placementWriteoffProof,
                    $orderPlacedClaimIdentity,
                ] as $column) {
                    $column->charset('ascii')->collation('ascii_bin');
                }
            }

            $table->unsignedBigInteger('placement_transaction_id')->nullable();
            $table->timestamp('order_placed_claim_dispatched_at')->nullable();
            $table->unique('order_placed_claim_identity', 'orders_placed_claim_identity_uq');
            $table->index(
                ['order_placed_claim_dispatched_at', 'id'],
                'orders_placed_claim_pending_idx',
            );
            $table->index('placement_transaction_id', 'orders_placement_transaction_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists($this->prefix.'orders');
    }
};
