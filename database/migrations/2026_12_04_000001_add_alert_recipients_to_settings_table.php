<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which platform admins receive the alert emails.
 *
 * Stored on the settings singleton as a list of user ids rather than on the
 * users table: the choice is a platform-alerting decision, it is made on one
 * screen, and it applies to both the periodic digest and the instant alerts.
 * Ids are resolved against active platform admins at send time, so a selection
 * that includes a suspended (or since-demoted) admin simply stops receiving.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            $table->json('admin_alert_recipient_ids')
                ->nullable()
                ->after('instant_admin_alerts_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            $table->dropColumn('admin_alert_recipient_ids');
        });
    }
};
