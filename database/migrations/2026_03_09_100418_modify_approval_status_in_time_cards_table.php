<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'mysql') {
            return;
        }
        DB::statement("ALTER TABLE time_cards MODIFY approval_status ENUM('Pending', 'Active', 'Rejected') DEFAULT 'Pending'");
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'mysql') {
            return;
        }
        DB::statement("ALTER TABLE time_cards MODIFY approval_status ENUM('Pending', 'Approved', 'Cancelled') DEFAULT 'Pending'");
    }
};