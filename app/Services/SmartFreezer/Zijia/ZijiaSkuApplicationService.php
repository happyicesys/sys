<?php

namespace App\Services\SmartFreezer\Zijia;

use App\Jobs\CheckZijiaSkuReceipt;
use App\Jobs\SubmitZijiaSkuApplication;
use App\Models\Operator;
use App\Models\Product;
use App\Models\User;
use App\Models\ZijiaSkuApplication;
use App\Models\ZijiaSkuApplicationEvent;
use App\Support\SupplierName;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Smart Freezer AI Training (Brian, 2026-10-06): a product is submitted to Zijia's algorithm for
 * modelling from Product → Edit (算法服务接口文档 §5 `sys.sku.sync.put`), and their approval
 * callback (§7) comes back to /api/smart-freezer/zijia/sku/notify carrying our application number.
 *
 * The only writer of `zijia_sku_applications` and their event log. Every exchange is an event:
 * the draft saved, photos added or removed, the exact envelope sent, their answer, the callback,
 * and what it did to the product's barcode. The barcode itself is only ever set on approval
 * (ZijiaSkuApprovalService) — sending an unapproved barcode makes Zijia reject whole sessions.
 *
 * No separate package photo (Brian, 2026-12-08, Oreo Cheese Cake: the product thumbnail went to Zijia as the package
 * photo, a drawn picture, and Zijia want every training photo to look like the real pack). Their `packageImageUrl` is
 * required, so it is always the FIRST top-view photo, set on every draft save and again before a send
 * (packageImageFrom); nothing else is uploaded or carried over for it.
 *
 * Every photo it sends is square (Zijia, 2026-10-09), padded by ZijiaTrainingPhoto: an upload is
 * squared as it is saved, a link the draft starts with (the product thumbnail, photos copied from
 * an earlier or vms4 application) is squared on the next save and again at submit; one that still
 * could not be is listed on the page and left to Zijia.
 */
class ZijiaSkuApplicationService
{
    /** §5.3 商品分类 */
    public const CATEGORIES = [
        1 => '饮品 Drinks', 2 => '药品 Medicine', 3 => '保健品 Health supplements', 4 => '零食 Snacks',
        5 => '香烟 Cigarettes', 6 => '调味品 Condiments', 7 => '日用品 Daily goods', 8 => '米面 Rice & noodles',
        9 => '食用油 Cooking oil', 10 => '高桶装 Tall tub', 11 => '单根装 Single stick', 12 => '整板装 Full board',
        99 => '其他 Other',
    ];

    /** §5.3 包装类型 */
    public const PACKAGE_TYPES = [
        1 => '瓶装 Bottle', 2 => '罐装 Can', 3 => '袋装 Bag', 4 => '盒装 Box', 5 => '桶装 Tub', 6 => '箱装/塑包 Case / shrink pack',
        7 => '扁袋装 Flat bag', 8 => '大袋装 Large bag', 9 => '袋盒混装 Bag + box', 10 => '高桶装 Tall tub',
        11 => '单根装 Single stick', 12 => '整板装 Full board', 13 => '玻璃瓶装 Glass bottle', 14 => '米面袋装 Rice/flour bag',
        15 => '塑料瓶装 Plastic bottle', 16 => '塑料罐装 Plastic jar', 17 => '玻璃罐装 Glass jar', 18 => '塑料桶装 Plastic tub',
        99 => '其他 Other',
    ];

    /**
     * Brand, Category and Package type are never asked (Brian, 2026-12-07): every application says 其他 / Other. We sort
     * products by mark1's own Category / SubCategory, and their Package type had to be picked or the submit was
     * refused. Forced on every draft save and again before a send, so a draft saved before this sends Other too.
     */
    public const FIXED_FIELDS = ['brand_name' => '其他/其他', 'category' => 99, 'package_type' => 99];

    /** Photo slots of `skuModelPic`; `high` is required (≥ 1, Zijia suggests 5–10). */
    public const ANGLES = ['high', 'horizontal', 'low'];

    private const UNIT_ZH = ['g' => '克', 'kg' => '千克', 'ml' => '毫升', 'L' => '升', 'pcs' => '个'];

    /**
     * The service provider's naming rule (2026-12-09): name = Brand + Name + Spec ("EATZ EXPRESS Japanese Chicken
     * Yakiniku with Katsuo Furikake 350g"), the spec filled too; with no definite spec the name leaves it out and the
     * spec is sent as 1 g. A blank spec is therefore sent as this. Staff type the plain name: `nameToSend()`.
     */
    public const SPEC_UNKNOWN = '1克';

    public function __construct(
        private readonly ZijiaAlgorithmClient $client,
        private readonly ZijiaTrainingPhoto $photos,
        private readonly ZijiaPlannedBarcode $codes,
    ) {}

