<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What was asked for. The folder of the packages is built again from here.
        Schema::create('wanted_packages', static function (Blueprint $table): void {
            $table->string('name')->primary();
            // Exact: nothing changes version by itself.
            $table->string('version', 100);
            // Why it is not in use, when it no longer fits the core.
            $table->text('left_out')->nullable();
            $table->timestamps();
        });

        Schema::create('package_changes', static function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 20);
            $table->string('package');
            $table->string('version', 100)->nullable();
            $table->string('status', 20)->index();
            $table->string('problem', 40)->nullable();
            $table->text('message')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('package_changes');
        Schema::dropIfExists('wanted_packages');
    }
};
