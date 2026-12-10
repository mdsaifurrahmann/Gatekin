<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('groups', function (Blueprint $table) {
            $table->string('storage_mode', 16)->default('allow')->after('auto_approve_catalog');
        });

        Schema::create('storage_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('device_id', 255);
            $table->string('name', 255);
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['group_id', 'device_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storage_devices');
        Schema::table('groups', function (Blueprint $table) {
            $table->dropColumn('storage_mode');
        });
    }
};