    /** Everything the Product → Edit section needs. */
    public function pageData(Product $product): array
    {
        $current = $this->current($product);

        return [
            'configured' => $this->client->isConfigured(),
            // The product's barcode now — what the AI is asked to look for (set on approval).
            'product_barcode' => $product->barcode ?: null,
            // The barcode chosen in mark1 for Zijia's portal, waiting for their approval (ZijiaPlannedBarcode).
            'planned_barcode' => $product->zijia_planned_barcode ?: null,
            // Registered with Zijia and looks like this product: asked, never linked by itself.
            'suggestions' => blank($product->barcode) ? (app(ZijiaSkuLinks::class)->suggestionsForProducts([$product->id])[$product->id] ?? []) : [],
            'planned_barcode_at' => $product->zijia_planned_barcode_at?->format('ymd h:i a'),
            'application' => $current ? $this->present($current) : null,
            'history' => ZijiaSkuApplication::query()->where('product_id', $product->id)->orderByDesc('id')
                ->get(['id', 'application_no', 'status', 'source', 'product_code', 'submitted_at', 'decided_at', 'decision_msg', 'last_error'])
                ->map(fn ($a) => ['id' => $a->id, 'application_no' => $a->application_no, 'status' => $a->state(), 'source' => $a->source, 'product_code' => $a->product_code,
                    'submitted_at' => $a->submitted_at?->format('ymd h:i a'), 'decided_at' => $a->decided_at?->format('ymd h:i a'), 'decision_msg' => SupplierName::hide($a->decision_msg)])
                ->all(),
            'defaults' => $this->defaults($product),
            // Put in front of the name at send (nameToSend): the product's operator code.
            'brand' => self::brandFor($product),
            'categoryOptions' => self::options(self::CATEGORIES),
            'packageTypeOptions' => self::options(self::PACKAGE_TYPES),
            // PHP drops every file past max_file_uploads from a request without an error, so the
            // page holds a save to this many new photos.
            'max_files_per_save' => max(1, (int) ini_get('max_file_uploads') ?: 20),
            'square_edge' => ZijiaTrainingPhoto::MAX_EDGE,
        ];
    }

    /**
     * The application the section shows: one being worked on (draft) or waiting for Zijia comes
     * first — a vms4 mirror refreshed later must never hide it — else the latest.
     */
    public function current(Product $product): ?ZijiaSkuApplication
    {
        $query = fn () => ZijiaSkuApplication::query()->with('events', 'submitter:id,name')->where('product_id', $product->id)->latest('id');
        $open = $query()->whereIn('status', [ZijiaSkuApplication::STATUS_DRAFT, ZijiaSkuApplication::STATUS_SUBMITTED])->first();

        // Approved in their portal since under the code the product carries: an older draft here was overtaken, and
        // sending it would only be refused as a duplicate.
        if ($open?->status === ZijiaSkuApplication::STATUS_DRAFT && filled($product->barcode)) {
            $portal = $query()->where('source', ZijiaSkuApplication::SOURCE_VMS4)->where('status', ZijiaSkuApplication::STATUS_APPROVED)
                ->where('product_code', trim((string) $product->barcode))->where('id', '>', $open->id)->first();
            if ($portal !== null) {
                return $portal;
            }
        }

        return $open ?? $query()->first();
    }

    /** The values a new draft starts from: what mark1 already knows about the product. */
    public function defaults(Product $product): array
    {
        $spec = null;
        if ((float) $product->measurement_value > 0 && $product->measurement_unit) {
            $value = rtrim(rtrim(number_format((float) $product->measurement_value, 2, '.', ''), '0'), '.');
            $spec = $value.(self::UNIT_ZH[$product->measurement_unit] ?? $product->measurement_unit);
        }

        return [
            'sku_name' => trim((string) $product->name),
            'spec' => $spec,
        ] + self::FIXED_FIELDS + [
            'product_code' => ($product->barcode ?: $product->zijia_planned_barcode) ?: null,
            'package_image_url' => null,
            'model_pics' => ['high' => [], 'horizontal' => [], 'low' => []],
        ];
    }

    /**
     * Saves the draft: fields, new photos, removed photos. A submitted / approved application is
     * not touched — $startNew begins a fresh draft from it (a new pack, a re-application).
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, list<UploadedFile>>  $photos  angle => files
     * @param  list<string>  $removeUrls
     */
    public function saveDraft(Product $product, array $data, array $photos, array $removeUrls, ?User $user): ZijiaSkuApplication
    {
        // Refused before any photo is processed (one indexed read, no event log); checked again
        // under the transaction.
        $this->assertWritable(ZijiaSkuApplication::query()->where('product_id', $product->id)
            ->whereIn('status', [ZijiaSkuApplication::STATUS_DRAFT, ZijiaSkuApplication::STATUS_SUBMITTED])
            ->latest('id')->first());

        // Squaring and uploading take ~0.1–0.7 s a photo, so they run before the transaction: a
        // batch never holds the application row open. Files are content-named, so a retried save
        // writes the same paths, and a refused one leaves only unreferenced files.
        $added = [];
        foreach (self::ANGLES as $angle) {
            foreach ($photos[$angle] ?? [] as $file) {
                $added[] = ['angle' => $angle, 'name' => $file->getClientOriginalName()] + $this->photos->storeUpload($file, $product->id);
            }
        }

        $app = DB::transaction(function () use ($product, $data, $added, $removeUrls, $user) {
            $current = $this->current($product);
            if ($current === null || ! $current->isEditable()) {
                $this->assertWritable($current);
                $seed = $current ? $current->only(['sku_name', 'brand_name', 'spec', 'category', 'package_type', 'product_code', 'package_image_url', 'model_pics'])
                    : $this->defaults($product);
                $current = ZijiaSkuApplication::query()->create($seed + [
                    'product_id' => $product->id,
                    'application_no' => $this->newApplicationNo($product),
                    'status' => ZijiaSkuApplication::STATUS_DRAFT,
                ]);
                $this->event($current, 'draft.created', $user, ['from' => $seed === $this->defaults($product) ? 'product' : 'previous application']);
            }

            $fields = array_intersect_key($data, array_flip(['sku_name', 'spec'])); // never product_code: generated on submit
            $fields = array_map(fn ($v) => is_string($v) ? trim($v) : $v, $fields) + self::FIXED_FIELDS;
            $pics = array_merge(['high' => [], 'horizontal' => [], 'low' => []], (array) $current->model_pics);

            $removed = [];
            foreach (self::ANGLES as $angle) {
                $keep = array_values(array_diff($pics[$angle], $removeUrls));
                $removed = array_merge($removed, array_values(array_diff($pics[$angle], $keep)));
                $pics[$angle] = $keep;
            }
            foreach ($added as $photo) {
                if (! in_array($photo['url'], $pics[$photo['angle']], true)) {
                    $pics[$photo['angle']][] = $photo['url'];
                }
            }
            $fields['package_image_url'] = self::packageImageFrom($pics);

            $current->fill($fields + ['model_pics' => $pics]);
            $changed = array_keys($current->getDirty());
            $current->save();

            if ($changed !== [] || $added !== [] || $removed !== []) {
                $this->event($current, 'draft.saved', $user, array_filter([
                    'changed' => array_values(array_diff($changed, ['model_pics'])) ?: null,
                    'photos_added' => $added ?: null,
                    'photos_removed' => $removed ?: null,
                ]));
            }

            return $current;
        });

        $this->squareCarriedOver($app, $user);

        return $app->fresh(['events', 'submitter:id,name']);
    }

