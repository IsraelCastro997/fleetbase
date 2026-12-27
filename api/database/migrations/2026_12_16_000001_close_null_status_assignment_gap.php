<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::statement("ALTER TABLE orders MODIFY mandaditos_active_driver CHAR(36) GENERATED ALWAYS AS (
            CASE WHEN type = 'mandaditos' AND deleted_at IS NULL
                AND COALESCE(status,'created') NOT IN ('completed','canceled','cancelled','failed')
                AND (started = 1 OR scheduled_at IS NULL OR dispatched = 1)
            THEN driver_assigned_uuid ELSE NULL END
        ) VIRTUAL");
    }

    public function down(): void
    {
        // Keep the stricter exclusion when rolling back this migration marker.
        // The preceding migration owns removal of the generated column/index.
    }
};
