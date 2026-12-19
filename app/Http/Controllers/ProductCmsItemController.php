<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Services\Cms\CmsItemCreator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Product → Edit "Create in CMS": the dialog's data and its Create button (CmsItemCreator). */
class ProductCmsItemController extends Controller
{
    public function show(Request $request, CmsItemCreator $creator, $productId): JsonResponse
    {
        $product = $this->product($request, $creator, $productId);

        $options = $creator->options($product);
        if ($options['ok']) {
            $creator->linkExisting($product, $options['item'] ?? null);
        }

        return response()->json($options + [
            'product' => [
                'code' => $product->code,
                'name' => $product->name,
                'refer_id' => $product->cms_refer_id,
                'is_cms_source' => $creator->canCreateFor($product),
            ],
        ], $options['ok'] ? 200 : 502);
    }

    public function store(Request $request, CmsItemCreator $creator, $productId): JsonResponse
    {
        $product = $this->product($request, $creator, $productId);

        if (! $creator->canCreateFor($product)) {
            return response()->json(['ok' => false, 'message' => __('Only a product whose Qty in Warehouse comes from the CMS API needs a CMS item. Change it and Save first.')], 422);
        }

        $input = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'unit' => ['required', 'string', 'max:50'],
            'base_unit' => ['required', 'integer', 'min:1', 'max:10000'],
            'itemcategory_id' => ['required', 'integer', 'min:1'],
        ], [
            'base_unit.*' => __('Key in the total pieces in one carton (1 or more).'),
            'itemcategory_id.required' => __('Choose the CMS item category.'),
        ]);

        $result = $creator->create($product, $input, $request->user());

        return response()->json($result, $result['ok'] ? 200 : (isset($result['errors']) ? 422 : 502));
    }

    /** Scoped lookup (OperatorProductFilterScope), then the HappyIce-staff rule. */
    private function product(Request $request, CmsItemCreator $creator, $productId): Product
    {
        abort_unless($creator->allowedFor($request->user()), 403);

        return Product::findOrFail($productId);
    }
}
