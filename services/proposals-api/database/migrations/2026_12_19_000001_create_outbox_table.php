<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outbox', function (Blueprint $table) {
            $table->id();
            $table->uuid('message_id')->unique();
            $table->string('event_type', 100);
            $table->json('payload');
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            // o relay busca os pendentes em ordem de criacao
            $table->index(['published_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outbox');
    }
};
