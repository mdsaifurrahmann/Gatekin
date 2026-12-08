<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('computers', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('group_id')->constrained()->restrictOnDelete();
            $table->string('hostname');
            $table->string('os', 16);
            $table->string('os_version')->nullable();
            $table->string('arch', 16)->nullable();
            $table->string('agent_version', 32)->nullable();
            $table->text('secret');
            $table->string('mode', 16)->nullable();
            $table->timestamp('mode_until')->nullable();
            $table->string('reported_mode', 16)->nullable();
            $table->string('policy_hash', 64)->nullable();
            $table->string('logged_in_user')->nullable();
            $table->string('last_ip', 45)->nullable();
            $table->timestamp('last_seen_at')->nullable()->index();
            $table->timestamp('fast_poll_until')->nullable();
            $table->timestamp('tamper_detected_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('computers');
    }
};
