<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('software', function (Blueprint $table) {
            $table->id();
            $table->foreignId('computer_id')->constrained()->cascadeOnDelete();
            $table->string('key');
            $table->string('name');
            $table->string('version', 64)->nullable();
            $table->string('publisher')->nullable();
            $table->string('bundle_id')->nullable();
            $table->string('path', 1024)->nullable();
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->unique(['computer_id', 'key']);
            $table->index('name');
        });

        Schema::table('computers', function (Blueprint $table) {
            $table->timestamp('inventory_at')->nullable()->after('last_seen_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('software');
        Schema::table('computers', function (Blueprint $table) {
            $table->dropColumn('inventory_at');
        });
    }
};
