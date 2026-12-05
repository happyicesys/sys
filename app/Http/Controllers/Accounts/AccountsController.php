<?php

namespace App\Http\Controllers\Accounts;

use App\Http\Controllers\Controller;
use App\Jobs\Reconciliation\RebuildAccountingDayTotals;
use App\Models\Accounting\OperatorGstTerm;
use App\Models\Accounting\ReconciliationNote;
use App\Models\Operator;
use App\Services\CardSettlement\CardSettlementUpload;
use App\Services\CardSettlement\ParserRegistry;
use App\Services\Reconciliation\GstQuarter;
use App\Services\Reconciliation\QuarterReview;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Transactions → GST & Reconciliation (`/accounts`, Brian 2026-12-05). One page, tabs GST · Files ·
 * Settings, one quarter picker. The return covers every operator on it, so the page is for HappyIce
 * (HIPL) staff only, whatever their role says.
 */
class AccountsController extends Controller
{
    public function __construct()
    {
        $this->middleware(['permission:read bank-reconciliations'])->only(['index']);
        $this->middleware(['permission:update bank-reconciliations'])->only(['confirmDayComplete', 'undoDayComplete', 'refresh']);
        $this->middleware(['permission:create card-settlements'])->only(['upload']);
        $this->middleware(['permission:update accounting-settings'])->only(['storeTerm']);
    }

    public function index(Request $request, QuarterReview $review)
    {
        $this->ensureHipl($request);
        $request->validate([
            'q' => ['nullable', 'regex:/^20\d{2}Q[1-4]$/'],
            'tab' => ['nullable', Rule::in(['gst', 'files', 'settings'])],
        ]);

        $quarter = GstQuarter::parse($request->input('q'));
        $canSettings = $request->user()->can('read accounting-settings');

        return Inertia::render('Accounts/Index', [
            'tab' => $request->input('tab', 'gst'),
            'quarters' => GstQuarter::options(),
            'review' => $review->build($quarter),
            'terms' => fn () => $canSettings ? $this->terms() : null,
            'canSettings' => $canSettings,
        ]);
    }

    /**
     * Files tab drop box: NETS daily files, several at once. Each file is identified by reading it
     * (no type to choose); a file whose exact bytes are already in is refused, never stored twice.
     */
    public function upload(Request $request, CardSettlementUpload $upload)
    {
        $this->ensureHipl($request);
        $request->validate([
            'files' => ['required', 'array', 'max:20'],
            'files.*' => ['file', 'max:'.(int) config('card_settlement.max_upload_kb', 20480)],
        ]);

        $results = [];
        foreach ($request->file('files') as $file) {
            $name = $file->getClientOriginalName();
            if ($copy = $upload->existingCopy($file)) {
                $results[] = ['file' => $name, 'ok' => false, 'message' => CardSettlementUpload::refusal($copy)];

                continue;
            }
            try {
                $parsed = ParserRegistry::for('nets')->parse($file->getRealPath());
            } catch (\Throwable) {
                $results[] = ['file' => $name, 'ok' => false, 'message' => __('Not a NETS daily file, so it was not stored.')];

                continue;
            }
            if ($parsed->cutoverDate === null || $parsed->rows === []) {
                $results[] = ['file' => $name, 'ok' => false, 'message' => __('Not a NETS daily file, so it was not stored.')];

                continue;
            }
            $report = $upload->store($file, 'nets', $request->user()->id);
            $results[] = [
                'file' => $name, 'ok' => true, 'report_id' => $report->id,
                'message' => __('NETS file for :day is in. Matching runs in the background.', [
                    'day' => CarbonImmutable::parse($parsed->cutoverDate)->format('d M Y'),
                ]),
            ];
        }

        return response()->json(['results' => $results]);
    }

