<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('admin_account_requests')) {
            return;
        }

        Schema::create('admin_account_requests', function (Blueprint $table) {
            $table->id();
            $table->string('request_number', 32)->unique();
            $table->string('first_name', 100);
            $table->string('middle_name', 100)->nullable();
            $table->string('surname', 100);
            $table->string('email', 255)->index();
            $table->string('department', 100);
            $table->string('role', 50);
            $table->text('justification')->nullable();
            $table->string('status', 30)->default('pending')->index();
            $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('provisioned_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('sas_user_id', 100)->nullable();
            $table->string('reviewed_by_name', 150)->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_account_requests');
    }
};
