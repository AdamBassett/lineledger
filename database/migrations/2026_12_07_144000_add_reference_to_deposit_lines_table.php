<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deposit_lines', function (Blueprint $table) {
            $table->string('reference', 100)->nullable()->after('payment_method_id');
        });
    }

    public function down(): void
    {
        Schema::table('deposit_lines', function (Blueprint $table) {
            $table->dropColumn('reference');
        });
    }
};
