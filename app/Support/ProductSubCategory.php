<?php

namespace App\Support;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * A product's SubCategory must belong to its Category (Brian, 2026-12-07). Product → Create / Edit
 * only offer the chosen Category's sub-categories (resources/js/utils/productSubCategory.js); this
 * is the server side of that rule.
 *
 * Only a CHANGE is checked: on 2026-12-07 prod held 62 products whose saved pair disagrees (e.g.
 * Category "Ice cream" with SubCategory "Pint" of "Frozen Yogurt"), and saving any other field on
 * them must not start failing. Choosing either field again has to give a matching pair.
 */
class ProductSubCategory
{
    public static function assertMatches(Request $request, ?Product $product = null): void
    {
        $subCategoryId = $request->exists('category_id') ? $request->input('category_id') : $product?->category_id;
        $categoryId = $request->exists('category_group_id') ? $request->input('category_group_id') : $product?->category_group_id;
        $subCategoryId = filled($subCategoryId) ? (int) $subCategoryId : null;
        $categoryId = filled($categoryId) ? (int) $categoryId : null;

        if ($subCategoryId === null) {
            return;
        }
        if ($product && $subCategoryId === $product->category_id && $categoryId === $product->category_group_id) {
            return;
        }

        $subCategory = Category::find($subCategoryId);
        if ($subCategory && (int) $subCategory->category_group_id !== (int) $categoryId) {
            throw ValidationException::withMessages([
                'category_id' => __('This SubCategory belongs to another Category. Choose one under the Category you picked.'),
            ]);
        }
    }
}
