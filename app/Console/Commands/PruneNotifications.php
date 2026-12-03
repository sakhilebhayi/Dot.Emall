<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Notifications\DatabaseNotification;

/** EA-4 (E-05): read notices older than the keep period are removed; unread ones are never touched. Paused with the rest under the essential-only cron order. */
class PruneNotifications extends Command
{
    protected $signature = 'emall:notifications:prune {--days= : Keep read notices this many days}';

    protected $description = 'Delete read notifications older than the keep period (unread ones are never deleted).';

    public function handle(): int
    {
        $days = max(1, (int) ($this->option('days') ?: config('emall.notifications.keep_read_days', 90)));
        $removed = DatabaseNotification::query()->whereNotNull('read_at')->where('read_at', '<', now()->subDays($days))->delete();

        $this->info("Removed {$removed} read notification(s) older than {$days} days.");

        return self::SUCCESS;
    }
}
