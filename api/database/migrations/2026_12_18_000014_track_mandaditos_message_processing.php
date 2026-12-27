<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('mandaditos_chat_messages', fn (Blueprint $table) => $table->timestamp('processing_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('mandaditos_chat_messages', fn (Blueprint $table) => $table->dropColumn('processing_at'));
    }
};
