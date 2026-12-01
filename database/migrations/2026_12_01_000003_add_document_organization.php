<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * DOC-02: папки и теги документов, а также связи документа с CRM и проектом.
 * Все сущности tenant-scoped по company_id; сами документы уже привязаны к компании.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_folders', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('color', 16)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'name']);
        });

        Schema::create('document_tags', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('color', 16)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'name']);
        });

        Schema::create('document_tag', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('document_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained('document_tags')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['document_id', 'tag_id']);
            $table->index(['tag_id', 'document_id']);
        });

        Schema::table('documents', static function (Blueprint $table): void {
            $table->foreignId('folder_id')->nullable()->after('category_id')
                ->constrained('document_folders')->nullOnDelete();
            $table->foreignId('crm_client_id')->nullable()->after('task_id')
                ->constrained('crm_clients')->nullOnDelete();
            $table->foreignId('crm_deal_id')->nullable()->after('crm_client_id')
                ->constrained('crm_deals')->nullOnDelete();
            $table->foreignId('project_id')->nullable()->after('crm_deal_id')
                ->constrained('projects')->nullOnDelete();

            $table->index(['company_id', 'folder_id']);
            $table->index(['company_id', 'crm_client_id']);
            $table->index(['company_id', 'crm_deal_id']);
            $table->index(['company_id', 'project_id']);
        });
    }

    public function down(): void
    {
        Schema::table('documents', static function (Blueprint $table): void {
            $table->dropForeign(['folder_id']);
            $table->dropForeign(['crm_client_id']);
            $table->dropForeign(['crm_deal_id']);
            $table->dropForeign(['project_id']);
            $table->dropIndex(['company_id', 'folder_id']);
            $table->dropIndex(['company_id', 'crm_client_id']);
            $table->dropIndex(['company_id', 'crm_deal_id']);
            $table->dropIndex(['company_id', 'project_id']);
            $table->dropColumn(['folder_id', 'crm_client_id', 'crm_deal_id', 'project_id']);
        });

        Schema::dropIfExists('document_tag');
        Schema::dropIfExists('document_tags');
        Schema::dropIfExists('document_folders');
    }
};
