<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('mandaditos_finance_policies', function (Blueprint $table) {
            $table->uuid('company_uuid');
            $table->unsignedInteger('version');
            $table->json('policy');
            $table->uuid('actor_uuid');
            $table->timestamp('created_at');
            $table->primary(['company_uuid', 'version'], 'mandaditos_finance_policy_version');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mandaditos_finance_policies');
    }
};
