<?php

namespace App\Console\Commands;

use App\Enums\RefundStatus;
use App\Models\Refund;
use App\Services\RefundService;
use Illuminate\Console\Command;
use Throwable;

/**
 * EA-2 / F-06. Re-asks Paystack about refunds that are not settled: one still owed (Paystack timed out or was down) is found
 * at Paystack or sent, under RefundService::MAX_AUTOMATIC_ATTEMPTS; one Paystack accepted is marked refunded (and the buyer
 * told) or failed from Paystack's refund list, in case the webhook never arrived. Scheduled hourly; safe to run twice: a
 * refund is never sent while Paystack may already hold it (RefundService::submit()).
 */
class RecheckRefunds extends Command
{
    protected $signature = 'emall:refunds-recheck';

    protected $description = 'Re-check refunds that are still owed or still processing at Paystack, and settle them';

    public function handle(RefundService $refunds): int
    {
        $checked = 0;
        $settled = 0;
        $failed = 0;

        Refund::query()
            ->where(fn ($q) => $q
                // Left alone for a few minutes so a refund being sent right now by checkout or an operator is not raced.
                ->where(fn ($p) => $p->where('status', RefundStatus::Pending->value)->where('attempts', '<', RefundService::MAX_AUTOMATIC_ATTEMPTS)->where('updated_at', '<=', now()->subMinutes(5)))
                ->orWhere(fn ($s) => $s->where('status', RefundStatus::Submitted->value)->whereNotNull('provider_refund_id')->where('submitted_at', '<=', now()->subMinutes(30))))
            ->orderBy('id')
            ->limit(200)
            ->get()
            ->each(function (Refund $refund) use ($refunds, &$checked, &$settled, &$failed) {
                $checked++;
                $before = $refund->status;

                try {
                    if ($refunds->recheck($refund)->status !== $before) {
                        $settled++;
                    }
                } catch (Throwable $e) {
                    $failed++;
                    report($e);
                }
            });

        $this->info("Checked {$checked} refund(s); {$settled} moved on.".($failed > 0 ? " {$failed} could not be checked; see the error log." : ''));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
