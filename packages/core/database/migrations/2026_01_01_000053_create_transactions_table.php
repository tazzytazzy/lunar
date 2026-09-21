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

        Schema::create($this->prefix.'transactions', function (Blueprint $table) use ($usesAsciiBinaryCollation) {
            $table->bigIncrements('id');
            $table->ulid('public_id')->unique();
            $table->foreignId('order_id')->constrained($this->prefix.'orders');
            $table->boolean('success')->index();
            $table->string('driver');
            $table->unsignedBigInteger('amount')->index();
            $table->string('reference')->index();
            $table->string('status');
            $table->string('notes')->nullable();
            $table->string('card_type')->nullable();
            $table->string('last_four')->nullable();
            $table->jsonb('meta')->nullable();
            $table->timestamps();
            $table->foreignId('parent_transaction_id')->nullable()->constrained($this->prefix.'transactions');
            $table->dateTime('captured_at')->nullable()->index();
            $table->enum('type', ['refund', 'intent', 'capture'])->index()->default('capture');

            $transitionKind = $table->string('finalization_transition_kind', 32)->nullable();
            $callerIdentity = $table->string('caller_finalization_identity', 128)->nullable();
            $sourceDigest = $table->char('source_state_digest_sha256', 64)->nullable();
            $fingerprint = $table->char('finalization_fingerprint_sha256', 64)->nullable();

            if ($usesAsciiBinaryCollation) {
                foreach ([$transitionKind, $callerIdentity, $sourceDigest, $fingerprint] as $column) {
                    $column->charset('ascii')->collation('ascii_bin');
                }
            }

            $table->unique(
                ['order_id', 'finalization_transition_kind', 'caller_finalization_identity'],
                'txn_finalization_identity_uq',
            );
        });

        Schema::table($this->prefix.'orders', function (Blueprint $table) {
            $table->foreign('placement_transaction_id', 'orders_placement_transaction_fk')
                ->references('id')
                ->on($this->prefix.'transactions')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table($this->prefix.'orders', function (Blueprint $table) {
            $table->dropForeign('orders_placement_transaction_fk');
        });

        Schema::dropIfExists($this->prefix.'transactions');
    }
};
