<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('mandaditos_delivery_signals', function (Blueprint $table) {
            $table->uuid('order_uuid')->primary();
            $table->uuid('company_uuid')->index();
            $table->timestamp('near_since')->nullable();
            $table->timestamp('position_at')->nullable();
            $table->timestamp('arrived_at')->nullable();
            $table->string('arrival_source', 16)->nullable();
            $table->timestamp('emergency_at')->nullable();
            $table->timestamp('support_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mandaditos_delivery_signals');
    }
};
