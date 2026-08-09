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
        Schema::create('import_rows', function (Blueprint $table) {
            $table->uuid('id')->primary();

            $table->foreignUuid('import_job_id')
                ->constrained('import_jobs')
                ->cascadeOnDelete();

            $table->unsignedInteger('row_number');

            $table->string('status', 30)->default('pending');

            $table->uuid('contact_id')->nullable();

            $table->text('error_message')->nullable();

            $table->timestamps();

            /*
             * A row number can only exist once inside
             * a particular import.
             */
            $table->unique([
                'import_job_id',
                'row_number',
            ]);

            $table->index([
                'import_job_id',
                'status',
            ]);

            $table->index('contact_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('import_rows');
    }
};
