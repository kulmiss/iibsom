<?php

namespace App\Console\Commands;

use App\Models\AdPhoto;
use App\Support\Ads\AdForm;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Photos uploaded for an ad that was never sent (tab closed, draft cleared) are deleted after 30 days,
 * files too (owner 2026-12-22). Photos that belong to an ad are never touched.
 */
class CleanUnusedPhotos extends Command
{
    public const KEEP_DAYS = 30;

    protected $signature = 'iibsom:photos:clean';

    protected $description = 'Delete photos that were uploaded but never used in an ad (after 30 days)';

    public function handle(): int
    {
        $deleted = 0;
        AdPhoto::query()->whereNull('ad_id')->where('created_at', '<', now()->subDays(self::KEEP_DAYS))
            ->chunkById(200, function ($photos) use (&$deleted) {
                foreach ($photos as $photo) {
                    rescue(function () use ($photo, &$deleted) {
                        AdForm::deletePhoto($photo);
                        $deleted++;
                    }, report: false);
                }
            });

        Log::info('photos.clean', ['deleted' => $deleted]);
        $this->info("Deleted {$deleted} unused photo(s).");

        return self::SUCCESS;
    }
}
