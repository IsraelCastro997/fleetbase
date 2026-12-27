<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('drivers', fn (Blueprint $t) => $t->boolean('mandaditos_finance_blocked')->default(false));
        Schema::create('mandaditos_finance_settings', function (Blueprint $t) {
            $t->uuid('company_uuid')->primary();
            $t->uuid('primary_account_uuid')->nullable();
            $t->json('policy')->nullable();
            $t->uuid('actor_uuid')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('mandaditos_bank_accounts', function (Blueprint $t) {
            $t->uuid('uuid')->primary();
            $t->uuid('company_uuid')->index();
            $t->string('bank');
            $t->string('holder');
            $t->text('encrypted_destination');
            $t->boolean('active')->default(true);
            $t->uuid('actor_uuid');
            $t->timestamp('created_at');
        });
        Schema::create('mandaditos_finance_movements', function (Blueprint $t) {
            $t->id();
            $t->uuid('company_uuid');
            $t->uuid('driver_uuid');
            $t->uuid('order_uuid')->nullable();
            $t->uuid('actor_uuid')->nullable();
            $t->string('key', 120);
            $t->string('kind', 24);
            $t->bigInteger('debt_cents')->default(0);
            $t->bigInteger('products_cents')->nullable();
            $t->bigInteger('cash_cents')->nullable();
            $t->bigInteger('rate_cents')->nullable();
            $t->bigInteger('earnings_cents')->nullable();
            $t->json('details')->nullable();
            $t->timestamp('created_at');
            $t->unique(['company_uuid', 'key'], 'mandaditos_movement_key');
            $t->index(['company_uuid', 'driver_uuid', 'id'], 'mandaditos_movement_driver');
        });
        Schema::create('mandaditos_payment_receipts', function (Blueprint $t) {
            $t->uuid('uuid')->primary();
            $t->uuid('company_uuid');
            $t->uuid('driver_uuid');
            $t->uuid('bank_uuid');
            $t->uuid('actor_uuid');
            $t->string('digest', 64);
            $t->string('status', 20)->default('pending');
            $t->bigInteger('claimed_cents');
            $t->bigInteger('verified_cents')->nullable();
            $t->string('bank_reference', 120)->nullable();
            $t->uuid('reviewer_uuid')->nullable();
            $t->uuid('confirmer_uuid')->nullable();
            $t->text('note')->nullable();
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamp('confirmed_at')->nullable();
            $t->timestamp('created_at');
            $t->unique(['company_uuid', 'digest'], 'mandaditos_receipt_digest');
            $t->unique(['company_uuid', 'bank_uuid', 'bank_reference'], 'mandaditos_receipt_bank_reference');
            $t->index(['company_uuid', 'driver_uuid'], 'mandaditos_receipt_driver');
        });
        Schema::create('mandaditos_finance_closures', function (Blueprint $t) {
            $t->uuid('company_uuid');
            $t->date('business_date');
            $t->json('snapshot');
            $t->timestamp('created_at');
            $t->primary(['company_uuid', 'business_date'], 'mandaditos_closure_date');
        });
        Schema::create('mandaditos_finance_notices', function (Blueprint $t) {
            $t->id();
            $t->uuid('company_uuid');
            $t->uuid('driver_uuid');
            $t->string('key', 100);
            $t->string('kind', 24);
            $t->json('snapshot');
            $t->timestamp('created_at');
            $t->unique(['company_uuid', 'driver_uuid', 'key'], 'mandaditos_notice_key');
        });
    }

    public function down(): void
    {
        foreach (['notices', 'closures', 'movements', 'settings'] as $table) {
            Schema::dropIfExists('mandaditos_finance_'.$table);
        }
        Schema::dropIfExists('mandaditos_payment_receipts');
        Schema::dropIfExists('mandaditos_bank_accounts');
        Schema::table('drivers', fn (Blueprint $t) => $t->dropColumn('mandaditos_finance_blocked'));
    }
};