    /** "It is complete": a low NETS count that was real. */
    public function confirmDayComplete(Request $request, string $date)
    {
        $this->ensureHipl($request);
        $day = $this->date($date);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);
        ReconciliationNote::firstOrCreate(
            ['kind' => ReconciliationNote::NETS_DAY_COMPLETE, 'subject' => $day],
            ['note' => $data['note'] ?? null, 'created_by' => $request->user()->id],
        );

        return back()->with('success', __('Marked complete.'));
    }

    public function undoDayComplete(Request $request, string $date)
    {
        $this->ensureHipl($request);
        ReconciliationNote::where('kind', ReconciliationNote::NETS_DAY_COMPLETE)
            ->where('subject', $this->date($date))->delete();

        return back();
    }

    /** Rebuild a quarter's day totals now (they also follow every rollup rebuild and run nightly). */
    public function refresh(Request $request)
    {
        $this->ensureHipl($request);
        $quarter = GstQuarter::parse($request->input('q'));
        $lock = Cache::lock('accounts:refresh:'.$quarter->key(), 120);
        if (! $lock->get()) {
            return back()->with('success', __('Already refreshing. The figures update within a few minutes.'));
        }
        $last = min($quarter->end(), CarbonImmutable::today());
        for ($d = $quarter->start(); $d->lte($last); $d = $d->addDay()) {
            RebuildAccountingDayTotals::dispatch($d->toDateString())->onQueue('low');
        }

        return back()->with('success', __('Refreshing the figures. They update within a few minutes.'));
    }

    /** A new rule from a date. Rules are never edited: the newest one from a date wins from that date. */
    public function storeTerm(Request $request)
    {
        $this->ensureHipl($request);
        $data = $request->validate([
            'operator_id' => ['required', 'integer', 'exists:operators,id'],
            'effective_from' => ['required', 'date_format:Y-m-d'],
            'treatment' => ['required', Rule::in(OperatorGstTerm::TREATMENTS)],
            'rate_percent' => ['nullable', 'numeric', 'min:0', 'max:50', 'required_if:treatment,'.OperatorGstTerm::STANDARD],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $exists = OperatorGstTerm::where('operator_id', $data['operator_id'])
            ->whereDate('effective_from', $data['effective_from'])->exists();
        if ($exists) {
            return back()->withErrors(['effective_from' => __('This operator already has a rule from that date. Pick another date.')]);
        }

        OperatorGstTerm::create([
            'operator_id' => $data['operator_id'],
            'effective_from' => $data['effective_from'],
            'treatment' => $data['treatment'],
            'rate_bps' => $data['treatment'] === OperatorGstTerm::STANDARD ? (int) round($data['rate_percent'] * 100) : 0,
            'note' => $data['note'] ?? null,
            'created_by' => $request->user()->id,
        ]);

        return back()->with('success', __('Saved.'));
    }

    private function terms(): array
    {
        return [
            'operators' => Operator::withoutGlobalScopes()->orderBy('code')->get(['id', 'code', 'name'])
                ->map(fn ($o) => ['id' => $o->id, 'name' => $o->code.' - '.$o->name])->all(),
            'rows' => OperatorGstTerm::with('creator:id,name')
                ->orderByDesc('effective_from')->orderByDesc('id')->get()
                ->map(fn ($t) => [
                    'id' => $t->id,
                    'operator_id' => $t->operator_id,
                    'effective_from' => $t->effective_from->toDateString(),
                    'treatment' => $t->treatment,
                    'rate_bps' => $t->rate_bps,
                    'note' => $t->note,
                    'by' => $t->creator?->name,
                    'at' => $t->created_at?->toDateTimeString(),
                ])->all(),
        ];
    }

    private function date(string $date): string
    {
        abort_unless(preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && strtotime($date), 404);

        return $date;
    }

    private function ensureHipl(Request $request): void
    {
        $code = Operator::withoutGlobalScopes()->whereKey((int) $request->user()?->operator_id)->value('code');
        abort_unless($code === 'HIPL', 403);
    }
}
