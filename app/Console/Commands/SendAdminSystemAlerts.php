<?php

namespace App\Console\Commands;

use App\Services\Admin\AdminAlertService;
use Illuminate\Console\Command;

class SendAdminSystemAlerts extends Command
{
    protected $signature = 'admin:send-system-alerts {--force : Send immediately regardless of toggle or interval}';

    protected $description = 'Send scheduled platform system update summary emails to all active admin accounts';

    public function handle(AdminAlertService $alerts): int
    {
        $force = (bool) $this->option('force');
        $sent = $alerts->sendSystemSummary($force);

        if ($sent) {
            $this->info('Admin system update alert queued.');
        } else {
            $this->line('Admin system update alert skipped (disabled, not due yet, or no recipients).');
        }

        return self::SUCCESS;
    }
}
