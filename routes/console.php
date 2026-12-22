<?php

use App\Enums\AdStatus;
use App\Models\Ad;
use App\Models\ContactMessage;
use App\Models\InboxItem;
use App\Models\ScamAppeal;
use App\Support\Ads\AdCounters;
use App\Support\Ads\AdStats;
use App\Support\Cache\PageCache;
use App\Support\Health\HealthChecker;
use App\Support\Money\Boosts;
use App\Support\Notify\Inbox;
use App\Support\Safety\GuestReports;
use App\Support\Share\ShareImage;
use App\Support\Watchdog\Checks\CodeFilesCheck;
use App\Support\Watchdog\Watchdog;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/*
| One cron job runs everything (VPS and shared hosting):
|   * * * * * cd /path/to/iibsom && php artisan schedule:run >> /dev/null 2>&1
*/

// Proves the scheduler is running (shown on the admin health page).
Schedule::call(fn () => app(HealthChecker::class)->beat())
    ->name('heartbeat')
    ->everyMinute();

// Watchdog (PR 94): checks every 5 minutes and once a night; alerts by email / Telegram. Never inside a visitor's request.
Schedule::command('iibsom:watchdog')->name('watchdog')->everyFiveMinutes()->withoutOverlapping(10);
Schedule::command('iibsom:watchdog digest')->name('watchdog-digest')->everyFiveMinutes()->withoutOverlapping(10);
Schedule::command('iibsom:watchdog hourly')->name('watchdog-hourly')->hourlyAt(17)->withoutOverlapping(30);
Schedule::command('iibsom:watchdog daily')->name('watchdog-daily')->dailyAt('03:20')->timezone('Africa/Mogadishu')->withoutOverlapping(30);
Schedule::call(fn () => Watchdog::prune())->name('watchdog-prune')->dailyAt('04:20')->timezone('Africa/Mogadishu');

// Shared hosting has no always-running queue worker, so cron works the queue.
if (config('iibsom.hosting') === 'shared') {
    Schedule::command('queue:work --stop-when-empty --max-time=50 --tries=3')
        ->name('shared-queue-worker')
        ->everyMinute()
        ->withoutOverlapping(5);
}

// Live ads past their end date become "expired" (sellers can renew them).
Schedule::command('iibsom:ads:expire')->name('expire-ads')->hourly()->withoutOverlapping();

// Search suggestions: words from live ad titles (PR 63).
Schedule::command('iibsom:search-terms')->name('search-terms')->dailyAt('03:50')->withoutOverlapping();

// Notifications older than 180 days are deleted (PR 66).
Schedule::call(fn () => InboxItem::where('created_at', '<', now()->subDays(Inbox::KEEP_DAYS))->limit(50000)->delete())
    ->name('prune-notifications')->dailyAt('04:10');

// Contact form messages older than 180 days are deleted (PR 69).
Schedule::call(fn () => ContactMessage::where('created_at', '<', now()->subDays(ContactMessage::KEEP_DAYS))->delete())
    ->name('prune-contact-messages')->dailyAt('04:15');

// Weekly numbers to the owner: Monday 07:00 Mogadishu time (the command never sends a week twice).
Schedule::command('iibsom:weekly-summary')->name('weekly-summary')
    ->weeklyOn(1, '07:00')->timezone('Africa/Mogadishu')->withoutOverlapping();

Artisan::command('iibsom:ads:expire', function () {
    if (! feature('ads.expiry')) {
        $this->info('Ad expiry is switched off.');

        return 0;
    }

    $ended = fn () => Ad::where('status', AdStatus::Live)->whereNotNull('expires_at')->where('expires_at', '<=', now());
    $places = $ended()->select(['id', 'category_id', 'city_id'])->get();
    $count = 0;
    foreach ($places->chunk(1000) as $chunk) { // after a long stop many ads can end at once
        $count += $ended()->whereKey($chunk->modelKeys())->update(['status' => AdStatus::Expired->value, 'updated_at' => now()]);
    }

    // A plain update skips the model events: recount the home page numbers and drop the kept pages of these ads
    // (bug hunt 2026-12-22: "Cars 3 ads" stayed while only 2 were live).
    if ($count > 0) {
        AdCounters::deferred(fn () => $places->each(fn (Ad $ad) => AdCounters::refreshFor($ad)));
        $places->each(fn (Ad $ad) => PageCache::adChanged($ad->id));
    }

    $this->info("Expired {$count} ads.");

    return 0;
})->purpose('Mark live ads past their end date as expired');

Artisan::command('iibsom:health', function (HealthChecker $health) {
    $icons = ['ok' => '<info>OK  </info>', 'warn' => '<comment>WARN</comment>', 'fail' => '<error>FAIL</error>'];

    foreach ($health->run() as $check) {
        $this->line($icons[$check['status']].'  '.str_pad($check['label'], 20).$check['message']);
        if ($check['fix']) {
            $this->line('      → '.$check['fix']);
        }
    }

    return $health->healthy() ? 0 : 1;
})->purpose('Check what works on this server (database, cache, cron, queue, storage, images)');

// Saved-search alerts (Phase 2, switch "saved_searches"): new matching ads, once a day.
Schedule::command('iibsom:saved-search-alerts')->name('saved-search-alerts')
    ->dailyAt('08:00')->timezone('Africa/Mogadishu')->withoutOverlapping();

// Ad stats: delete daily counts older than 13 months.
Schedule::call(fn () => AdStats::prune())->name('ad-stats-prune')->dailyAt('03:30')->timezone('Africa/Mogadishu');

// Guest reports: the phone/email a guest left is removed 30 days after the report was handled.
Schedule::call(fn () => GuestReports::pruneContacts())->name('guest-report-contacts')->dailyAt('03:40')->timezone('Africa/Mogadishu');

// Scam number reviews (PR 109): the contact a person left is removed 30 days after the decision.
Schedule::call(fn () => ScamAppeal::pruneContacts())
    ->name('scam-appeal-contacts')->dailyAt('03:42')->timezone('Africa/Mogadishu');

// Share pictures (PR 110): pictures of ads that ended or were removed are deleted.
Schedule::call(fn () => ShareImage::prune())->name('share-images-prune')->dailyAt('03:47')->timezone('Africa/Mogadishu');

// ID photos (PR 107): unchecked requests end after 30 days; photos with no use are deleted. Runs even with the switch OFF.
// Photos uploaded but never used in an ad: deleted after 30 days (owner 2026-12-22).
Schedule::command('iibsom:photos:clean')->name('photos-clean')->dailyAt('03:55')->timezone('Africa/Mogadishu')->withoutOverlapping();

Schedule::command('iibsom:verifications:clean')->name('verifications-clean')->dailyAt('03:45')->timezone('Africa/Mogadishu')->withoutOverlapping();

// Paid boosts: a boost that ended goes back to a normal ad.
Schedule::call(fn () => Boosts::endExpired())->name('end-boosts')->everyMinute()->withoutOverlapping();

// After you update the site's code: the Watchdog's code check takes the new files as normal (PR 95).
Artisan::command('iibsom:watchdog:baseline', function () {
    $this->info('Saved the fingerprints of '.CodeFilesCheck::baseline().' code files. The next nightly check compares with these.');

    return 0;
})->purpose('Accept the current code files as normal for the Watchdog (run after every update)');
