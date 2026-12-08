<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('policies', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('scope', 16);
            $table->foreignId('group_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('computer_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('matcher', 16);
            $table->string('value', 1024);
            $table->string('signer')->nullable();
            $table->string('effect', 16);
            $table->integer('priority')->default(100);
            $table->timestamp('expires_at')->nullable();
            $table->string('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['scope', 'group_id', 'computer_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('policies');
    }
};
