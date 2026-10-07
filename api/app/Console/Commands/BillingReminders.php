<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\BillingStatus;
use App\Models\Tenant;
use App\Notifications\Billing\PurgeWarningNotification;
use App\Notifications\Billing\TrialEndingNotification;
use App\Services\Billing\BillingNotifier;
use Illuminate\Console\Command;
use Throwable;

class BillingReminders extends Command
{
    protected $signature = 'gesfar:billing-reminders';

    protected $description = 'Envía los avisos de fin de prueba y de borrado próximo';

    public function handle(BillingNotifier $notifier): int
    {
        $trialDays = array_map('intval', (array) config('gesfar.billing.trial_reminder_days'));
        $purgeDays = array_map('intval', (array) config('gesfar.billing.purge_reminder_days'));
        $today = now('Europe/Madrid')->startOfDay();
        $failed = 0;

        Tenant::query()->where('billing_status', BillingStatus::Trialing->value)->whereNotNull('trial_ends_at')
            ->eachById(function (Tenant $tenant) use ($notifier, $trialDays, $today, &$failed): void {
                try {
                    $daysLeft = (int) round($today->diffInDays($tenant->trial_ends_at->copy()->setTimezone('Europe/Madrid')->startOfDay(), false));
                    if (in_array($daysLeft, $trialDays, true)) {
                        $notifier->notifyOwners($tenant, "trial_{$daysLeft}d", $tenant->trial_ends_at->toDateString(), new TrialEndingNotification($daysLeft, $tenant->trial_ends_at));
                    }
                } catch (Throwable $e) {
                    report($e);
                    $failed++;
                    $this->error("Error en el cliente {$tenant->id}: {$e->getMessage()}");
                }
            });

        Tenant::query()->where('billing_status', BillingStatus::Expired->value)->whereNotNull('purge_scheduled_at')
            ->eachById(function (Tenant $tenant) use ($notifier, $purgeDays, $today, &$failed): void {
                try {
                    $daysLeft = (int) round($today->diffInDays($tenant->purge_scheduled_at->copy()->setTimezone('Europe/Madrid')->startOfDay(), false));
                    if (in_array($daysLeft, $purgeDays, true)) {
                        $notifier->notifyOwners($tenant, "purge_{$daysLeft}d", $tenant->purge_scheduled_at->toDateString(), new PurgeWarningNotification($daysLeft, $tenant->purge_scheduled_at));
                    }
                } catch (Throwable $e) {
                    report($e);
                    $failed++;
                    $this->error("Error en el cliente {$tenant->id}: {$e->getMessage()}");
                }
            });

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
