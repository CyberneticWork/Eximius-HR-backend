<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('hikvision_sync_requests')) {
            return;
        }
        if (Schema::hasColumn('hikvision_sync_requests', 'unrostered')) {
            return;
        }

        Schema::table('hikvision_sync_requests', function (Blueprint $table) {
            $table->unsignedInteger('unrostered')->default(0);
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('hikvision_sync_requests') || !Schema::hasColumn('hikvision_sync_requests', 'unrostered')) {
            return;
        }

        Schema::table('hikvision_sync_requests', function (Blueprint $table) {
            $table->dropColumn('unrostered');
        });
    }
};
