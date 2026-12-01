<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('attendance_workplace_assignments')) {
            Schema::table('attendance_workplace_assignments', function (Blueprint $table) {
                $table->string('reason', 2000)->nullable()->change();
            });
        }

        if (Schema::hasTable('attendance_workplace_assignment_history')) {
            Schema::table('attendance_workplace_assignment_history', function (Blueprint $table) {
                $table->string('reason', 2000)->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('attendance_workplace_assignments')) {
            Schema::table('attendance_workplace_assignments', function (Blueprint $table) {
                $table->string('reason', 2000)->nullable(false)->change();
            });
        }

        if (Schema::hasTable('attendance_workplace_assignment_history')) {
            Schema::table('attendance_workplace_assignment_history', function (Blueprint $table) {
                $table->string('reason', 2000)->nullable(false)->change();
            });
        }
    }
};
