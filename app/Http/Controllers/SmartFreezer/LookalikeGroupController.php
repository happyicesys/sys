<?php

namespace App\Http\Controllers\SmartFreezer;

use App\Http\Controllers\Controller;
use App\Jobs\SuggestLookalikeGroups;
use App\Models\Product;
use App\Models\ProductLookalikeGroup;
use App\Services\SmartFreezer\LookalikeGroups;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Products → Look-alike Group column (Brian, 2026-11-29). JSON, saved at once, so the Products list is never
 * reloaded under a person's filters. Permission: `update products`; "Suggest with Claude" also needs
 * `admin-access products`, because its run reads every operator's products (no viewer in a queued job).
 */
class LookalikeGroupController extends Controller
{
    public function __construct(private readonly LookalikeGroups $groups) {}

    public function assign(Request $request, int $productId): JsonResponse
    {
        // Through the product scopes: a viewer can only group a product they can see.
        $product = Product::findOrFail($productId);
        $data = $request->validate([
            'group_id' => ['nullable', 'integer'],
            'new_name' => ['nullable', 'string', 'max:100'],
        ]);

        try {
            $group = $this->groups->assign($product, $data['group_id'] ?? null, $data['new_name'] ?? null, auth()->id());
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['group_id' => $group?->id, 'groups' => $this->groups->options()]);
    }

    public function rename(Request $request, int $groupId): JsonResponse
    {
        $group = ProductLookalikeGroup::findOrFail($groupId);
        $data = $request->validate(['name' => ['required', 'string', 'max:100']]);

        try {
            $this->groups->rename($group, $data['name']);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['groups' => $this->groups->options()]);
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

        try {
            $group = $this->groups->applySuggestion($data['name'], $data['product_ids'], $data['existing_group_id'] ?? null, auth()->id());
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['group_id' => $group->id, 'groups' => $this->groups->options()]);
    }
}
