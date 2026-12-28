<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('drafts', static function (Blueprint $table): void {
            // The caller's: a request sent twice finds its own draft.
            $table->uuid('id')->primary();
            // The name of the token. A new token with the same name is the same program.
            $table->string('program', 100);
            $table->foreignId('entry_version_id')->unique()->constrained('entry_versions')->cascadeOnDelete();
            $table->timestamp('taken_over_at')->nullable();
            $table->timestamps();
            $table->index(['program', 'taken_over_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('drafts');
    }
};
