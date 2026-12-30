<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('panel_test_accounts', function (Blueprint $table): void {
            $table->id();
            $table->string('display_name');
            $table->string('contact_address')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('panel_test_accounts');
    }
};