    /**
     * A replicated product starts where the original stands with Zijia. Approved under the code both now carry: the
     * approval comes along, with its photos (Brian, 2026-12-03). Otherwise the same form and photos as a DRAFT under its
     * own application number; a code Zijia is still reviewing becomes its planned code, linked when they approve.
     * Nothing is sent. The photos are the original's links (never deleted).
     */
    public function copyDraft(Product $from, Product $to, ?User $user): ?ZijiaSkuApplication
    {
        if (ZijiaSkuApplication::query()->where('product_id', $to->id)->exists()) {
            return null;
        }
        if (filled($to->barcode) && ($approved = $this->copyApproval($from, $to, $user)) !== null) {
            return $approved;
        }
        $source = $this->current($from);
        if ($source === null) {
            return null;
        }
        if (blank($to->barcode) && blank($to->zijia_planned_barcode) && $source->status === ZijiaSkuApplication::STATUS_SUBMITTED && filled($source->product_code)) {
            $to->forceFill(['zijia_planned_barcode' => $source->product_code, 'zijia_planned_barcode_at' => now()])->save();
        }

        $draft = ZijiaSkuApplication::query()->create(
            $source->only(['sku_name', 'brand_name', 'spec', 'category', 'package_type', 'package_image_url', 'model_pics']) + [
                'product_id' => $to->id,
                'application_no' => $this->newApplicationNo($to),
                'status' => ZijiaSkuApplication::STATUS_DRAFT,
            ]
        );
        $this->event($draft, 'draft.created', $user, ['from' => 'replicated from '.$from->code, 'application_no' => $source->application_no]);

        return $draft;
    }

    /** The approval the original's code was given, as the copy's own library mirror (kept up to date by the sync). */
    private function copyApproval(Product $from, Product $to, ?User $user): ?ZijiaSkuApplication
    {
        $source = ZijiaSkuApplication::query()->where('product_id', $from->id)->where('status', ZijiaSkuApplication::STATUS_APPROVED)
            ->where('product_code', trim((string) $to->barcode))->latest('id')->first();
        if ($source === null) {
            return null;
        }
        $copy = ZijiaSkuApplication::query()->create(
            $source->only(['sku_name', 'brand_name', 'spec', 'category', 'package_type', 'product_code', 'package_image_url', 'model_pics',
                'zijia_sku_id', 'sys_sku_id', 'decided_at', 'library_entry', 'library_updated_at']) + [
                    'product_id' => $to->id,
                    'application_no' => $source->source === ZijiaSkuApplication::SOURCE_VMS4
                        ? self::mirrorNo((string) ($source->sys_sku_id ?: $source->product_code), $to) : $this->newApplicationNo($to),
                    'status' => ZijiaSkuApplication::STATUS_APPROVED,
                    'source' => $source->source,
                ]
        );
        $this->event($copy, 'approval.copied', $user, ['from' => 'replicated from '.$from->code, 'application_no' => $source->application_no]);

        return $copy;
    }

    /** A library mirror's number: one per product, as a replicated product shares its code with the original. */
    public static function mirrorNo(string $sysSkuId, Product $product): string
    {
        $no = 'vms4-'.$sysSkuId;

        return ZijiaSkuApplication::query()->where('application_no', $no)->where('product_id', '!=', $product->id)->exists()
            ? mb_substr($no.'-'.$product->id, 0, 40) : $no;
    }

    /** @param  ?ZijiaSkuApplication  $current  the application current() would show */
    private function assertWritable(?ZijiaSkuApplication $current): void
    {
        $this->assertNotPending($current);
        if ($current?->status === ZijiaSkuApplication::STATUS_SUBMITTED) {
            throw ValidationException::withMessages(['application' => __('This product is waiting for the service provider\'s review; it cannot be changed until they answer.')]);
        }
    }

