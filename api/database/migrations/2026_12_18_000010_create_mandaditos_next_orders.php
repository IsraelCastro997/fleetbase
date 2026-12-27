<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('mandaditos_next_orders', function (Blueprint $table) {
            $table->uuid('company_uuid');
            $table->uuid('order_uuid')->primary();
            $table->uuid('driver_uuid');
            $table->unique(['company_uuid', 'driver_uuid']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mandaditos_next_orders');
    }
};
