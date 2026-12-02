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

        Schema::table('hikvision_sync_requests', function (Blueprint $table) {
            if (!Schema::hasColumn('hikvision_sync_requests', 'replace_existing')) {
                $table->boolean('replace_existing')->default(false);
            }
            if (!Schema::hasColumn('hikvision_sync_requests', 'replaced')) {
                $table->unsignedInteger('replaced')->default(0);
            }
            if (!Schema::hasColumn('hikvision_sync_requests', 'protected_cards')) {
                $table->unsignedInteger('protected_cards')->default(0);
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('hikvision_sync_requests')) {
            return;
        }

        Schema::table('hikvision_sync_requests', function (Blueprint $table) {
            foreach (['replace_existing', 'replaced', 'protected_cards'] as $column) {
                if (Schema::hasColumn('hikvision_sync_requests', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
