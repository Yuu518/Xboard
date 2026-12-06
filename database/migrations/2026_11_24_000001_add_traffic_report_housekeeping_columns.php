<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_server_traffic_cursor', function (Blueprint $table) {
            $table->unsignedBigInteger('updated_at')->default(0)->index();
        });
        Schema::table('v2_server_traffic_pending', function (Blueprint $table) {
            $table->unsignedBigInteger('dispatched_at')->default(0)->index();
        });
    }

    public function down(): void
    {
        Schema::table('v2_server_traffic_pending', function (Blueprint $table) {
            $table->dropColumn('dispatched_at');
        });
        Schema::table('v2_server_traffic_cursor', function (Blueprint $table) {
            $table->dropColumn('updated_at');
        });
    }
};
