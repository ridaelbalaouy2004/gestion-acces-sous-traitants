<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_bulk_entry_batches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->string('module', 32);
            $table->string('source', 16);
            $table->string('status', 32)->default('draft');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('source_document_id')->nullable()->constrained('company_documents')->restrictOnDelete();
            $table->foreignId('source_document_version_id')->nullable()
                ->unique('cbe_batch_source_version_uq')
                ->constrained('company_document_versions')
                ->restrictOnDelete();
            $table->string('source_file_name')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'module', 'status'], 'cbe_batch_company_module_status_idx');
            $table->index(['source_document_id', 'created_at'], 'cbe_batch_document_created_idx');
        });

        Schema::create('company_bulk_entry_rows', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('batch_id')
                ->constrained('company_bulk_entry_batches', indexName: 'cbe_row_batch_fk')
                ->restrictOnDelete();
            $table->unsignedInteger('source_row_number')->nullable();
            $table->json('data');
            $table->string('status', 32)->default('draft');
            $table->text('return_reason')->nullable();
            $table->string('idempotency_key', 64)->unique('cbe_row_idempotency_uq');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('company_employee_id')->nullable()
                ->unique('cbe_row_employee_uq')
                ->constrained('company_employees')
                ->restrictOnDelete();
            $table->foreignId('company_machinery_id')->nullable()
                ->unique('cbe_row_machinery_uq')
                ->constrained('company_machinery')
                ->restrictOnDelete();
            $table->foreignId('company_tooling_id')->nullable()
                ->unique('cbe_row_tooling_uq')
                ->constrained('company_toolings')
                ->restrictOnDelete();
            $table->timestamps();

            $table->unique(['batch_id', 'source_row_number'], 'cbe_row_batch_source_uq');
            $table->index(['batch_id', 'status'], 'cbe_row_batch_status_idx');
        });

        Schema::create('company_bulk_entry_row_histories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('row_id')
                ->constrained('company_bulk_entry_rows', indexName: 'cbe_history_row_fk')
                ->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 32);
            $table->string('from_status', 32)->nullable();
            $table->string('to_status', 32)->nullable();
            $table->json('old_data')->nullable();
            $table->json('new_data')->nullable();
            $table->text('reason')->nullable();
            $table->timestamps();

            $table->index(['row_id', 'created_at'], 'cbe_history_row_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_bulk_entry_row_histories');
        Schema::dropIfExists('company_bulk_entry_rows');
        Schema::dropIfExists('company_bulk_entry_batches');
    }
};
