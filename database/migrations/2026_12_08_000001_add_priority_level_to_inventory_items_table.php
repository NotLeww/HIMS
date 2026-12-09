<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_items', function (Blueprint $table) {
            $table->string('priority_level', 16)->default('medium')->after('abc_class');
            $table->index(['priority_level', 'status'], 'inventory_items_priority_status_index');
        });
    }

    public function down(): void
    {
        Schema::table('inventory_items', function (Blueprint $table) {
            $table->dropIndex('inventory_items_priority_status_index');
            $table->dropColumn('priority_level');
        });
    }
};
