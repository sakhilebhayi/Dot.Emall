<?php

namespace App\Console\Commands;

use App\Services\Guests\GuestData as Guests;
use Illuminate\Console\Command;

/** EA-8 S-2 (POPIA): the operator's way to answer a guest's request to see or erase what is held against their e-mail address. */
class GuestData extends Command
{
    protected $signature = 'emall:guest-data {action : export, erase or redact} {email? : the guest\'s e-mail address (not needed for redact)}';

    protected $description = 'Export or erase what is held against a guest e-mail address (orders placed without an account).';

    public function handle(Guests $guests): int
    {
        $email = (string) $this->argument('email');

        if ($this->argument('action') !== 'redact' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->error('That is not an e-mail address.');

            return self::FAILURE;
        }

        if ($this->argument('action') === 'redact') {
            $days = (int) config('emall.privacy.guest_contact_days', 0);

            if ($days <= 0) {
                $this->warn('No guest retention period is set (EMALL_GUEST_CONTACT_DAYS), so nothing was redacted.');

                return self::SUCCESS;
            }

            $this->info('Contact details removed from '.$guests->redactOlderThan($days)." order(s) older than {$days} days.");

            return self::SUCCESS;
        }

        if ($this->argument('action') === 'export') {
            $this->line((string) json_encode($guests->export($email), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        if ($this->argument('action') !== 'erase') {
            $this->error('The action is "export", "erase" or "redact".');

            return self::FAILURE;
        }

        $result = $guests->erase($email);
        $this->info("Contact details removed from {$result['erased']} order(s).");

        if ($result['left'] !== []) {
            $this->warn('Left alone because they are still open: '.implode(', ', $result['left']).'. Run it again once they are delivered or cancelled.');
        }

        return self::SUCCESS;
    }
}