    /**
     * Squares every photo on a draft that this service did not square itself — the product
     * thumbnail a draft starts from, photos copied from an earlier or vms4 application — and swaps
     * the link in place. A photo that cannot be read keeps its link and is listed by
     * `missing()`. The work runs outside any transaction; the swap re-reads the row under lock.
     */
    private function squareCarriedOver(ZijiaSkuApplication $app, ?User $user): void
    {
        if (! $app->isEditable()) {
            return;
        }
        $pending = array_values(array_unique(array_filter(
            $this->photoUrls($app),
            fn (string $url) => ! $this->photos->isSquare($url),
        )));
        if ($pending === []) {
            return;
        }

        $squared = [];
        $failed = [];
        foreach ($pending as $url) {
            ($done = $this->photos->squareUrl($url, $app->product_id)) ? $squared[$url] = $done : $failed[] = $url;
        }

        if ($squared !== []) {
            DB::transaction(function () use ($app, $squared) {
                $row = ZijiaSkuApplication::query()->lockForUpdate()->find($app->id);
                if ($row === null || ! $row->isEditable()) {
                    return;
                }
                $swap = fn (?string $url) => $url !== null && isset($squared[$url]) ? $squared[$url]['url'] : $url;
                $pics = array_merge(['high' => [], 'horizontal' => [], 'low' => []], (array) $row->model_pics);
                foreach (self::ANGLES as $angle) {
                    $pics[$angle] = array_values(array_unique(array_map($swap, $pics[$angle])));
                }
                $row->update(['package_image_url' => $swap($row->package_image_url), 'model_pics' => $pics]);
            });
        }

        $this->event($app, 'photos.squared', $user, array_filter([
            'squared' => array_values(array_map(fn ($from, $done) => ['from_url' => $from, 'url' => $done['url'], 'from' => $done['from'], 'to' => $done['to']], array_keys($squared), $squared)) ?: null,
            'failed' => $failed ?: null,
        ]), $failed === [] ? 'info' : 'warning');
    }

    /** The package photo Zijia is sent: the first top-view photo, never the product thumbnail (Brian, 2026-12-08). */
    public static function packageImageFrom(mixed $pics): ?string
    {
        $first = ((array) ((array) $pics)['high'] ?? [])[0] ?? null;

        return is_string($first) && $first !== '' ? $first : null;
    }

    /** A draft's package photo follows its first top-view photo (a draft saved before 2026-12-08 may hold the thumbnail). */
    private function applyPackageImage(ZijiaSkuApplication $app): void
    {
        if ($app->isEditable()) {
            $app->package_image_url = self::packageImageFrom($app->model_pics);
            if ($app->isDirty()) {
                $app->save();
            }
        }
    }

    /** @return list<string> the package photo and every model photo on the application, each once */
    private function photoUrls(ZijiaSkuApplication $app): array
    {
        $pics = array_merge(['high' => [], 'horizontal' => [], 'low' => []], (array) $app->model_pics);

        // A draft sends its first top photo as the package photo, whatever an older save stored.
        $package = $app->isEditable() ? self::packageImageFrom($pics) : $app->package_image_url;

        return array_values(array_unique(array_filter(
            array_merge([(string) $package], ...array_map(fn ($angle) => array_values((array) $pics[$angle]), self::ANGLES)),
            fn ($url) => is_string($url) && $url !== '',
        )));
    }

    /**
     * What Zijia is likely to refuse this application for, as messages for the person. The fields their
     * document requires stop a submit (assertSendable); the square rule is advice, Zijia judges the photos.
     *
     * @return array<string, string> field => message
     */
    public function missing(ZijiaSkuApplication $app): array
    {
        $pics = (array) $app->model_pics;
        $missing = [];
        if (blank($app->sku_name)) {
            $missing['sku_name'] = __('Product name for the AI is required.');
        }
        if (count($pics['high'] ?? []) < 1) {
            $missing['model_pics.high'] = __('At least one top-view model photo is required (the service provider suggests 5–10).');
        }
        $notSquare = count(array_filter($this->photoUrls($app), fn (string $url) => ! $this->photos->isSquare($url)));
        if ($notSquare > 0) {
            $missing['photos.square'] = __(':count photo(s) could not be made square (1:1), which the service provider requires — remove them and upload again.', ['count' => $notSquare]);
        }

        return $missing;
    }

    /**
     * What "Submit" does (Brian, 2026-12-03): checks, marks the application as being sent and hands the send to the
     * queue, because Zijia can take minutes. The page shows "Sending" and follows it.
     */
    public function queueSubmit(ZijiaSkuApplication $app, ?User $user): ZijiaSkuApplication
    {
        $this->assertSendable($app);
        $resend = $app->isUnanswered();
        // Conditional on what was read: of two presses, one marks it and the other finds it being sent.
        $marked = ZijiaSkuApplication::query()->whereKey($app->id)->where('status', ZijiaSkuApplication::STATUS_DRAFT)
            ->where('submitted_at', $app->submitted_at)->where('last_error', $app->last_error)
            ->update(['submitted_at' => now(), 'submitted_by' => $user?->id, 'last_error' => ZijiaSkuApplication::SENDING, 'updated_at' => now()]);
        if ($marked !== 1) {
            throw ValidationException::withMessages(['application' => __('This application is being sent right now. Wait for the answer.')]);
        }
        $this->event($app, 'submit.queued', $user);
        try {
            SubmitZijiaSkuApplication::dispatch($app->id, $user?->id, $resend, (string) Str::uuid());
        } catch (Throwable $e) {
            // Not queued (or, on the sync queue, not sendable): as it was, so a person can press again.
            ZijiaSkuApplication::query()->whereKey($app->id)->where('status', ZijiaSkuApplication::STATUS_DRAFT)
                ->where('last_error', ZijiaSkuApplication::SENDING)
                ->update(['submitted_at' => $app->submitted_at, 'last_error' => $app->last_error]);
            throw $e;
        }

        return $app->fresh(['events', 'submitter:id,name']);
    }

