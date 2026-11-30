<?php

namespace App\Http\Controllers\SmartFreezer;

use App\Http\Controllers\Controller;
use App\Jobs\SuggestLookalikeGroups;
use App\Models\Product;
use App\Models\ProductLookalikeGroup;
use App\Services\SmartFreezer\LookalikeGroupOverview;
use App\Services\SmartFreezer\LookalikeGroups;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Products → Look-alike Groups tab (Brian, 2026-11-29; its own tab since 2026-11-30, because the group is what staff
 * manage). Writes are JSON and answer the fresh group list. View: `read products`; change: `update products`;
 * "Suggest with Claude" also needs `admin-access products`, because its run reads every operator's products (no
 * viewer in a queued job).
 */
class LookalikeGroupController extends Controller
{
    public function __construct(
        private readonly LookalikeGroups $groups,
        private readonly LookalikeGroupOverview $overview,
    ) {}

    /** Products → Look-alike Groups tab. */
    public function index(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('Product/LookalikeGroups', [
            'groups' => fn () => $this->overview->groups(),
            'canEdit' => $user->can('update products'),
            'canSuggest' => $user->can('update products') && $user->can('admin-access products'),
        ]);
    }

    /** Products to add, by code or name (the tab's search box). */
    public function search(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:100']]);

        return response()->json(['products' => $this->overview->search((string) ($data['q'] ?? ''))]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'product_ids' => ['required', 'array', 'min:2'],
            'product_ids.*' => ['integer'],
        ]);

        return $this->answer(fn () => $this->groups->create($data['name'], $data['product_ids'], auth()->id()));
    }

    public function addMembers(Request $request, int $groupId): JsonResponse
    {
        $group = ProductLookalikeGroup::findOrFail($groupId);
        $data = $request->validate(['product_ids' => ['required', 'array', 'min:1'], 'product_ids.*' => ['integer']]);

        return $this->answer(fn () => $this->groups->addMembers($group, $data['product_ids']));
    }

    public function removeMember(int $groupId, int $productId): JsonResponse
    {
        $group = ProductLookalikeGroup::findOrFail($groupId);
        // Through the product scopes: a viewer can only take out a product they can see.
        $product = Product::findOrFail($productId);

        return $this->answer(fn () => $this->groups->removeMember($group, $product));
    }

    public function destroy(int $groupId): JsonResponse
    {
        $group = ProductLookalikeGroup::findOrFail($groupId);

        return $this->answer(fn () => $this->groups->delete($group));
    }

    /** Run a write, then answer the tab's fresh group list (or the refusal). */
    private function answer(callable $write): JsonResponse
    {
        try {
            $write();
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['groups' => $this->overview->groups()]);
    }

    public function rename(Request $request, int $groupId): JsonResponse
    {
        $group = ProductLookalikeGroup::findOrFail($groupId);
        $data = $request->validate(['name' => ['required', 'string', 'max:100']]);

        return $this->answer(fn () => $this->groups->rename($group, $data['name']));
    }

    /** Start a Suggest with Claude run (one at a time, server-wide). */
    public function suggest(): JsonResponse
    {
        if (! app(\App\Services\SmartFreezer\LookalikeSuggester::class)->isConfigured()) {
            return response()->json(['message' => __('Claude is not set up on this server (no ANTHROPIC_API_KEY).')], 422);
        }
        $current = Cache::get(SuggestLookalikeGroups::CACHE_KEY);
        if (is_array($current) && ($current['status'] ?? null) === 'running'
            && now()->diffInSeconds($current['started_at'] ?? now(), true) < 360) {
            return response()->json($current);
        }

        $state = [
            'run_id' => (string) Str::uuid(),
            'status' => 'running',
            'started_at' => now()->toIso8601String(),
            'started_by' => auth()->user()?->name,
        ];
        Cache::put(SuggestLookalikeGroups::CACHE_KEY, $state, SuggestLookalikeGroups::KEEP_SECONDS);
        SuggestLookalikeGroups::dispatch(auth()->id(), $state['run_id']);

        return response()->json(Cache::get(SuggestLookalikeGroups::CACHE_KEY, $state));
    }

    /** The latest run's state: running / done (groups) / failed (error), or {status: none}. */
    public function suggestion(): JsonResponse
    {
        return response()->json(Cache::get(SuggestLookalikeGroups::CACHE_KEY) ?: ['status' => 'none']);
    }

    /** Apply one suggested group as the person saw it. */
    public function apply(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'product_ids' => ['required', 'array', 'min:2'],
            'product_ids.*' => ['integer'],
            'existing_group_id' => ['nullable', 'integer'],
        ]);

        return $this->answer(fn () => $this->groups->applySuggestion($data['name'], $data['product_ids'], $data['existing_group_id'] ?? null, auth()->id()));
    }
}
