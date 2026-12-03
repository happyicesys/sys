<?php

namespace App\Http\Controllers\SmartFreezer;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\SmartFreezer\Zijia\ZijiaBarcodeSync;
use App\Services\SmartFreezer\Zijia\ZijiaPlannedBarcode;
use App\Services\SmartFreezer\Zijia\ZijiaSkuApplicationService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Product → Edit → Smart Freezer AI Training: save a product's modelling application to Zijia
 * and submit it (ZijiaSkuApplicationService). Permission: `update products`.
 */
class ZijiaAiTrainingController extends Controller
{
    public function __construct(private readonly ZijiaSkuApplicationService $applications) {}

    public function save(Request $request, int $productId): RedirectResponse
    {
        $product = Product::findOrFail($productId);
        $data = $request->validate([
            'sku_name' => ['nullable', 'string', 'max:255'],
            'brand_name' => ['nullable', 'string', 'max:100'],
            'spec' => ['nullable', 'string', 'max:50'],
            'category' => ['nullable', 'integer'],
            'package_type' => ['nullable', 'integer'],
            // JPEG / PNG / WebP only: what GD reads on every server and what the squared copy is made from.
            'package_image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5000'],
            'photos' => ['nullable', 'array'],
            'photos.high' => ['nullable', 'array', 'max:20'],
            'photos.high.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:5000'],
            'photos.horizontal' => ['nullable', 'array', 'max:20'],
            'photos.horizontal.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:5000'],
            'photos.low' => ['nullable', 'array', 'max:20'],
            'photos.low.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:5000'],
            'remove' => ['nullable', 'array'],
            'remove.*' => ['string', 'max:2048'],
            'start_new' => ['nullable', 'boolean'],
        ]);

        $this->applications->saveDraft(
            $product,
            $data,
            array_map(fn ($files) => array_values(array_filter((array) $files)), (array) ($request->file('photos') ?? [])),
            $request->file('package_image'),
            array_values((array) ($data['remove'] ?? [])),
            $request->user(),
            (bool) ($data['start_new'] ?? false),
        );

        return back()->with('success', __('AI training draft saved.'));
    }

    /**
     * The barcode staff will type in Zijia's portal, chosen here first (ZijiaPlannedBarcode): generate one, set one
     * (the pack's EAN-13, or a code already registered there) or clear it. Linked by the 30-minute sync once their
     * library lists it.
     */
    public function plannedBarcode(Request $request, int $productId, ZijiaPlannedBarcode $planned, ZijiaBarcodeSync $sync): RedirectResponse
    {
        $product = Product::findOrFail($productId);
        $data = $request->validate([
            'action' => ['required', 'in:generate,set'],
            'code' => ['nullable', 'string', 'max:64'],
        ]);

        try {
            if ($data['action'] === 'generate') {
                $code = $planned->generate($product);
            } else {
                $planned->set($product, $data['code'] ?? null);
                $code = $product->zijia_planned_barcode;
            }
        } catch (DomainException $e) {
            return back()->withErrors(['planned_barcode' => $e->getMessage()]);
        }

        // Keyed in from their portal: it is usually approved and listed already, so link it now.
        if ($data['action'] === 'set' && $code) {
            $result = $sync->pullPlanned($product);
            if ($result['outcome'] === 'set') {
                dispatch(fn () => app(ZijiaBarcodeSync::class)->importOne($product))->afterResponse();

                return back()->with('success', __('Linked to the service provider\'s ":name" (:code).', ['name' => $result['zijia_name'] ?? '?', 'code' => $code]));
            }

            return back()->with('success', $result['outcome'] === 'unreachable'
                ? __('Saved :code. The service provider did not answer; it is checked again every 30 minutes.', ['code' => $code])
                : __('Saved :code. The service provider\'s library does not offer it yet; it is checked again every 30 minutes.', ['code' => $code]));
        }

        return back()->with('success', $code
            ? __('Barcode for the service provider saved: :barcode. Type it exactly so in their portal.', ['barcode' => $code])
            : __('Barcode for the service provider cleared.'));
    }

    public function submit(Request $request, int $productId): RedirectResponse
    {
        $product = Product::findOrFail($productId);
        $application = $this->applications->current($product);
        abort_if($application === null, 422, __('Save a draft first.'));

        $application = $this->applications->queueSubmit($application, $request->user());

        if ($application->isSending()) {
            return back()->with('success', __('Sending to the service provider in the background. They can take several minutes; you may leave this page and check back later.'));
        }

        if ($application->status === 'draft') {
            return back()->with('error', __('The service provider gave no answer, or no reason. They may have received it; send it again as the same application.'));
        }

        return back()->with($application->status === 'submitted' ? 'success' : 'error',
            $application->status === 'submitted'
                ? "Submitted to the service provider as application {$application->application_no}. Their approval will update the barcode here."
                : __('The service provider refused the application: :error', ['error' => $application->last_error]));
    }
}