    /** Sends the draft to Zijia (§5), from the queue. Every outcome is an event; the exact envelope is kept. */
    public function submit(ZijiaSkuApplication $app, ?User $user, bool $resend = false): ZijiaSkuApplication
    {
        // One send at a time: a second one while Zijia is slow would make a second application there.
        $lock = Cache::lock('zijia-sku-submit:'.$app->id, 600);
        if (! $lock->get()) {
            return $app; // the send that holds it reports
        }
        try {
            $app->refresh();
            // Sent before without an answer: they may hold it already, so look before sending it again.
            if (($resend || $app->isUnanswered()) && $this->receive($app)) {
                return $app->fresh(['events', 'submitter:id,name']);
            }

            return $this->send($app, $user);
        } catch (Throwable $e) {
            // Stopped before anything was sent: said on the page instead of "Sending" until it expires.
            $said = $e instanceof ValidationException ? collect($e->errors())->flatten()->implode(' ') : $e->getMessage();
            $app->refresh();
            if ($app->isEditable()) {
                $app->update(['last_error' => mb_substr($said, 0, 1000)]);
                $this->event($app, 'submit.not_sent', null, ['msg' => $said], 'error');
            }
            throw $e;
        } finally {
            $lock->release();
        }
    }

    private function assertNotPending(?ZijiaSkuApplication $app): void
    {
        if ($app?->isSending()) {
            throw ValidationException::withMessages(['application' => __('This application is being sent right now. Wait for the answer.')]);
        }
        if ($app?->isProcessing()) {
            throw ValidationException::withMessages(['application' => __('The service provider is still processing this application. Their library is checked 10 minutes after the send; check back then.')]);
        }
    }

    /**
     * One application per SKU until Zijia decide (Brian, 2026-12-03: TEST-001 sits in their library twice). The same SKU
     * = this product, or the product it was replicated from (its code in review is our planned code).
     */
    private function assertNoneUndecided(ZijiaSkuApplication $app): void
    {
        $planned = trim((string) $app->product?->zijia_planned_barcode);
        $other = ZijiaSkuApplication::query()->where('source', ZijiaSkuApplication::SOURCE_MARK1)->whereKeyNot($app->id)
            ->where(fn ($q) => $q->where('product_id', $app->product_id)->when($planned !== '', fn ($q) => $q->orWhere('product_code', $planned)))
            ->whereIn('status', [ZijiaSkuApplication::STATUS_DRAFT, ZijiaSkuApplication::STATUS_SUBMITTED])->get()
            ->first(fn (ZijiaSkuApplication $a) => $a->status === ZijiaSkuApplication::STATUS_SUBMITTED || $a->isPending());
        if ($other !== null) {
            throw ValidationException::withMessages(['application' => __('This SKU is already with the service provider (application :no). Wait for their decision before submitting it again.', ['no' => $other->application_no])]);
        }
    }

    /** The spec as printed on a pack ("350克" → "350g"); '' for none or the 1 g sent for an unknown spec. */
    public static function printedSpec(?string $spec): string
    {
        $spec = preg_replace('/\s+/u', '', (string) $spec) ?? '';
        if ($spec === '' || in_array(mb_strtolower($spec), ['1克', '1g'], true)) {
            return '';
        }

        return strtr($spec, ['千克' => 'kg', '毫升' => 'ml', '克' => 'g', '升' => 'L', '个' => 'pcs']);
    }

