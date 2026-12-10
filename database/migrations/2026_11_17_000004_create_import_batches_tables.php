<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One uploaded workbook (patients + treatments + sessions) for one
        // center. Nothing reaches the real tables before the batch is
        // committed — see App\Domains\Patients\Import\ImportCommitter.
        Schema::create('import_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained('centers')->cascadeOnDelete();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            // analyzed | pending_review | rejected | imported | undone
            $table->string('status', 20)->default('analyzed');
            $table->string('original_name');
            // Sheet titles and column letters found in the file, per field,
            // kept to point at the right cell in the annotated copy.
            $table->json('layout')->nullable();
            // Counts from the last analysis: rows per sheet, errors,
            // warnings, duplicates, what would be created.
            $table->json('summary')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->foreignId('imported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('imported_at')->nullable();
            $table->timestamp('undone_at')->nullable();
            $table->timestamps();

            $table->index(['center_id', 'status']);
        });

        Schema::create('import_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_batch_id')->constrained('import_batches')->cascadeOnDelete();
            // patients | treatments | sessions
            $table->string('sheet', 20);
            // Row number in the spreadsheet (1-based, header included).
            $table->unsignedInteger('row_number');
            // Value of the row's reference column (P1, T1...), if any.
            $table->string('reference')->nullable();
            // Cell values keyed by field, as read (strings).
            $table->json('raw');
            // Normalized values (ids, dates...) from the last analysis.
            $table->json('data')->nullable();
            // [{field, message}] — errors block the import, warnings don't.
            $table->json('errors')->nullable();
            $table->json('warnings')->nullable();
            // Patients sheet only: probable duplicate already in the center.
            $table->foreignId('duplicate_patient_id')->nullable()->constrained('patients')->nullOnDelete();
            // create | skip | link — chosen by the user for a duplicate.
            $table->string('decision', 10)->nullable();
            // What the row became once imported (patient/treatment/session id).
            $table->unsignedBigInteger('created_id')->nullable();
            $table->timestamps();

            $table->index(['import_batch_id', 'sheet']);
        });

        // Traceability ("imported on ... by ...") and undo.
        foreach (['patients', 'treatments', 'treatment_sessions'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->foreignId('import_batch_id')->nullable()->constrained('import_batches')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (['patients', 'treatments', 'treatment_sessions'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropConstrainedForeignId('import_batch_id');
            });
        }

        Schema::dropIfExists('import_rows');
        Schema::dropIfExists('import_batches');
    }
};
