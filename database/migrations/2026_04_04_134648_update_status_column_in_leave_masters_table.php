<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        if (Schema::getConnection()->getDriverName() !== 'mysql') {
            return;
        }
        DB::statement("ALTER TABLE leave_masters MODIFY COLUMN status ENUM('Pending', 'Pending_Supervisor', 'Pending_Manager', 'Pending_MD', 'Approved', 'HR_Approved', 'Rejected') NOT NULL DEFAULT 'Pending'");
    }

    public function down()
    {
        if (Schema::getConnection()->getDriverName() !== 'mysql') {
            return;
        }
        DB::statement("ALTER TABLE leave_masters MODIFY COLUMN status ENUM('Pending', 'Approved', 'HR_Approved', 'Rejected') NOT NULL DEFAULT 'Pending'");
    }
};