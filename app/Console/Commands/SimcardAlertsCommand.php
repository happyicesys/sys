<?php

namespace App\Console\Commands;

use App\Mail\SimcardAlertMail;
use App\Models\AlertEmailItem;
use App\Models\Operator;
use App\Models\Telco;
use App\Services\SimcardUsage\SimcardAlerts;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;

/**
 * SIM card alerts (Brian, 2026-11-06): email what needs a person, silent when
 * nothing does. Recipients: the active alert-email list of the operator in
 * config('simcard_usage.alerts.operator_code') (HIPL), like card-settlement:health.
 *
 *   php artisan simcards:alerts                 # daily digest (08:35)
 *   php artisan simcards:alerts --surge-only    # today's surges, each SIM once a day (hourly)
 *   php artisan simcards:alerts --dry-run       # print, send nothing
 *   php artisan simcards:alerts --to=me@x.com   # send to one address
 */
class SimcardAlertsCommand extends Command
{
    protected $signature = 'simcards:alerts
        {--surge-only : only today\'s data surges, each SIM at most once a day}
        {--dry-run : print the findings, send nothing}
        {--to= : send to this address instead of the alert list}';

    protected $description = 'Email SIM cards that need a person: surges, data running out, expiring, silent, mismatches';

    public function handle(): int
    {
        // A server with no usage API (lsh, IDN today) keeps no history.
        if (! Telco::whereNotNull('usage_provider')->exists()) {
            $this->info('No SIM card package has a usage API here — nothing to check.');

            return self::SUCCESS;
        }

        $surgeOnly = (bool) $this->option('surge-only');
        $sections = (new SimcardAlerts)->sections($surgeOnly);

        // The hourly run tells about a surging SIM once a day, not every hour.
        if ($surgeOnly && ! $this->option('dry-run')) {
            $today = now()->toDateString();
            foreach ($sections as $i => $section) {
                $sections[$i]['items'] = array_values(array_filter(
                    $section['items'],
                    fn ($item) => Cache::add("simcard-surge-alerted:{$item['simcard_id']}:{$today}", 1, now()->addDays(2))
                ));
            }
            $sections = array_values(array_filter($sections, fn ($s) => $s['items'] !== []));
        }

        foreach ($sections as $s) {
            $this->line("== {$s['title']} (".count($s['items']).')');
            foreach ($s['items'] as $item) {
                $this->line('  - '.$item['text']);
            }
        }
        if (! $sections) {
            $this->info('Nothing needs a person — no email.');

            return self::SUCCESS;
        }
        if ($this->option('dry-run')) {
            $this->comment('Dry run — nothing sent.');

            return self::SUCCESS;
        }

        $operatorId = Operator::withoutGlobalScopes()->where('code', config('simcard_usage.alerts.operator_code'))->value('id');
        $recipients = $this->option('to')
            ? collect([$this->option('to')])
            : ($operatorId ? AlertEmailItem::query()
                ->where('is_active', true)
                ->where('operator_id', $operatorId)
                ->pluck('email')->filter()->unique()->values() : collect());

        foreach ($recipients as $email) {
            Mail::to($email)->queue(new SimcardAlertMail($sections, now()->toDateTimeString(), $surgeOnly));
        }
        $this->info($recipients->isEmpty() ? 'No recipients.' : 'Sent to '.$recipients->implode(', '));

        return self::SUCCESS;
    }
}
