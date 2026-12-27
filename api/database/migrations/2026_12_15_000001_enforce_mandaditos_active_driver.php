<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        // NULL values do not conflict. Other order types and future scheduled
        // orders retain their existing assignment semantics.
        DB::statement("ALTER TABLE orders ADD mandaditos_active_driver CHAR(36) GENERATED ALWAYS AS (
            CASE WHEN type = 'mandaditos' AND deleted_at IS NULL
                AND status NOT IN ('completed','canceled','cancelled','failed')
                AND (started = 1 OR scheduled_at IS NULL OR dispatched = 1)
            THEN driver_assigned_uuid ELSE NULL END
        ) VIRTUAL, ADD UNIQUE INDEX mandaditos_active_driver (company_uuid, mandaditos_active_driver)");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE orders DROP INDEX mandaditos_active_driver, DROP COLUMN mandaditos_active_driver');
    }
};
