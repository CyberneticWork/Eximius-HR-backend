<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('branches')) {
            Schema::create('branches', function (Blueprint $table) {
                $table->id();
                $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
                $table->string('name', 191);
                $table->string('code', 50)->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();
                $table->unique(['company_id', 'name']);
                $table->index(['company_id', 'is_active']);
            });
        }

        if (Schema::hasTable('organization_assignments') && !Schema::hasColumn('organization_assignments', 'branch_id')) {
            Schema::table('organization_assignments', function (Blueprint $table) {
                $table->foreignId('branch_id')->nullable()->after('location_id')->constrained('branches')->nullOnDelete();
            });
        }

        if (Schema::hasTable('rosters') && !Schema::hasColumn('rosters', 'branch_id')) {
            Schema::table('rosters', function (Blueprint $table) {
                $table->foreignId('branch_id')->nullable()->after('company_id')->constrained('branches')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('rosters') && Schema::hasColumn('rosters', 'branch_id')) {
            Schema::table('rosters', function (Blueprint $table) {
                $table->dropConstrainedForeignId('branch_id');
            });
        }

        if (Schema::hasTable('organization_assignments') && Schema::hasColumn('organization_assignments', 'branch_id')) {
            Schema::table('organization_assignments', function (Blueprint $table) {
                $table->dropConstrainedForeignId('branch_id');
            });
        }

        Schema::dropIfExists('branches');
    }
};
