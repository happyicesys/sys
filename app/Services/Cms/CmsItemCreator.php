<?php

namespace App\Services\Cms;

use App\Enums\WarehouseQtySource;
use App\Models\Operator;
use App\Models\Product;
use App\Models\User;
use App\Services\UserLogger;
use App\Support\OperatorScope;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Product → Edit "Create in CMS" (Daniel / Brian, 2026-12-18): a product whose "Qty in Warehouse from" is
 * CMS API needs an inventory item of the same code in the legacy CMS, or its warehouse qty reads nothing.
 * One button creates it there with Inventory Count ticked, instead of keying the SKU twice.
 *
 * The CMS routes (cms SysItemController) need the shared key and never change an existing item: a code
 * already in CMS is answered as it is. Only HappyIce staff may press it: CMS is HappyIce's own warehouse,
 * while operator users also hold `update products`.
 */
class CmsItemCreator
{
    public const OPTIONS_ENDPOINT = '/api/sys/items/options';

    public const CREATE_ENDPOINT = '/api/sys/items/create';

    public function enabled(): bool
    {
        return (string) config('app.cms_url') !== '' && (string) config('app.cms_item_create_key') !== '';
    }

    public function allowedFor(?User $user): bool
    {
        if (! $user || ! $this->enabled() || ! $user->can('update products')) {
            return false;
        }

        return Operator::withoutGlobalScopes()->whereKey((int) $user->operator_id)->value('code') === OperatorScope::PARENT_CODE;
    }

    public function canCreateFor(Product $product): bool
    {
        return ($product->warehouse_qty_source ?: WarehouseQtySource::Cms->value) === WarehouseQtySource::Cms->value;
    }

    /**
     * CMS's item categories and units, and the item already holding this product's code (or null).
     *
     * @return array{ok: bool, message?: string, categories?: array, units?: array, item?: array|null}
     */
    public function options(Product $product): array
    {
        try {
            $response = $this->client()->get($this->url(self::OPTIONS_ENDPOINT), ['code' => $product->code]);
        } catch (\Throwable $e) {
            Log::warning('cms item options unreachable', ['product_id' => $product->id, 'error' => $e->getMessage()]);

            return ['ok' => false, 'message' => __('CMS could not be reached. Try again in a minute.')];
        }

        if (! $response->successful() || ! is_array($response->json('categories'))) {
            Log::warning('cms item options refused', ['product_id' => $product->id, 'status' => $response->status()]);

            return ['ok' => false, 'message' => $this->refusal($response->status())];
        }

        return [
            'ok' => true,
            'categories' => array_values(array_map(fn ($c) => ['id' => (int) $c['id'], 'name' => (string) $c['name']], $response->json('categories'))),
            'units' => array_values(array_map('strval', (array) $response->json('units'))),
            'item' => $response->json('item'),
        ];
    }

    /**
     * Create the CMS item. Records the CMS item id on the product (cms_refer_id) when CMS answers with it,
     * created now or already there.
     *
     * @param  array{name: string, unit: string, base_unit: int, itemcategory_id: int}  $input
     * @return array{ok: bool, status?: string, item?: array, message?: string, errors?: array}
     */
    public function create(Product $product, array $input, User $by): array
    {
        $payload = [
            'product_id' => $product->code,
            'name' => $input['name'],
            'remark' => (string) ($product->desc ?? ''),
            'unit' => $input['unit'],
            'base_unit' => (int) $input['base_unit'],
            'itemcategory_id' => (int) $input['itemcategory_id'],
            'is_halal' => $product->is_halal ? 1 : 0,
            'is_healthier' => $product->is_healthier_choice ? 1 : 0,
            'created_by' => 'ConnectVend: '.$by->name,
        ];

        try {
            $response = $this->client()->asForm()->post($this->url(self::CREATE_ENDPOINT), $payload);
        } catch (\Throwable $e) {
            // A timeout may still have created it: the next press answers "already in CMS", never a second item.
            Log::warning('cms item create unreachable', ['product_id' => $product->id, 'error' => $e->getMessage()]);

            return ['ok' => false, 'message' => __('CMS did not answer. Close this and open it again to see whether the item was made.')];
        }

        if ($response->status() === 422) {
            return ['ok' => false, 'message' => __('CMS refused the item. Check the fields.'), 'errors' => $this->fieldErrors((array) $response->json('errors'))];
        }

        $item = $response->json('item');
        if (! $response->successful() || ! is_array($item) || empty($item['id'])) {
            Log::warning('cms item create refused', ['product_id' => $product->id, 'status' => $response->status()]);

            return ['ok' => false, 'message' => $this->refusal($response->status())];
        }

        $this->rememberItemId($product, (int) $item['id']);

        Log::info('cms item '.$response->json('status'), ['product_id' => $product->id, 'code' => $product->code, 'cms_item_id' => $item['id'], 'by' => $by->id]);

        return ['ok' => true, 'status' => (string) $response->json('status'), 'item' => $item];
    }

    /**
     * Link the product to the CMS item that already holds its code (Brian, 2026-12-19: MC-02 was in CMS long
     * before this button, with no cms_refer_id, so the page offered "Create in CMS" again). Warehouse qty is
     * pulled by code, so an item of the same code IS this product's item.
     */
    public function linkExisting(Product $product, mixed $item): void
    {
        if (is_array($item) && ! empty($item['id'])) {
            $this->rememberItemId($product, (int) $item['id']);
        }
    }

    /**
     * A plain update: saving the Product model would queue a menu re-read for every machine carrying it.
     */
    private function rememberItemId(Product $product, int $itemId): void
    {
        $before = $product->cms_refer_id;
        if ((int) $before === $itemId) {
            return;
        }

        Product::withoutGlobalScopes()->whereKey($product->id)->update(['cms_refer_id' => $itemId]);
        $product->cms_refer_id = $itemId;
        UserLogger::recordChanges($product, ['cms_refer_id' => [$before, $itemId]]);
    }

    /** CMS's field messages are English only; the page shows ours, in the user's language. */
    private function fieldErrors(array $cmsErrors): array
    {
        $errors = [];
        foreach (array_keys($cmsErrors) as $field) {
            $errors[$field] = match ($field) {
                'name' => str_contains(strtolower((string) (is_array($cmsErrors[$field]) ? reset($cmsErrors[$field]) : $cmsErrors[$field])), 'already')
                    ? __('Another CMS item already has this name. Change the name for CMS.')
                    : __('Key in the name for CMS.'),
                'unit' => __('Choose a unit CMS knows.'),
                'base_unit' => __('Key in the total pieces in one carton (1 or more).'),
                'itemcategory_id' => __('Choose the CMS item category.'),
                default => __('CMS refused the code.'),
            };
        }

        return $errors;
    }

    private function refusal(int $status): string
    {
        return match ($status) {
            401, 403 => __('CMS refused the key. Ask IT to check the CMS item key on both systems.'),
            503 => __('Creating items is not set up on CMS yet.'),
            default => __('CMS answered with an error (:status).', ['status' => $status]),
        };
    }

    private function client(): PendingRequest
    {
        return Http::withHeaders(['X-Sys-Api-Key' => (string) config('app.cms_item_create_key')])
            ->withOptions(['verify' => app()->environment('production')])
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout(20);
    }

    private function url(string $path): string
    {
        return rtrim((string) config('app.cms_url'), '/').$path;
    }
}
