<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('mandaditos_rate_rules')) Schema::create('mandaditos_rate_rules', function (Blueprint $table) {
            $table->id();
            $table->uuid('company_uuid');
            $table->unsignedInteger('version');
            $table->json('rules');
            $table->uuid('actor_uuid');
            $table->timestamp('created_at');
            $table->unique(['company_uuid', 'version']);
        });
        if (!Schema::hasTable('mandaditos_registered_businesses')) Schema::create('mandaditos_registered_businesses', function (Blueprint $table) {
            $table->uuid('company_uuid');
            $table->uuid('contact_uuid');
            $table->uuid('actor_uuid');
            $table->timestamp('registered_at');
            $table->primary(['company_uuid', 'contact_uuid'], 'mandaditos_business_company_contact');
        });
        if (!Schema::hasTable('mandaditos_rate_events')) Schema::create('mandaditos_rate_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('company_uuid');
            $table->uuid('order_uuid');
            $table->uuid('actor_uuid');
            $table->string('request_key', 80);
            $table->string('fingerprint', 64);
            $table->string('action', 20);
            $table->unsignedSmallInteger('amount_cents');
            $table->string('currency', 3)->default('MXN');
            $table->json('snapshot');
            $table->timestamp('created_at');
            $table->unique(['company_uuid', 'order_uuid', 'request_key'], 'mandaditos_rate_request');
            $table->index(['company_uuid', 'order_uuid', 'id'], 'mandaditos_rate_order');
        });
        if (!Schema::hasColumn('orders', 'mandaditos_rate_ready')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->boolean('mandaditos_rate_ready')->default(false);
                $table->boolean('mandaditos_rate_pending')->default(false);
            });
            // Preserve work already dispatched before the new confirmation workflow.
            DB::table('orders')->where('type', 'mandaditos')->where(fn ($q) => $q->where('dispatched', true)->orWhere('started', true))
                ->update(['mandaditos_rate_ready' => true]);
            DB::statement("ALTER TABLE orders ADD CONSTRAINT mandaditos_rate_before_dispatch CHECK (
                type <> 'mandaditos' OR mandaditos_rate_ready = 1 OR (
                    COALESCE(dispatched, 0) = 0 AND COALESCE(started, 0) = 0 AND
                    COALESCE(status, '') NOT IN ('dispatched', 'started', 'shopping', 'purchased')
                )
            )");
            DB::statement("ALTER TABLE orders ADD CONSTRAINT mandaditos_rate_before_purchase CHECK (
                type <> 'mandaditos' OR mandaditos_rate_pending = 0 OR COALESCE(status, '') <> 'purchased'
            )");
        }
    }
    public function down(): void
    {
        DB::statement('ALTER TABLE orders DROP CHECK mandaditos_rate_before_dispatch, DROP CHECK mandaditos_rate_before_purchase');
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn(['mandaditos_rate_ready', 'mandaditos_rate_pending']));
        Schema::dropIfExists('mandaditos_rate_events');
        Schema::dropIfExists('mandaditos_registered_businesses');
        Schema::dropIfExists('mandaditos_rate_rules');
    }
};


