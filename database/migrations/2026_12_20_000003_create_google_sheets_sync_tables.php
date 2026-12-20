<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('google_sheets_connections', function (Blueprint $table) {
            $table->id();
            $table->string('connection_key')->unique();
            $table->string('account_email')->nullable();
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->timestamp('token_expires_at')->nullable();
            $table->string('spreadsheet_id')->nullable();
            $table->string('spreadsheet_title')->nullable();
            $table->text('spreadsheet_url')->nullable();
            $table->string('oauth_state_hash', 64)->nullable();
            $table->timestamp('oauth_state_expires_at')->nullable();
            $table->text('oauth_code_verifier')->nullable();
            $table->uuid('sync_lock_token')->nullable();
            $table->timestamp('sync_lock_expires_at')->nullable();
            $table->string('last_status')->nullable();
            $table->text('last_message')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();
        });

        Schema::create('google_sheets_stock_states', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedInteger('inbound_total')->default(0);
            $table->unsignedInteger('outbound_total')->default(0);
            $table->unsignedInteger('stock_version')->default(0);
            $table->unsignedInteger('stock')->default(0);
            $table->char('product_fingerprint', 64);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('google_sheets_stock_states');
        Schema::dropIfExists('google_sheets_connections');
    }
};
