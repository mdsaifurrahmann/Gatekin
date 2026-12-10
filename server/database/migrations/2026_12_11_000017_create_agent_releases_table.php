<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_releases', function (Blueprint $table) {
            $table->id();
            $table->string('version', 32);
            $table->string('platform', 32);
            $table->char('sha256', 64);
            $table->string('signature', 128);
            $table->unsignedBigInteger('size');
            $table->string('path');
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['version', 'platform']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_releases');
    }
};
