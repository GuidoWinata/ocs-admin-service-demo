<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('desktop_releases', function (Blueprint $table): void {
            $table->id();
            $table->string('version', 32)->unique();
            $table->unsignedInteger('version_major');
            $table->unsignedInteger('version_minor');
            $table->unsignedInteger('version_patch');
            $table->text('notes')->nullable();
            $table->string('directory')->unique();
            $table->text('signature');
            $table->char('sha256', 64);
            $table->unsignedBigInteger('size');
            $table->string('status', 20)->default('draft')->index();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'version_major', 'version_minor', 'version_patch'], 'desktop_release_latest');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('desktop_releases');
    }
};
