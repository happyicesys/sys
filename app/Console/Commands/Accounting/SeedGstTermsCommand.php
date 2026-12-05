<?php

namespace App\Console\Commands\Accounting;

use App\Models\Accounting\OperatorGstTerm as Term;
use App\Models\Operator;
use App\Support\OperatorScope;
use Illuminate\Console\Command;

/**
 * The first GST rules, Singapore only (Brian, 2026-12-05): HIPL's group at 9% from 2024-01-01; XO and
 * MSW sell through our accounts at GST 0 and wait for the accountant (principal or agent). Writes only
 * for an operator with no rule yet. Never run on LSH or IDN: their sales are not on HIPL's return.
 */
class SeedGstTermsCommand extends Command
{
    protected $signature = 'accounting:seed-gst-terms {--apply : write (default lists only)}';

    protected $description = 'Seed the first operator GST rules (Singapore server only)';

    /** Sell through our accounts at GST 0; the accountant decides (principal or agent). */
    public const UNDECIDED = ['XO', 'MSW'];

    /** Given no rule (off the return until a person adds one on the Settings tab). */
    public const LEFT_OUT = ['LEA', 'CB'];

    /** The rest of HIPL's group (OperatorScope, the one definition): standard-rated at 9%. */
    public static function standard(): array
    {
        return array_values(array_diff(OperatorScope::PARENT_GROUP_CODES, self::UNDECIDED, self::LEFT_OUT));
    }

    public const FROM = '2024-01-01';

    public function handle(): int
    {
        $ops = Operator::withoutGlobalScopes()->whereIn('code', [...self::standard(), ...self::UNDECIDED])->get(['id', 'code']);
        foreach ($ops as $op) {
            if (Term::where('operator_id', $op->id)->exists()) {
                $this->line("{$op->code}: has a rule already, left alone");

                continue;
            }
            $standard = in_array($op->code, self::standard(), true);
            $this->line("{$op->code}: ".($standard ? 'standard 9%' : 'undecided').' from '.self::FROM);
            if ($this->option('apply')) {
                Term::create([
                    'operator_id' => $op->id,
                    'effective_from' => self::FROM,
                    'treatment' => $standard ? Term::STANDARD : Term::UNDECIDED,
                    'rate_bps' => $standard ? 900 : 0,
                    'note' => 'First rule, seeded 2026-12-05',
                ]);
            }
        }
        if (! $this->option('apply')) {
            $this->warn('Nothing written. Add --apply.');
        }

        return self::SUCCESS;
    }
}
