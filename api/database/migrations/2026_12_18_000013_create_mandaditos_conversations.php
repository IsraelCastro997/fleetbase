<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('mandaditos_conversations', function (Blueprint $table) {
            $table->uuid('uuid')->primary();
            $table->uuid('company_uuid')->index();
            $table->string('phone', 32);
            $table->string('folio', 32)->unique();
            $table->string('step', 32)->default('products');
            $table->json('draft');
            $table->boolean('paused')->default(false);
            $table->uuid('order_uuid')->nullable()->index();
            $table->unsignedBigInteger('quote_id')->nullable();
            $table->string('label', 32)->default('Pedido activo');
            $table->string('rating', 8)->nullable();
            $table->timestamp('last_inbound_at')->nullable();
            $table->timestamp('reminded_at')->nullable();
            $table->timestamps();
            $table->unique(['company_uuid', 'phone']);
        });
        Schema::create('mandaditos_chat_messages', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->uuid('conversation_uuid')->index();
            $table->string('provider_id', 200)->nullable()->unique();
            $table->string('dedupe_key', 200)->nullable()->unique();
            $table->string('direction', 8);
            $table->text('body');
            $table->json('payload')->nullable();
            $table->string('status', 24)->default('pending');
            $table->timestamp('created_at');
            $table->timestamp('sent_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mandaditos_chat_messages');
        Schema::dropIfExists('mandaditos_conversations');
    }
};
