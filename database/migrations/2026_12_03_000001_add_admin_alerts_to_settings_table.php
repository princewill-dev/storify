<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            $table->boolean('system_alerts_enabled')
                ->default(false)
                ->after('greeting_modal_frequency');

            $table->string('system_alerts_frequency', 20)
                ->default('daily')
                ->after('system_alerts_enabled');

            $table->timestamp('system_alerts_last_sent_at')
                ->nullable()
                ->after('system_alerts_frequency');

            $table->boolean('instant_admin_alerts_enabled')
                ->default(false)
                ->after('system_alerts_last_sent_at');
        });
    }

    public function down(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            $table->dropColumn([
                'system_alerts_enabled',
                'system_alerts_frequency',
                'system_alerts_last_sent_at',
                'instant_admin_alerts_enabled',
            ]);
        });
    }
};
