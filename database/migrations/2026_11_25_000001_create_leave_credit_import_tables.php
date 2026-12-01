<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_credit_imports', function (Blueprint $table): void {
            $table->id();
            $table->string('reference', 40)->unique();
            $table->string('file_name', 255);
            $table->string('source_sha256', 64)->unique();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('total_records')->default(0);
            $table->unsignedInteger('successful_records')->default(0);
            $table->unsignedInteger('failed_records')->default(0);
            $table->string('status', 30)->default('preview');
            $table->timestamp('imported_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'imported_at']);
        });

        Schema::create('leave_credit_import_rows', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('leave_credit_import_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('source_row');
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $table->string('employee_no', 255)->nullable();
            $table->string('employee_name', 255)->nullable();
            $table->string('department_name', 255)->nullable();
            $table->date('effective_date')->nullable();
            $table->text('remarks')->nullable();
            $table->string('validation_status', 40);
            $table->json('validation_errors')->nullable();
            $table->json('credit_data');
            $table->timestamp('imported_at')->nullable();
            $table->timestamps();
            $table->unique(['leave_credit_import_id', 'source_row'], 'leave_credit_import_rows_source_unique');
            $table->index(['employee_id', 'effective_date', 'imported_at'], 'leave_credit_import_rows_employee_snapshot_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_credit_import_rows');
        Schema::dropIfExists('leave_credit_imports');
    }
};
