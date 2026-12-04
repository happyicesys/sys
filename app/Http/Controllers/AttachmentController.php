<?php

namespace App\Http\Controllers;

use App\Jobs\Vend\PushApkSettingSync;
use App\Models\ApkSetting;
use App\Models\Attachment;
use App\Models\Customer;
use App\Models\OpsJobItem;
use App\Models\ProductMapping;
use App\Models\VendConfig;
use App\Support\OperatorScope;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/**
 * Rename / delete of an attachment, shared by the pages that list them. Attachments have no scope
 * of their own, so the parent record decides: the viewer must be able to reach it (its global
 * scopes, or the checks below) and hold the permission its own upload route asks for.
 *
 * Callers (2026-12-04): AttachmentList, AttachmentListProductMapping, AttachmentOverview and
 * Customer/Edit's contracts. A parent type not in PARENT_PERMISSIONS has no such page (Product
 * photos, export files, settlement reports, service notice and stock check files have their own
 * routes) and is refused. Give a new page's parent a line here.
 */
class AttachmentController extends Controller
{
    use Concerns\ScopesOpsJobToViewer;

    private const PARENT_PERMISSIONS = [
        ApkSetting::class => 'update apk-settings',
        Customer::class => 'update customers',
        OpsJobItem::class => 'update operations',
        ProductMapping::class => 'update product-mappings',
        VendConfig::class => 'update vend-configs',
    ];

    private function editableAttachment($id): Attachment
    {
        $attachment = Attachment::findOrFail($id);
        $permission = self::PARENT_PERMISSIONS[$attachment->modelable_type] ?? null;

        abort_unless($permission !== null && auth()->user()?->can($permission), 403);

        // Null when the parent is gone or a global scope hides it from this viewer.
        $parent = $attachment->modelable;
        abort_if($parent === null, 404);

        if ($parent instanceof OpsJobItem) {
            $this->assertWithinViewerCeiling($parent->opsJob);
            // RestockPhotoService is the only writer of these (they gate Open Door).
            abort_if(in_array((int) $attachment->type, OpsJobItem::RESTOCK_PHOTO_TYPES, true), 403);
        }

        // VendConfig has no scope; one without an operator is shared by all.
        if ($parent instanceof VendConfig && $parent->operator_id !== null) {
            abort_unless(in_array((int) $parent->operator_id, OperatorScope::salesCeiling(auth()->user()), true), 404);
        }

        return $attachment;
    }

    /**
     * If this attachment belongs to an apk_setting, its machines need to know:
     * the name drives the on-device filename (and therefore the play order in
     * "mixed" banner mode), and a delete must remove the file from the fleet.
     * No-op for every other owner type, so the shared endpoints are unchanged.
     */
    private function pushIfApkSettingMedia(?Attachment $attachment): void
    {
        if ($attachment && $attachment->modelable_type === ApkSetting::class) {
            PushApkSettingSync::schedule((int) $attachment->modelable_id);
        }
    }

    public function update(Request $request, $id)
    {
        $attachment = $this->editableAttachment($id);

        // Never the owner or the file columns. `type` is the menu's price tier on a product mapping;
        // on every other parent it is the slot the file sits in, which no page changes.
        $attachment->update(Arr::except($request->validate([
            'name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'desc' => ['sometimes', 'nullable', 'string'],
            'sequence' => ['sometimes', 'nullable', 'integer'],
            'type' => ['sometimes', 'nullable', 'integer'],
        ]), $attachment->modelable_type === ProductMapping::class ? [] : ['type']));

        $this->pushIfApkSettingMedia($attachment);

        return redirect()->back();
    }

    public function delete($id)
    {
        // 404s on a missing row: a double-click or a second tab deleting it.
        $attachment = $this->editableAttachment($id);
        $attachment->deleteFileIfUnshared();

        $attachment->delete();

        // The in-memory model keeps its attributes after delete().
        $this->pushIfApkSettingMedia($attachment);

        return redirect()->back();
    }
}
