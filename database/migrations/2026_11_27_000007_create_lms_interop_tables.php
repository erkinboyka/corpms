<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * P2-3: SCORM/CAPTIVATE package metadata, xAPI statement journal and
 * per-lesson mastery. Every table carries company_id; no global rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lms_scorm_packages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('course_id')->constrained('lms_courses')->cascadeOnDelete();
            $table->string('entry_url', 500);
            $table->string('version', 32)->nullable();
            $table->string('manifest_path', 500);
            $table->timestamps();

            $table->index(['company_id', 'course_id']);
        });

        Schema::create('lms_xapi_statements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('course_id')->nullable()->constrained('lms_courses')->nullOnDelete();
            $table->foreignId('lesson_id')->nullable()->constrained('lms_lessons')->nullOnDelete();
            $table->string('statement_uuid', 64)->unique();
            $table->string('verb', 255);
            $table->string('object_id', 500);
            $table->json('result')->nullable();
            $table->json('context')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'employee_id']);
            $table->index(['company_id', 'sent_at']);
        });

        Schema::table('lms_lesson_progress', function (Blueprint $table): void {
            $table->unsignedTinyInteger('mastery_score')->nullable()->after('status');
            $table->boolean('mastery_passed')->default(false)->after('mastery_score');
        });
    }

    public function down(): void
    {
        Schema::table('lms_lesson_progress', function (Blueprint $table): void {
            if (Schema::hasColumn('lms_lesson_progress', 'mastery_passed')) {
                $table->dropColumn('mastery_passed');
            }
            if (Schema::hasColumn('lms_lesson_progress', 'mastery_score')) {
                $table->dropColumn('mastery_score');
            }
        });

        Schema::dropIfExists('lms_xapi_statements');
        Schema::dropIfExists('lms_scorm_packages');
    }
};
