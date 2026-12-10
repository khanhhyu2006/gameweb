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
        Schema::table('users', function (Blueprint $table): void {
            $table->string('username')->nullable()->unique()->after('name');
            $table->string('avatar_path')->nullable()->after('email');
            $table->string('role')->default('player')->index()->after('avatar_path');
            $table->unsignedInteger('xp')->default(0)->after('role');
            $table->unsignedBigInteger('total_score')->default(0)->after('xp');
            $table->unsignedInteger('wins')->default(0)->after('total_score');
            $table->timestamp('banned_until')->nullable()->after('wins');
            $table->boolean('is_permanently_banned')->default(false)->after('banned_until');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique(['username']);
            $table->dropIndex(['role']);
            $table->dropColumn(['username', 'avatar_path', 'role', 'xp', 'total_score', 'wins', 'banned_until', 'is_permanently_banned']);
        });
    }
};
