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

        // EA-8 E-6: unread notices were never pruned, so one account could collect them without end. A year unread is long enough.
        $unreadDays = max($days, (int) config('emall.notifications.keep_unread_days', 365));
        $stale = DatabaseNotification::query()->whereNull('read_at')->where('created_at', '<', now()->subDays($unreadDays))->delete();

        $this->info("Removed {$removed} read notification(s) older than {$days} days and {$stale} unread one(s) older than {$unreadDays} days.");

        return self::SUCCESS;
    }
}
