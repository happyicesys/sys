<?php

namespace App\Mail;

use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;

/**
 * simcards:alerts — SIM cards that need a person. Never sent when none do.
 */
class SimcardAlertMail extends Mailable implements ShouldQueue
{
    use Queueable;

    // Named so it never collides with the view's `$generatedAt` (a Carbon):
    // a Mailable's public properties are merged INTO the view data and win.
    public function __construct(public array $sections, public string $generatedAtIso, public bool $surgeOnly = false) {}

    public function build()
    {
        $count = collect($this->sections)->sum(fn ($s) => count($s['items']));
        $date = Carbon::parse($this->generatedAtIso)->format('Y-m-d');

        return $this
            ->subject($this->surgeOnly
                ? sprintf('SIM cards: data surge on %d SIM(s) (%s)', $count, $date)
                : sprintf('SIM cards: %d item(s) need attention (%s)', $count, $date))
            ->view('emails.simcard-alerts', [
                'sections' => $this->sections,
                'generatedAt' => Carbon::parse($this->generatedAtIso),
            ]);
    }
}
