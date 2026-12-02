<?php

namespace Database\Seeders;

use App\Enums\AdStatus;
use App\Jobs\ProcessAdPhoto;
use App\Models\Ad;
use App\Models\AdminActivity;
use App\Models\AdPhoto;
use App\Models\Area;
use App\Models\Category;
use App\Models\City;
use App\Models\Report;
use App\Models\User;
use App\Support\Ads\AdCounters;
use App\Support\Ads\AdSnapshot;
use App\Support\Features\FeatureManager;
use App\Support\Search\AdFilters;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;

/**
 * Demo data for local testing and demos. NEVER runs in production.
 *
 *   php artisan iib:demo-reset            (recommended: removes old demo data first)
 *   php artisan db:seed --class=DemoSeeder
 *
 * Everything gets is_demo = true, so "Delete all demo data" removes exactly this.
 * Same result every time (fixed random seed).
 */
class DemoSeeder extends Seeder
{
    /** All live, all with photos (owner, 2026-11-21). */
    public const ADS = 500;

    /** Every sub category gets at least this many ads, so no category page is empty. */
    public const PER_CATEGORY = 3;

    /** Titles shorter than this get a few more words (see mediumTitle()). */
    public const MEDIUM_TITLE = 30;

    public const USERS = 64;

    public const REPORTS = 18;

    public const HISTORY_DAYS = 110;

    /** Turn off for fast tests: ads are made without photos. */
    public bool $withPhotos = true;

    /** @var array<string, array{email:string, password:string, secret:string}> shown once at the end */
    public array $staffLogins = [];

