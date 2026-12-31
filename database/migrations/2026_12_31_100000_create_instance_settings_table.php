<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Instance-wide settings that the application writes itself, one row per key.
     *
     * An instance that already has monitors or notification channels was set up before CHECK_PRIVATE_NETWORKS
     * existed, when private networks were always reachable. It keeps that behaviour until the operator sets
     * CHECK_PRIVATE_NETWORKS (App\Monitoring\Net\PrivateNetworkMode); a new instance denies them.
     */
    public function up(): void
    {
        Schema::create('instance_settings', function (Blueprint $table): void {
            $table->string('key', 64)->primary();
            $table->string('value', 255);
            $table->timestamps();
        });

        if (DB::table('monitors')->exists() || DB::table('notification_channels')->exists()) {
            $now = now();
            DB::table('instance_settings')->insert([
                'key' => 'private_networks',
                'value' => 'allow',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('instance_settings');
    }
};
