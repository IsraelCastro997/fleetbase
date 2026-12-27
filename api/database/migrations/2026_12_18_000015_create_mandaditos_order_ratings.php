<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('mandaditos_order_ratings', function (Blueprint $table) {
            $table->uuid('order_uuid')->primary();
            $table->uuid('company_uuid')->index();
            $table->string('folio', 32);
            $table->string('rating', 8);
            $table->timestamp('rated_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mandaditos_order_ratings');
    }
};