    private CarbonImmutable $now;

    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('Demo data never runs in production (APP_ENV=production).');
        }

        if (! Category::exists()) {
            $this->call(DatabaseSeeder::class);
        }

        mt_srand(2026);
        $this->now = CarbonImmutable::now();

        $mogadishu = City::where('slug', 'mogadishu')->firstOrFail();
        $areas = array_map(fn (Area $a) => $a->id, array_values(Area::where('city_id', $mogadishu->id)->get(['id'])->all()));

        [$moderator, $support] = $this->staff();
        $users = $this->customers($mogadishu->id);
        $content = require database_path('demo/content.php');
        $categories = Category::with('fields')->whereIn('slug', array_keys($content))->get()->keyBy('slug');
        $photoPool = $this->photoPool();

        $made = [];
        $sellers = array_values(array_filter($users, fn (User $u) => $u->banned_at === null)); // a banned seller has no live ads
        Ad::withoutEvents(function () use (&$made, $content, $categories, $sellers, $mogadishu, $areas, $moderator, $photoPool) {
            $turn = [];
            foreach ($this->plan(array_values(array_filter(array_map('strval', array_keys($content)), fn ($s) => $categories->has($s)))) as $slug) {
                // Titles take turns, so each category shows different ads.
                $items = $content[$slug];
                $item = $items[($turn[$slug] = ($turn[$slug] ?? -1) + 1) % count($items)];
                [$title, $min, $max] = $item;
                $category = $categories->get($slug);
                if (! $category) {
                    continue; // never: plan() only uses categories that exist
                }
                $title = $this->mediumTitle($title, (string) $category->parent?->slug);
                $ad = $this->ad($category, $title, $min, $max, $sellers[array_rand($sellers)], $mogadishu->id, $areas, $moderator);
                // Only photos of the same kind as the title (a Toyota ad never shows a Nissan).
                $this->photos($ad, isset($item[3]) ? ($photoPool[self::kind($item[3])] ?? []) : []);
                $made[] = $ad;
            }
        });

        $this->reports($made, $users, $moderator);
        $this->history($made, $moderator, $support, $users);
        $this->stats($made);

        AdSnapshot::backfill(); // approved demo ads get their "approved version" (for the Edited badge)
        app(FeatureManager::class)->set('site.demo_data', true);
        AdCounters::refreshAll();
        AdFilters::rebuildAll(); // the ads above skip the model events: fill the fast filters (brand, year…) too (bug hunt 2026-12-02)

        $this->command?->info(count($made).' demo ads, '.count($users).' demo users, '.self::REPORTS.' reports. "Show demo data" is ON.');
        foreach ($this->staffLogins as $role => $login) {
            $this->command?->line("  {$role}: {$login['email']}  password: {$login['password']}  2FA key: {$login['secret']}");
        }
    }

    // -----------------------------------------------------------------------

    /** Demo staff, with 2FA already set up (add the key to an authenticator app). */
    /** @return array{0: User, 1: User} moderator, support */
    private function staff(): array
    {
        $out = [];
        foreach (['moderator' => 'Hodan Ali (demo)', 'support' => 'Abdi Warsame (demo)'] as $role => $name) {
            $password = Str::password(16, symbols: false);
            $secret = (new Google2FA)->generateSecretKey(32);
            $user = $this->userByEmail("demo-{$role}@demo.iibsom.test");
            $user->forceFill([
                'name' => $name, 'password' => $password, 'role' => $role, 'is_demo' => true, 'email_verified_at' => $this->now,
                'two_factor_secret' => $secret, 'two_factor_confirmed_at' => $this->now, 'two_factor_recovery_codes' => [],
                'created_at' => $this->now->subDays(self::HISTORY_DAYS + 5),
            ])->save();
            $this->staffLogins[$role] = ['email' => $user->email, 'password' => $password, 'secret' => $secret];
            $out[] = $user;
        }

        return $out;
    }

    private function userByEmail(string $email): User
    {
        return User::where('email', $email)->first() ?? (new User)->forceFill(['email' => $email]);
    }

    /** DEMO_PHONE from .env (e.g. the owner's number on the demo site), if it looks like +country digits. */
    public static function demoPhone(): ?string
    {
        $phone = preg_replace('/[\s-]/', '', (string) config('iibsom.demo_phone'));

        return preg_match('/^\+[1-9]\d{7,14}$/', (string) $phone) ? $phone : null;
    }

    /** @return list<User> */
    private function customers(int $cityId): array
    {
        $first = ['Abdi', 'Ahmed', 'Mohamed', 'Hassan', 'Hussein', 'Ali', 'Omar', 'Yusuf', 'Ibrahim', 'Farah', 'Abdirahman', 'Abdullahi', 'Mustafa', 'Said', 'Liban',
            'Hodan', 'Amina', 'Fadumo', 'Hawa', 'Ifrah', 'Sahra', 'Khadija', 'Asha', 'Nasra', 'Ubah', 'Deeqa', 'Hibo', 'Muna', 'Ayaan', 'Ruqiya', 'Sagal', 'Halima'];
        $family = ['Warsame', 'Jama', 'Abdi', 'Nur', 'Osman', 'Aden', 'Guled', 'Elmi', 'Hirsi', 'Mohamud', 'Shire', 'Dahir', 'Ismail', 'Barre', 'Ahmed', 'Farah', 'Hassan'];
        $users = [];

        for ($i = 1; $i <= self::USERS; $i++) {
            $joined = $this->now->subDays(mt_rand(1, self::HISTORY_DAYS))->subMinutes(mt_rand(0, 1440));
            $user = $this->userByEmail("demo{$i}@demo.iibsom.test");
            $user->forceFill([
                'name' => $first[array_rand($first)].' '.$family[array_rand($family)],
                'phone' => self::demoPhone() ?? '+25261'.str_pad((string) (1000000 + $i * 7919 % 8999999), 7, '0', STR_PAD_LEFT),
                'phone_has_whatsapp' => mt_rand(1, 10) > 2,
                'city_id' => $cityId,
                'role' => User::CUSTOMER,
                'is_demo' => true,
                'email_verified_at' => $joined,
                'terms_accepted_at' => $joined,
                'profile_completed_at' => $joined,
                'last_login_at' => $joined->addDays(mt_rand(0, 20))->min($this->now),
                'banned_at' => $i % 31 === 0 ? $this->now->subDays(mt_rand(1, 20)) : null,
                'ban_reason' => $i % 31 === 0 ? 'Scam ads (demo)' : null,
                'created_at' => $joined,
            ])->save();
            $users[] = $user;
        }

        return $users;
    }

    /**
     * Which category each ad goes in: every category PER_CATEGORY times, the rest by weight, mixed up.
     *
     * @param  list<string>  $slugs
     * @return list<string>
     */
    private function plan(array $slugs): array
    {
        $plan = [];
        foreach ($slugs as $slug) {
            array_push($plan, ...array_fill(0, self::PER_CATEGORY, $slug));
        }
        while (count($plan) < self::ADS) {
            $plan[] = $this->pickCategory($slugs);
        }
        $plan = array_slice($plan, 0, self::ADS);
        shuffle($plan);

        return $plan;
    }

    /** Popular categories get more ads, like on a real site. */
    /** @param  list<string>  $slugs */
    private function pickCategory(array $slugs): string
    {
        $busy = ['cars' => 6, 'mobile-phones' => 6, 'houses-for-rent' => 5, 'land' => 4, 'houses-for-sale' => 3, 'goats-sheep' => 3, 'camels' => 3,
            'job-vacancies' => 3, 'laptops-computers' => 3, 'furniture' => 2, 'solar-generators' => 2, 'motorcycles' => 2];
        $weights = array_map(fn ($s) => $busy[$s] ?? 1, $slugs);
        $roll = mt_rand(1, array_sum($weights));
        foreach ($slugs as $k => $slug) {
            if (($roll -= $weights[$k]) <= 0) {
                return $slug;
            }
        }

        return $slugs[0];
    }

    /** @param  list<int>  $areas */
    private function ad(Category $category, string $title, int $min, int $max, User $user, int $cityId, array $areas, User $moderator): Ad
    {
        $age = mt_rand(60 * 3, self::HISTORY_DAYS * 1440); // minutes
        $created = $this->now->subMinutes($age);
        $reviewed = $created->addMinutes(mt_rand(20, 300))->min($this->now);
        $days = $age / 1440;

        $price = $max > 0 ? $this->nicePrice(mt_rand($min, $max)) : null;

        $ad = new Ad([
            'category_id' => $category->id,
            'city_id' => $cityId,
            'area_id' => $areas ? $areas[array_rand($areas)] : null,
            'title' => $title,
            'description' => $this->description($category, Str::before($title, ' – ')), // the short name reads better in the text
            'price' => $price,
            'price_negotiable' => $price === null || mt_rand(1, 3) === 1,
            'condition' => $category->has_condition ? (mt_rand(1, 3) === 1 ? 'new' : 'used') : null,
            'fields' => $this->fields($category, $title),
        ]);
        $ad->forceFill([
            'user_id' => $user->id,
            'slug' => Str::limit(Str::slug($title), 100, ''),
            'status' => AdStatus::Live,
            'is_demo' => true,
            'content_hash' => hash('sha256', 'demo|'.Str::uuid()),
            'created_at' => $created,
            'updated_at' => $reviewed,
        ]);

        $ad->reviewed_by = $moderator->id;
        $ad->reviewed_at = $reviewed->toMutable();
        $ad->published_at = $reviewed->toMutable();
        $ad->expires_at = ($days > 55
            ? $this->now->addDays(mt_rand(3, 50))        // renewed by the seller
            : $reviewed->addDays(60))->toMutable();

        $ad->save();

        return $ad;
    }

    /**
     * Short titles get a few more words, like real sellers write (owner, 2026-11-21: "medium size, not very short").
     * "Plumber" → "Plumber – fast and honest work in Mogadishu". Long titles stay as they are.
     */
    public static function mediumTitle(string $title, string $parent): string
    {
        if (mb_strlen($title) >= self::MEDIUM_TITLE) {
            return $title;
        }
        $extra = match ($parent) {
            'vehicles' => ['clean, ready to drive', 'good condition, papers ready', 'well kept, fair price', 'no problems, call to see it'],
            'property' => ['near the main road', 'water and electricity ready', 'good area, see it today', 'quiet and safe area'],
            'livestock', 'agriculture' => ['healthy, good price', 'fresh from the farm', 'good quality, delivery possible', 'ready now, fair price'],
            'services' => ['fast and honest work in Mogadishu', 'trusted, many years of experience', 'call or WhatsApp today', 'good price, every day'],
            'jobs' => ['full time in Mogadishu', 'apply today, good salary', 'start this month', 'send your CV by WhatsApp'],
            default => ['good condition, fair price', 'original, delivery in Mogadishu', 'clean and ready to use', 'good quality, price negotiable'],
        };

        return $title.' – '.$extra[mt_rand(0, count($extra) - 1)];
    }

    private function nicePrice(int $price): int
    {
        $step = match (true) {
            $price >= 10000 => 500, $price >= 1000 => 50, $price >= 100 => 10, default => 1,
        };

        return max($step, (int) (round($price / $step) * $step));
    }

    private function description(Category $category, string $title): string
    {
        $intro = [
            "{$title}. Very good condition.",
            "Selling {$title}. Everything works well.",
            "{$title}, clean and ready.",
            "I am selling {$title}.",
        ];
        $middle = [
            'You can come and see it before you pay.', 'No problems, well looked after.', 'Price is a little negotiable for serious buyers.',
            'Delivery possible inside Mogadishu.', 'Original, not a copy.', 'Bought last year, used with care.', 'Many more in stock.',
            'Good for family use.', 'We are open every day from 8am to 9pm.', 'Serious buyers only, please.',
        ];
        $end = ['Call or WhatsApp.', 'Call me for more details.', 'WhatsApp me for more photos.', 'Thank you.'];
        $parent = $category->parent?->slug;
        if (in_array($parent, ['jobs', 'services'], true)) {
            $middle = ['Many years of experience.', 'Fast, honest and good work.', 'Available every day, also weekends.', 'Good references.', 'Salary depends on experience.', 'Send your CV by WhatsApp.'];
            $intro = ["{$title}.", "{$title}, in Mogadishu.", "{$title}. Please read below."];
        }
        shuffle($middle);

        return $intro[array_rand($intro)]."\n\n".implode(' ', array_slice($middle, 0, mt_rand(2, 4)))."\n\n".$end[array_rand($end)];
    }

    /** Custom field values that make sense (brand from the title when it is there). */
    /** @return array<string, int|bool|string> */
    private function fields(Category $category, string $title): array
    {
        $values = [];
        foreach ($category->allFields() as $field) {
            $values[$field->key] = match (true) {
                $field->key === 'body_type' => $this->bodyType($title),
                $field->key === 'ram' && $category->slug === 'mobile-phones' => stripos($title, 'nokia') !== false ? null : ['3-gb', '4-gb', '6-gb', '8-gb'][mt_rand(0, 3)],
                default => null,
            } ?? match ($field->type) {
                'select' => $this->pickOption($field->optionList(), $title, $field->key === 'brand'),
                'boolean' => (bool) mt_rand(0, 1),
                'number' => match ($field->key) {
                    'year' => preg_match('/\b(19|20)\d{2}\b/', $title, $m) ? (int) $m[0] : mt_rand(2006, 2022),
                    'mileage' => mt_rand(30, 260) * 1000,
                    'bedrooms' => preg_match('/(\d) bedroom/', $title, $m) ? (int) $m[1] : mt_rand(1, 5),
                    'bathrooms' => mt_rand(1, 3),
                    'size' => preg_match('/(\d+)x(\d+)/', $title, $m) ? (int) $m[1] * (int) $m[2] : mt_rand(8, 60) * 10,
                    'quantity' => preg_match('/(\d+) (heads|birds|pieces)/', $title, $m) ? (int) $m[1] : mt_rand(1, 30),
                    default => mt_rand(1, 100),
                },
                default => $field->key === 'model' ? trim(preg_replace('/^\S+\s+(\S+(\s\S+)?).*/u', '$1', $title) ?? '', ' ,') : null,
            };
        }

        return array_filter($values, fn ($v) => $v !== null && $v !== '');
    }

    /** Body type from the model in the title (a Hilux is a pickup), so filters give sensible results. */
    private function bodyType(string $title): string
    {
        $types = ['pickup' => ['hilux'], 'suv' => ['land cruiser', 'x-trail', 'pajero', 'harrier', 'tucson', 'discovery', 'surf', 'rav4', 'prado'],
            'van' => ['noah', 'voxy', 'hiace'], 'station-wagon' => ['probox'], 'hatchback' => ['vitz', 'swift', 'fit', 'demio', 'note'],
            'saloon' => ['corolla', 'mark x', 'premio', 'camry', 'allion']];
        foreach ($types as $type => $words) {
            foreach ($words as $word) {
                if (stripos($title, $word) !== false) {
                    return $type;
                }
            }
        }

        return 'other';
    }

    /** @param  array<string, string>  $options */
    private function pickOption(array $options, string $title, bool $isBrand = false): ?string
    {
        // Model names that tell the brand ("iPhone 13" is an Apple).
        $aliases = ['iphone' => 'Apple', 'ipad' => 'Apple', 'macbook' => 'Apple', 'galaxy' => 'Samsung', 'thinkpad' => 'Lenovo',
            'elitebook' => 'HP', 'latitude' => 'Dell', 'redmi' => 'Xiaomi', 'land cruiser' => 'Toyota', 'surf' => 'Toyota'];
        foreach ($aliases as $word => $brand) {
            if (stripos($title, $word) !== false && ($value = array_search($brand, $options, true)) !== false) {
                return (string) $value;
            }
        }
        foreach ($options as $value => $label) {
            if ($label !== 'Other' && stripos($title, (string) $label) !== false) {
                return (string) $value;
            }
        }
        $keys = array_keys($options);
        if ($isBrand) { // never a wrong brand: "Other" when the title doesn't say
            $other = array_search('Other', $options, true);

            return $other !== false ? (string) $other : null;
        }

        return $keys ? (string) $keys[array_rand($keys)] : null;
    }

    // ---- photos -----------------------------------------------------------

    /** Same as slugify() in tools/download-demo-photos: "Toyota Land Cruiser" → "toyota-land-cruiser". */
    public static function kind(string $words): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($words)) ?? '', '-');
    }

    /** @return array<string, list<string>> photo kind => photo files (from tools/download-demo-photos) */
    private function photoPool(): array
    {
        if (! $this->withPhotos || ! is_file($json = database_path('demo/photos.json'))) {
            return [];
        }
        $pool = [];
        $list = json_decode((string) file_get_contents($json), true);
        foreach (is_array($list) ? $list : [] as $p) {
            if (is_array($p) && isset($p['kind'], $p['file']) && is_file(database_path('demo/photos/'.$p['file']))) {
                $pool[(string) $p['kind']][] = (string) $p['file'];
            }
        }

        return $pool;
    }

    /**
     * 1 to 3 photos of the right kind for one ad. Never none when there are photos (every demo ad has a photo).
     *
     * @param  list<string>  $files
     * @return list<string>
     */
    public static function pickPhotos(array $files): array
    {
        if (! $files) {
            return [];
        }
        shuffle($files);

        return array_slice($files, 0, mt_rand(1, min(3, count($files))));
    }

    /** @var array<string, array{disk: ?string, variants: ?array<string, array<string, string>>, width: ?int, height: ?int}|null> each photo is made into sizes only once (null = failed) */
    private array $processed = [];

    /** @param  list<string>  $files */
    private function photos(Ad $ad, array $files): void
    {
        foreach (self::pickPhotos($files) as $sort => $file) {
            if (! array_key_exists($file, $this->processed)) {
                $this->processed[$file] = $this->process($ad, $file);
            }
            $made = $this->processed[$file];
            if ($made === null) {
                continue;
            }
            AdPhoto::create(['ad_id' => $ad->id, 'user_id' => $ad->user_id, 'sort' => $sort, 'status' => 'ready'] + $made);
        }
    }

    /** @return array{disk: ?string, variants: ?array<string, array<string, string>>, width: ?int, height: ?int}|null */
    private function process(Ad $ad, string $file): ?array
    {
        $bytes = file_get_contents(database_path('demo/photos/'.$file));
        if ($bytes === false) {
            return null;
        }
        $upload = 'uploads/demo/'.Str::uuid().'.jpg';
        Storage::disk('local')->put($upload, $bytes);
        $photo = AdPhoto::create(['user_id' => $ad->user_id, 'upload_path' => $upload, 'status' => 'processing']);

        rescue(fn () => ProcessAdPhoto::dispatchSync($photo->id), report: false);
        $photo->refresh();
        $photo->delete(); // only used to make the sizes; the ad gets its own rows

        return $photo->status === 'ready' ? ['disk' => $photo->disk, 'variants' => $photo->variants, 'width' => $photo->width, 'height' => $photo->height] : null;
    }

    // ---- reports + history -----------------------------------------------

    /**
     * @param  list<Ad>  $ads
     * @param  list<User>  $users
     */
    private function reports(array $ads, array $users, User $moderator): void
    {
        $live = array_values(array_filter($ads, fn (Ad $a) => $a->status === AdStatus::Live));
        $texts = ['scam' => 'He asked me to send money first.', 'wrong_category' => 'This is not in the right category.', 'sold' => 'Seller told me it is already sold.',
            'offensive' => 'Bad words in the description.', 'other' => 'Photos look copied from the internet.'];
        $made = 0;
        for ($try = 0; $made < self::REPORTS && $try < 200; $try++) {
            $ad = $live[array_rand($live)];
            $by = $users[array_rand($users)];
            if ($by->id === $ad->user_id || Report::where('ad_id', $ad->id)->where('user_id', $by->id)->exists()) {
                continue;
            }
            $reason = array_rand($texts);
            $at = CarbonImmutable::parse($ad->published_at)->addHours(mt_rand(2, 200))->min($this->now);
            $handled = $made % 3 === 2;
            $report = new Report(['reason' => $reason, 'details' => $texts[$reason]]);
            $report->forceFill([
                'ad_id' => $ad->id, 'user_id' => $by->id, 'is_demo' => true, 'created_at' => $at, 'updated_at' => $at,
                'status' => $handled ? 'dismissed' : 'waiting',
                'handled_by' => $handled ? $moderator->id : null, 'handled_at' => $handled ? $at->addHours(3)->min($this->now) : null,
                'staff_note' => $handled ? 'Checked with the seller, the ad is fine.' : null,
            ])->save();
            $made++;
        }
    }

    /** Admin activity log for the last months (approvals, rejections, bans). */
    /**
     * @param  list<Ad>  $ads
     * @param  list<User>  $users
     */
    private function history(array $ads, User $moderator, User $support, array $users): void
    {
        $rows = [];
        foreach ($ads as $ad) {
            if (! $ad->reviewed_at) {
                continue;
            }
            $rejected = $ad->status === AdStatus::Rejected;
            $rows[] = [
                'user_id' => $moderator->id, 'action' => $rejected ? 'ad.rejected' : 'ad.approved', 'subject_type' => 'ad', 'subject_id' => $ad->id,
                'summary' => ($rejected ? 'Rejected' : 'Approved').' ad "'.Str::limit($ad->title, 60).'"'.($rejected ? ': '.$ad->rejection_reason : ''),
                'details' => null, 'ip' => null, 'is_demo' => true, 'created_at' => $ad->reviewed_at,
            ];
        }
        foreach ($users as $user) {
            if ($user->banned_at) {
                $rows[] = ['user_id' => $support->id, 'action' => 'user.banned', 'subject_type' => 'user', 'subject_id' => $user->id,
                    'summary' => "Banned {$user->name}: {$user->ban_reason}", 'details' => null, 'ip' => null, 'is_demo' => true, 'created_at' => $user->banned_at];
            }
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            AdminActivity::insert($chunk);
        }
    }

    /**
     * Daily views and contact taps for the last 30 days (for "Ad statistics", "Popular" and "Popular now").
     * One ad in ten of those shown 9+ days is a hot one with 100+ views (every 10th, not by chance: the test of
     * "Popular" once failed when chance gave too few, PR 99). The ads' `views` totals match the daily rows.
     *
     * @param  list<Ad>  $ads
     */
    private function stats(array $ads): void
    {
        $rows = [];
        $longShown = 0;
        foreach ($ads as $ad) {
            if (! $ad->published_at) {
                continue;
            }
            $from = CarbonImmutable::parse($ad->published_at)->max($this->now->subDays(29))->startOfDay();
            $until = $ad->sold_at ? CarbonImmutable::parse($ad->sold_at) : ($ad->expires_at ? CarbonImmutable::parse($ad->expires_at)->min($this->now) : $this->now);
            // 9+ days × at least 12 views a day = 108+: always over the 100 of "Popular".
            $hot = $from->diffInDays($until) >= 8 && $longShown++ % 10 === 0;
            $total = 0;
            for ($day = $from; $day->lessThanOrEqualTo($until); $day = $day->addDay()) {
                $views = $hot ? mt_rand(12, 25) : mt_rand(0, 4);
                if ($views === 0) {
                    continue;
                }
                $total += $views;
                $rows[] = [
                    'ad_id' => $ad->id, 'day' => $day->setTimezone('Africa/Mogadishu')->toDateString(), 'views' => $views,
                    'phone' => mt_rand(0, intdiv($views, 3)), 'whatsapp' => mt_rand(0, intdiv($views, 4)), 'call' => mt_rand(0, intdiv($views, 6)),
                ];
            }
            if ($total > 0) {
                $ad->forceFill(['views' => $total])->saveQuietly();
            }
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('ad_stats')->insertOrIgnore($chunk);
        }
    }
}
