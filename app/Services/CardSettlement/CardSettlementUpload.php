<?php

namespace App\Services\CardSettlement;

use App\Jobs\MatchCardSettlementReport;
use App\Models\CardSettlementReport;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The one way a settlement report file enters mark1 (Card Settlement's own upload and the
 * GST & Reconciliation Files tab both call it). A file whose exact bytes are already in is
 * refused (`file_sha1`, 2026-12-05): three NETS days were uploaded twice before this, and the
 * second copies sat in the list as "synced" though every line was a duplicate.
 */
class CardSettlementUpload
{
    /** The report already holding these exact bytes, or null. */
    public function existingCopy(UploadedFile $file): ?CardSettlementReport
    {
        return CardSettlementReport::with('uploader:id,name')
            ->where('file_sha1', sha1_file($file->getRealPath()))
            ->orderBy('id')
            ->first();
    }

    public function store(UploadedFile $file, string $provider, ?int $userId): CardSettlementReport
    {
        // Private object storage (DO Spaces / S3), never the public app disk: a settlement
        // report is finance data, served only through the authed download route.
        $disk = CardSettlementReport::storageDisk();
        $dir = config('card_settlement.storage_folder', 'card-settlements');
        $extension = strtolower($file->getClientOriginalExtension() ?: 'csv');
        $storedPath = Storage::disk($disk)->putFileAs(
            $dir,
            $file,
            now()->format('Ymd_His').'_'.Str::random(8).'.'.$extension
        );

        $report = CardSettlementReport::create([
            'provider' => $provider,
            'original_filename' => $file->getClientOriginalName(),
            'file_sha1' => sha1_file($file->getRealPath()),
            'storage_disk' => $disk,
            'status' => CardSettlementReport::STATUS_UPLOADED,
            'uploaded_by' => $userId,
        ]);

        $report->attachments()->create([
            'full_url' => route('card-settlements.download', $report->id),
            'local_url' => $storedPath,
            'name' => $file->getClientOriginalName(),
            'type' => 'card-settlement-report',
        ]);

        MatchCardSettlementReport::dispatch($report->id);

        return $report;
    }

    /** "This file is already in: 18 Oct, uploaded 20 Oct 2026 by X." */
    public static function refusal(CardSettlementReport $copy): string
    {
        return __('This file is already in (:day file, uploaded :uploaded by :who). Nothing was stored twice.', [
            'day' => $copy->cutover_date ? $copy->cutover_date->format('d M Y') : $copy->original_filename,
            'uploaded' => $copy->created_at?->format('d M Y H:i'),
            'who' => $copy->uploader?->name ?? '-',
        ]);
    }
}
