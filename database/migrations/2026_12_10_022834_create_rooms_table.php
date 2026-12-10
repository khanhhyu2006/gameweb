<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('rooms', function (Blueprint $table) {
            $table->id();
            $table->string('room_code', 6)->unique();
            $table->foreignId('host_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('game_type', 32)->default('word_chain')->index();
            $table->string('status', 24)->default('waiting')->index();
            $table->boolean('is_private')->default(false)->index();
            $table->json('settings');
            $table->json('game_state')->nullable();
            $table->unsignedSmallInteger('current_round')->default(0);
            $table->timestamp('round_started_at')->nullable();
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'is_private', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('rooms');
    }
};
