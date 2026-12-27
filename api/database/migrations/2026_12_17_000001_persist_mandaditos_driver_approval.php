<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('drivers', 'mandaditos_approved_at')) {
            Schema::table('drivers', fn (Blueprint $table) => $table->timestamp('mandaditos_approved_at')->nullable());
        }

        // Transfer the operator's existing grants once. Runtime eligibility reads the database.
        DB::table('drivers')->whereNull('deleted_at')->whereNull('mandaditos_approved_at')
            ->whereIn('uuid', config('mandaditos.approved_drivers', []))
            ->whereIn('company_uuid', DB::table('order_configs')->select('company_uuid')->where('key', 'mandaditos'))
            ->update(['mandaditos_approved_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('drivers', fn (Blueprint $table) => $table->dropColumn('mandaditos_approved_at'));
    }
};
