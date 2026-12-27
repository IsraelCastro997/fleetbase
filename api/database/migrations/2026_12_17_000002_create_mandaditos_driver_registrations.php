<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('mandaditos_driver_registrations', function (Blueprint $table) {
            $table->uuid('driver_uuid')->primary();
            $table->uuid('company_uuid')->index();
            $table->json('profile');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mandaditos_driver_registrations');
    }
};
