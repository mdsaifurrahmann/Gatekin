<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hash_reputations', function (Blueprint $table) {
            $table->string('sha256', 64)->primary();
            $table->boolean('found');
            $table->unsignedSmallInteger('malicious')->default(0);
            $table->unsignedSmallInteger('suspicious')->default(0);
            $table->unsignedSmallInteger('harmless')->default(0);
            $table->unsignedSmallInteger('undetected')->default(0);
            $table->string('label')->nullable();
            $table->timestamp('checked_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hash_reputations');
    }
};
