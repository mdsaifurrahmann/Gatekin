<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('approval_requests', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            $table->foreignId('computer_id')->constrained()->cascadeOnDelete();
            $table->string('username')->nullable();
            $table->string('file_name');
            $table->string('path', 1024);
            $table->string('sha256', 64);
            $table->string('publisher')->nullable();
            $table->text('reason')->nullable();
            $table->string('status', 16)->default('pending')->index();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_scope', 16)->nullable();
            $table->string('decision_duration', 16)->nullable();
            $table->string('decision_note')->nullable();
            $table->foreignId('policy_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->index(['computer_id', 'sha256', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('approval_requests');
    }
};