    /**
     * Whether the name already says its spec, however it is written ("77 G", "77g", "77克"), and not as part of a
     * longer number ("5g" is not in "15g").
     */
    public static function nameHasSpec(string $name, ?string $spec): bool
    {
        $printed = self::printedSpec($spec);
        if ($printed === '') {
            return false;
        }
        $squash = fn (string $text) => mb_strtolower(preg_replace('/\s+/u', '', $text) ?? $text);
        foreach (array_unique([$squash($printed), $squash((string) $spec)]) as $needle) {
            if (preg_match('/(?<![0-9.])'.preg_quote($needle, '/').'/u', $squash($name))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The name the service provider receives: Brand + Name + Spec (their rule, 2026-12-09). Staff type the plain
     * name; the brand (the product's operator code, Brian 2026-12-09: "HIPL", "KEA") goes in front unless the name
     * already starts with it, and the spec at the end unless the name already says it. An unknown spec (1 g) is never
     * added.
     */
    public static function nameToSend(?string $name, ?string $spec, ?string $brand = null): string
    {
        $name = trim((string) $name);
        if ($name === '') {
            return '';
        }
        $brand = trim((string) $brand);
        if ($brand !== '' && ! preg_match('/^'.preg_quote($brand, '/').'(?![\p{L}\p{N}])/iu', $name)) {
            $name = $brand.' '.$name;
        }
        $printed = self::printedSpec($spec);

        return $printed === '' || self::nameHasSpec($name, $spec) ? $name : $name.' '.$printed;
    }

    /** The brand in the name: the code of the operator that owns the product ("HIPL"); '' when it has none. */
    public static function brandFor(?Product $product): string
    {
        if ($product === null || ! $product->operator_id) {
            return '';
        }

        return trim((string) Operator::query()->withoutGlobalScopes()->whereKey($product->operator_id)->value('code'));
    }

    /**
     * A draft saved before 2026-12-07 may hold another brand, category or package type: it is sent as Other.
     * The service provider's rule of 2026-12-09: a blank spec is sent as 1 g, and the name carries the spec.
     */
    private function applyFixedFields(ZijiaSkuApplication $app): void
    {
        if ($app->isEditable()) {
            $app->fill(self::FIXED_FIELDS);
            if (blank($app->spec)) {
                $app->spec = self::SPEC_UNKNOWN;
            }
            // Kept as sent: their library lists this name, and the receipt check compares it.
            $app->sku_name = self::nameToSend($app->sku_name, $app->spec, self::brandFor($app->product));
            if ($app->isDirty()) {
                $app->save();
            }
        }
    }

    private function assertSendable(ZijiaSkuApplication $app): void
    {
        $this->assertNotPending($app);
        $this->assertNoneUndecided($app);
        if (! $app->isEditable()) {
            throw ValidationException::withMessages(['application' => __('Only a draft can be submitted (this one is :status).', ['status' => $app->status])]);
        }
        if (! $this->client->isConfigured()) {
            throw ValidationException::withMessages(['application' => __('The service provider\'s algorithm service is not configured on this server.')]);
        }
        $this->applyFixedFields($app);
        $this->applyPackageImage($app);
        // What their document (§5.2) marks required (Brian, 2026-12-03): a package photo left out came back as "Image URL
        // cannot be null or empty". The content itself stays theirs to judge, so nothing else stops a submit.
        $required = array_diff_key($this->missing($app), ['photos.square' => true]);
        if ($required !== []) {
            throw ValidationException::withMessages(['application' => implode(' ', $required)]);
        }
        // Their answer (§7) is refused without our token (audit SF-02), so an application sent
        // without one could never be decided here.
        if ((string) config('smart_freezer.zijia.sku_callback_token') === '') {
            throw ValidationException::withMessages(['application' => __('The product-approval callback token is not set on this server, so the service provider\'s answer would be refused. Ask an admin to set it, then submit.')]);
        }
    }

    private function send(ZijiaSkuApplication $app, ?User $user): ZijiaSkuApplication
    {
        // A draft saved before photos were squared, or one whose carried-over photo could not be
        // read last time: square it now. The content itself is Zijia's to judge (Brian, 2026-12-02)
        // and their refusal is shown as they worded it.
        $this->squareCarriedOver($app, $user);
        $app->refresh();
        $this->applyFixedFields($app);
        $this->applyPackageImage($app);

        // The product code is the one reference both systems share (sync, AI request, AI answer), so none is ever
        // sent without one. Kept on the draft: a resend after no answer carries the same code.
        if (blank($app->product_code)) {
            try {
                $this->codes->assignTo($app);
            } catch (DomainException $e) {
                throw ValidationException::withMessages(['application' => $e->getMessage()]);
            }
            $this->event($app, 'code.generated', $user, ['product_code' => $app->product_code]);
        }

        $pics = array_merge(['high' => [], 'horizontal' => [], 'low' => []], (array) $app->model_pics);
        $sku = array_filter([
            'applicationNo' => $app->application_no,
            'skuName' => $app->sku_name,
            'brandName' => $app->brand_name,
            'spec' => $app->spec,
            'category' => $app->category,
            'packageType' => $app->package_type,
            'packageImageUrl' => $app->package_image_url,
            'callbackUrl' => $this->callbackUrl(),
            'productCode' => $app->product_code,
            'skuModelPic' => ['horizontal' => array_values($pics['horizontal']), 'low' => array_values($pics['low']), 'high' => array_values($pics['high'])],
            'attach' => mb_substr((string) $app->product?->code, 0, 50),
        ], fn ($v) => $v !== null && $v !== '');

        $app->update(['attach' => $sku['attach'] ?? null, 'callback_url' => $sku['callbackUrl'], 'submitted_by' => $user?->id, 'submitted_at' => now(),
            'last_error' => ZijiaSkuApplication::SENDING]);
        // Logged before the call: a send cut off half-way (a deploy, a killed worker) still shows, and is a "no answer".
        $this->event($app, 'submit.sending', $user, ['product_code' => $app->product_code, 'photos' => count($this->photoUrls($app))]);
        $started = microtime(true);
        try {
            [$envelope, $answer] = $this->client->applySku($sku);
        } catch (Throwable $e) {
            report($e);
            [$envelope, $answer] = [null, AlgorithmResponse::transportFailure($e->getMessage())];
        }
        $seconds = round(microtime(true) - $started, 1);
        $this->event($app, 'submit.sent', $user, ['method' => ZijiaAlgorithmClient::METHOD_SKU_APPLY, 'seconds' => $seconds, 'envelope' => $envelope, 'sku' => $sku]);
        Log::info('zijia sku submit', ['application_no' => $app->application_no, 'product' => $sku['attach'] ?? null, 'product_code' => $app->product_code,
            'seconds' => $seconds, 'code' => $answer->code, 'msg' => $answer->message]);
        // Their callback may have decided it while we were still waiting for the answer: the callback is final.
        $app->refresh();
        if (! $app->isEditable()) {
            return $app->fresh(['events', 'submitter:id,name']);
        }

        if ($answer->ok()) {
            $app->update([
                'status' => ZijiaSkuApplication::STATUS_SUBMITTED,
                'zijia_sku_id' => isset($answer->raw['data']['skuId']) ? (string) $answer->raw['data']['skuId'] : null,
                'last_error' => null,
            ]);
            $this->event($app, 'submit.accepted', null, ['code' => $answer->code, 'msg' => $answer->message, 'answer' => $answer->raw]);
        } elseif ($answer->code === AlgorithmResponse::TRANSPORT_FAILURE || self::reasonOf($answer) === null) {
            // No answer is not a refusal: they may hold it. It stays this draft, so sending it again keeps its
            // application number (never a second application) and their callback still finds it.
            $said = filled($answer->message) ? (string) $answer->message : "{$answer->code}: ".json_encode($answer->raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $silent = $answer->code === AlgorithmResponse::TRANSPORT_FAILURE;
            $app->update(['last_error' => $silent ? ZijiaSkuApplication::PROCESSING : mb_substr($said, 0, 1000)]);
            $this->event($app, 'submit.no_answer', null, ['msg' => $said], 'warning');
            if ($silent) {
                CheckZijiaSkuReceipt::dispatch($app->id, $app->submitted_at)->delay(now()->addMinutes(ZijiaSkuApplication::RECEIPT_CHECK_MINUTES));
            }
        } else {
            $reason = filled($answer->message) ? $answer->message : json_encode($answer->raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $app->update(['status' => ZijiaSkuApplication::STATUS_FAILED, 'last_error' => mb_substr("{$answer->code}: {$reason}", 0, 1000)]);
            $this->event($app, 'submit.refused', null, ['code' => $answer->code, 'msg' => $answer->message, 'answer' => $answer->raw], 'error');
        }

        return $app->fresh(['events', 'submitter:id,name']);
    }

    /** What they said is wrong, in any field they use for it; null = nothing to act on, so it may simply be sent again. */
    private static function reasonOf(AlgorithmResponse $answer): ?string
    {
        foreach ([$answer->message, $answer->raw['error'] ?? null, $answer->raw['message'] ?? null] as $said) {
            if (is_scalar($said) && filled((string) $said)) {
                return (string) $said;
            }
        }

        return null;
    }

    /**
     * Their approval callback for one of our applications (called from ZijiaSkuApprovalService
     * with what it did to the product's barcode).
     *
     * @param  array<string, mixed>  $payload  the callback as received
     */
    public function recordDecision(ZijiaSkuApplication $app, array $payload, bool $approved, string $outcome): void
    {
        $sku = (array) ($payload['sku'] ?? []);
        $app->update([
            'status' => $approved ? ZijiaSkuApplication::STATUS_APPROVED : ZijiaSkuApplication::STATUS_REJECTED,
            'decision_msg' => isset($payload['msg']) && is_scalar($payload['msg']) ? mb_substr((string) $payload['msg'], 0, 2000) : null,
            'sys_sku_id' => isset($sku['sysSkuId']) ? (string) $sku['sysSkuId'] : $app->sys_sku_id,
            'decided_at' => now(),
        ] + ($approved && filled($sku['productCode'] ?? null) && in_array($outcome, ['set', 'already_set'], true)
            // Their reviewer may correct the code while approving: the approval is of the code the product now carries.
            ? ['product_code' => (string) $sku['productCode']] : []));
        $this->event($app, $approved ? 'callback.approved' : 'callback.rejected', null, ['payload' => $payload], $approved ? 'info' : 'warning');
        if (! $approved) {
            $this->withdrawMirrorsOf($app);
        }
        $this->event($app, 'barcode.'.$outcome, null, ['product_code' => $sku['productCode'] ?? null], in_array($outcome, ['set', 'already_set', 'cleared', 'not_ours'], true) ? 'info' : 'warning');
    }

    /**
     * The library mirrors that called a since rejected application approved: they were made while it was
     * only listed (prod, 2026-12-02: EZ-001 / EZ-002). Run by each sync too, so old ones are put right.
     */
    public function withdrawRejectedMirrors(): void
    {
        $rejected = ZijiaSkuApplication::query()->where('source', ZijiaSkuApplication::SOURCE_MARK1)
            ->where('status', ZijiaSkuApplication::STATUS_REJECTED)
            ->whereIn('product_code', ZijiaSkuApplication::unapprovedCodes())->orderBy('id')->get();
        foreach ($rejected as $app) {
            $this->withdrawMirrorsOf($app);
        }
    }

    private function withdrawMirrorsOf(ZijiaSkuApplication $app): void
    {
        if (blank($app->product_code) || trim((string) $app->product()->value('barcode')) === $app->product_code) {
            return; // a person, or a later approval, put the code on the product
        }
        // Every product's: a replicated one shares the code and its approval.
        $mirrors = ZijiaSkuApplication::query()
            ->whereDoesntHave('product', fn ($q) => $q->where('barcode', $app->product_code))
            ->where('source', ZijiaSkuApplication::SOURCE_VMS4)->where('status', ZijiaSkuApplication::STATUS_APPROVED)
            ->where('product_code', $app->product_code)->get();
        foreach ($mirrors as $mirror) {
            $mirror->update(['status' => ZijiaSkuApplication::STATUS_REJECTED, 'decision_msg' => $app->decision_msg, 'decided_at' => $app->decided_at]);
            $this->event($mirror, 'vms4.rejected', null, ['application_no' => $app->application_no], 'warning');
        }
    }

    /**
     * Sent without an answer: their library shows whether they received it (exact barcode AND name — the
     * library is shared and short codes are taken). Received = waiting for their review, not approved.
     *
     * @return int how many were found
     */
    public function checkReceipts(): int
    {
        $found = 0;
        $apps = ZijiaSkuApplication::query()->where('source', ZijiaSkuApplication::SOURCE_MARK1)
            ->where('status', ZijiaSkuApplication::STATUS_DRAFT)->whereNotNull('last_error')
            ->whereBetween('submitted_at', [now()->subDays(7), now()->subMinutes(2)]) // not one still being sent
            ->whereNotNull('product_code')->where('product_code', '!=', '')->orderBy('id')->get();
        foreach ($apps as $app) {
            $found += $this->receive($app) ? 1 : 0;
        }

        return $found;
    }

    /** Ten minutes after a send they did not answer: in their library, or free to be sent again. */
    public function checkReceipt(ZijiaSkuApplication $app): void
    {
        if ($this->receive($app) !== false) {
            return; // received, or their library did not answer: the 5-minute check goes on
        }
        $said = data_get($app->events()->where('event', 'submit.no_answer')->first()?->detail, 'msg') ?: ZijiaSkuApplication::PROCESSING;
        $updated = ZijiaSkuApplication::query()->whereKey($app->id)->where('status', ZijiaSkuApplication::STATUS_DRAFT)
            ->where('submitted_at', $app->submitted_at)->where('last_error', ZijiaSkuApplication::PROCESSING)
            ->update(['last_error' => mb_substr((string) $said, 0, 1000), 'updated_at' => now()]);
        if ($updated === 1) {
            $this->event($app, 'library.not_found', null, [], 'warning');
        }
    }

    /** Whether their library holds this unanswered send (then it is waiting for their review); null = it did not say. */
    private function receive(ZijiaSkuApplication $app): ?bool
    {
        $code = trim((string) $app->product_code);
        if ($code === '') {
            return false;
        }
        $entries = $this->client->entriesByCode($code);
        if ($entries === null) {
            return null;
        }
        $entry = collect($entries)->first(fn ($s) => ZijiaBarcodeSync::normalise((string) ($s['skuName'] ?? '')) === ZijiaBarcodeSync::normalise((string) $app->sku_name));
        if ($entry === null) {
            return false;
        }
        // Conditional: a person may be sending it again, or their callback may have just decided it.
        $updated = ZijiaSkuApplication::query()->whereKey($app->id)->where('status', ZijiaSkuApplication::STATUS_DRAFT)
            ->where('submitted_at', $app->submitted_at)->where('product_code', $app->product_code)
            ->update(['status' => ZijiaSkuApplication::STATUS_SUBMITTED, 'last_error' => null,
                'sys_sku_id' => isset($entry['sysSkuId']) ? (string) $entry['sysSkuId'] : null, 'updated_at' => now()]);
        if ($updated === 1) {
            $this->event($app, 'library.received', null, ['library_entry' => $entry]);
        }

        return $updated === 1;
    }

    public function event(ZijiaSkuApplication $app, string $event, ?User $user, array $detail = [], string $level = 'info'): void
    {
        ZijiaSkuApplicationEvent::query()->create([
            'zijia_sku_application_id' => $app->id,
            'event' => $event,
            'level' => $level,
            'detail' => $detail ?: null,
            'user_name' => $user?->name ?? ($event === 'submit.sent' ? null : 'Service provider'),
            'created_at' => now(),
        ]);
    }

    public function callbackUrl(): string
    {
        $token = (string) config('smart_freezer.zijia.sku_callback_token');

        return url('/api/smart-freezer/zijia/sku/notify').($token !== '' ? '?token='.urlencode($token) : '');
    }

    /** Digits only, like their example; unique per application (a resubmission is a new number). */
    private function newApplicationNo(Product $product): string
    {
        $suffix = str_pad((string) ($product->id % 1000), 3, '0', STR_PAD_LEFT);
        $ms = now()->getTimestampMs();
        while (ZijiaSkuApplication::query()->where('application_no', $ms.$suffix)->exists()) {
            $ms++;
        }

        return $ms.$suffix;
    }

    private function present(ZijiaSkuApplication $app): array
    {
        return [
            'id' => $app->id,
            'application_no' => $app->application_no,
            'status' => $app->state(),
            'source' => $app->source,
            'library_updated_at' => $app->library_updated_at?->format('ymd h:i a'),
            'editable' => $app->isEditable() && ! $app->isPending(),
            'sku_name' => $app->sku_name,
            'brand_name' => $app->brand_name,
            'spec' => $app->spec,
            'category' => $app->category,
            'package_type' => $app->package_type,
            'product_code' => $app->product_code,
            'package_image_url' => $app->package_image_url,
            'model_pics' => array_merge(['high' => [], 'horizontal' => [], 'low' => []], (array) $app->model_pics),
            'attach' => $app->attach,
            'sys_sku_id' => $app->sys_sku_id,
            'decision_msg' => SupplierName::hide($app->decision_msg),
            'last_error' => SupplierName::hide($app->last_error),
            'submitted_by' => $app->submitter?->name,
            'submitted_at' => $app->submitted_at?->format('ymd h:i a'),
            'decided_at' => $app->decided_at?->format('ymd h:i a'),
            'missing' => $app->isEditable() ? $this->missing($app) : [],
            'events' => $app->events->map(fn (ZijiaSkuApplicationEvent $e) => [
                'id' => $e->id, 'event' => $e->event, 'level' => $e->level, 'user_name' => SupplierName::hide($e->user_name),
                'at' => $e->created_at?->format('ymd h:i a'), 'detail' => SupplierName::hideDetail($e->detail),
            ])->all(),
        ];
    }

    /** @return list<array{id: int, name: string}> */
    private static function options(array $map): array
    {
        return array_map(fn ($id, $name) => ['id' => $id, 'name' => $name], array_keys($map), $map);
    }
}
