<?php

use Illuminate\Support\Facades\File;
use Lunar\Tests\Core\TestCase;

use function Pest\Laravel\artisan;
use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\assertDatabaseMissing;

uses(TestCase::class)->group('migrations', 'cross-db');

test('all migrations can run rollback', function () {
    artisan('migrate');

    $migrationsList = collect(File::allFiles(
        __DIR__.'/../../../packages/core/database/migrations'
    ))->map(fn ($file) => pathinfo($file->getFilename(), PATHINFO_FILENAME));

    foreach ($migrationsList as $migration) {
        assertDatabaseHas('migrations', [
            'migration' => $migration,
        ]);
    }

    artisan('migrate:rollback');

    // Restore the schema for subsequent tests — RefreshDatabase only migrates
    // once per process on a file-backed connection.
    artisan('migrate');
});

test('migrations roll back and re-apply', function () {
    $migrationsList = collect(File::allFiles(
        __DIR__.'/../../../packages/core/database/migrations'
    ))->map(fn ($file) => pathinfo($file->getFilename(), PATHINFO_FILENAME));

    artisan('migrate');
    artisan('migrate:rollback');

    foreach ($migrationsList as $migration) {
        assertDatabaseMissing('migrations', ['migration' => $migration]);
    }

    artisan('migrate');

    foreach ($migrationsList as $migration) {
        assertDatabaseHas('migrations', ['migration' => $migration]);
    }
});

test('order finalization stays in the portable flat baseline', function () {
    $orders = File::get(__DIR__.'/../../../packages/core/database/migrations/2026_01_01_000028_create_orders_table.php');
    $transactions = File::get(__DIR__.'/../../../packages/core/database/migrations/2026_01_01_000053_create_transactions_table.php');

    expect($orders)
        ->toContain("dateTime('placed_at', 6)")
        ->toContain("unsignedBigInteger('placement_transaction_id')")
        ->toContain('orders_placed_claim_identity_uq')
        ->toContain('orders_placed_claim_pending_idx')
        ->toContain('orders_placement_transaction_idx')
        ->not->toContain('orders_placement_transaction_fk')
        ->and($transactions)
        ->toContain("unsignedBigInteger('amount')")
        ->toContain('txn_finalization_identity_uq')
        ->toContain('orders_placement_transaction_fk')
        ->toContain("dropForeign('orders_placement_transaction_fk')")
        ->toContain("Schema::dropIfExists(\$this->prefix.'transactions')");

    expect(strpos($transactions, "dropForeign('orders_placement_transaction_fk')"))
        ->toBeLessThan(strpos($transactions, "Schema::dropIfExists(\$this->prefix.'transactions')"));
});
