<?php

namespace Tests\Feature;

use App\Models\Ad;
use App\Models\AdminActivity;
use App\Models\Category;
use App\Models\Payment;
use App\Models\Report;
use App\Models\User;
use App\Support\Demo\DemoData;
use App\Support\Features\FeatureManager;
use App\Support\Money\Boosts;
use App\Support\Money\Ledger;
use App\Support\Safety\SpamGuard;
use App\Support\Search\AdFilters;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class DemoDataTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function seedDemo(): DemoSeeder
    {
        $seeder = $this->app->make(DemoSeeder::class);
        $seeder->withPhotos = false;
        $seeder->setContainer($this->app)->__invoke();

        return $seeder;
    }

    public function test_refuses_to_run_in_production(): void
    {
        $this->app['env'] = 'production';

        $this->artisan('iib:demo-reset', ['--force' => true])->assertFailed();

        $this->expectException(RuntimeException::class);
        $this->seedDemo();
    }

    public function test_makes_a_full_realistic_set(): void
    {
        $seeder = $this->seedDemo();

        $this->assertSame(DemoSeeder::ADS, Ad::where('is_demo', true)->count());
        $this->assertGreaterThanOrEqual(60, User::where('is_demo', true)->where('role', User::CUSTOMER)->count());
        $this->assertGreaterThanOrEqual(15, Report::where('is_demo', true)->count());
        $this->assertSame(0, Ad::where('is_demo', false)->count());

        // All live and shown (owner, 2026-11-21), history of 3+ months.
        $this->assertSame(DemoSeeder::ADS, Ad::live()->where('is_demo', true)->count());
        $this->assertSame(0, Ad::whereHas('user', fn ($q) => $q->whereNotNull('banned_at'))->count()); // a banned seller has no live ads
        $this->assertSame(0, Ad::whereNull('approved_snapshot')->count());
        // Titles are medium size, not very short (owner, 2026-11-21), and fit the 80-letter limit.
        foreach (Ad::pluck('title') as $title) {
            $this->assertGreaterThanOrEqual(DemoSeeder::MEDIUM_TITLE, mb_strlen($title), $title);
            $this->assertLessThanOrEqual(80, mb_strlen($title), $title);
        }
        // Every sub category has 3+ ads, so no category page is empty.
        $perCategory = Ad::query()->selectRaw('category_id, count(*) as n')->groupBy('category_id')->pluck('n', 'category_id');
        $few = Category::whereNotNull('parent_id')->get()->filter(fn ($c) => ($perCategory[$c->id] ?? 0) < DemoSeeder::PER_CATEGORY);
        $this->assertSame([], $few->pluck('slug')->values()->all());
        $this->assertTrue(Ad::min('created_at') < now()->subDays(90));
        $this->assertGreaterThan(200, AdminActivity::where('is_demo', true)->count());

        // Staff with 2FA ready.
        $mod = User::where('email', 'demo-moderator@demo.iibsom.test')->first();
        $this->assertSame('moderator', $mod->role);
        $this->assertNotNull($mod->two_factor_confirmed_at);
        $this->assertArrayHasKey('support', $seeder->staffLogins);

        // Brands follow the title (iPhone = Apple, never a random brand).
        foreach (Ad::whereHas('category', fn ($q) => $q->where('slug', 'mobile-phones'))->get() as $phone) {
            if (str_contains($phone->title, 'iPhone')) {
                $this->assertSame('apple', $phone->fields['brand'] ?? null, $phone->title);
            }
            if (str_contains($phone->title, 'Samsung')) {
                $this->assertSame('samsung', $phone->fields['brand'] ?? null, $phone->title);
            }
        }

        // Field values make sense.
        $car = Ad::whereHas('category', fn ($q) => $q->where('slug', 'cars'))->first();
        $this->assertArrayHasKey('brand', $car->fields);
        $this->assertArrayHasKey('year', $car->fields);

        // Views for "Ad statistics", "Popular" and "Popular now" (PR 64): totals match the daily rows.
        $this->assertGreaterThanOrEqual(10, Ad::where('views', '>=', config('iibsom.popular_views'))->count());
        $this->assertSame((int) DB::table('ad_stats')->sum('views'), (int) Ad::sum('views'));
        $this->assertSame(0, (int) DB::table('ad_stats')->join('ads', 'ads.id', '=', 'ad_stats.ad_id')->whereNull('ads.published_at')->count());
        $this->assertSame(0, (int) DB::table('ad_stats')->where('day', '<', now('Africa/Mogadishu')->subDays(30)->toDateString())->count());

        // No demo ad may look like a drug ad (PR 72).
        foreach (Ad::all(['id', 'title', 'description']) as $ad) {
            $this->assertNull(SpamGuard::drugWord($ad->title.' '.$ad->description), "demo ad #{$ad->id} matches the drug list");
        }

        $this->assertTrue(feature('site.demo_data'));
    }

    /** Demo site (go-live prep 2026-12-02): every demo seller shows the number from DEMO_PHONE; without it, made-up numbers. */
    public function test_demo_sellers_use_the_demo_phone_when_set(): void
    {
        config(['iibsom.demo_phone' => '+251 911 000 000']);
        $this->seedDemo();
        $phones = User::where('is_demo', true)->where('role', User::CUSTOMER)->pluck('phone')->unique()->values()->all();
        $this->assertSame(['+251911000000'], $phones);

        $ad = Ad::live()->where('is_demo', true)->first();
        $this->getJson('/ads/'.$ad->id.'/contact')->assertOk()
            ->assertJsonPath('display', '+251911000000')->assertJsonPath('call', 'tel:+251911000000');

        config(['iibsom.demo_phone' => 'not a number']);
        $this->assertNull(DemoSeeder::demoPhone());
    }

    /** Bug hunt 2026-12-02: demo ads were made without their fast-filter rows, so "Cars → Toyota" found nothing. */
    public function test_detail_filters_find_demo_ads(): void
    {
        $this->seedDemo();

        $withFields = Ad::where('is_demo', true)->whereNotNull('fields')->get()->filter(fn (Ad $ad) => AdFilters::rows($ad->id, $ad->fields) !== []);
        $this->assertNotEmpty($withFields);
        $this->assertSame($withFields->count(), DB::table('ad_filters')->distinct()->count('ad_id'));

        $toyota = Ad::live()->where('is_demo', true)->where('fields->brand', 'toyota')->with('category')->first();
        $this->assertNotNull($toyota);
        $count = Ad::live()->where('category_id', $toyota->category_id)->where('fields->brand', 'toyota')->count();
        $this->get('/'.$toyota->category->slug.'?'.http_build_query(['f' => ['brand' => 'toyota']]))
            ->assertOk()->assertSee($count.' result', false)->assertDontSee('No results for', false);
    }

    public function test_demo_ads_show_only_when_the_switch_is_on(): void
    {
        $this->seedDemo();
        $ad = Ad::live()->first();

        $this->get($ad->url())->assertOk();
        $this->get('/search')->assertDontSee('No ads match');

        app(FeatureManager::class)->set('site.demo_data', false);
        $this->get($ad->url())->assertNotFound();
        $this->get('/search')->assertSee('No ads match');
    }

    public function test_reset_twice_gives_the_same_amount_and_delete_keeps_real_data(): void
    {
        $real = Ad::factory()->live()->create();
        $realUser = $real->user;

        $this->artisan('iib:demo-reset', ['--force' => true, '--no-photos' => true])->assertSuccessful();
        $first = DemoData::counts();
        $this->artisan('iib:demo-reset', ['--force' => true, '--no-photos' => true])->assertSuccessful();
        $this->assertSame($first, DemoData::counts());

        DemoData::deleteAll();
        $this->assertSame(['ads' => 0, 'users' => 0, 'reports' => 0], DemoData::counts());
        $this->assertSame(0, AdminActivity::where('is_demo', true)->count());
        $this->assertNotNull($real->fresh());
        $this->assertNotNull($realUser->fresh());
    }

    /** Bug found in PR 50: "Delete all demo data" crashed when a demo user had made a (test) boost payment. */
    public function test_delete_all_works_when_demo_users_made_test_payments(): void
    {
        $this->seed();
        $demoUser = User::factory()->completed()->create(['is_demo' => true]);
        $realUser = User::factory()->completed()->create();
        $staff = User::factory()->create(['role' => 'super_admin']);
        $ad = Ad::factory()->live()->create(['user_id' => $demoUser->id, 'is_demo' => true]);
        $realAd = Ad::factory()->live()->create(['user_id' => $realUser->id]);

        $pay = function (User $user, Ad $ad, string $ref): Payment {
            $p = new Payment(['ad_id' => $ad->id, 'purpose' => 'boost', 'package' => 'top', 'method' => 'evc_plus', 'amount_cents' => 300, 'currency' => 'USD', 'reference' => $ref, 'is_test' => true]);
            $p->forceFill(['user_id' => $user->id, 'status' => 'pending'])->save();

            return $p;
        };
        Boosts::approve($pay($demoUser, $ad, 'DEMO1'), $staff->id);
        Boosts::approve($pay($realUser, $realAd, 'REAL1'), $staff->id);

        DemoData::deleteAll();

        $this->assertFalse(User::whereKey($demoUser->id)->exists());
        $this->assertSame(['REAL1'], Payment::pluck('reference')->all(), 'Only the demo test payment goes.');
        $this->assertSame([], Ledger::unbalanced(), 'The money books still balance.');
        $this->assertSame(2, DB::table('ledger_entries')->count(), 'The real payment keeps its 2 ledger lines.');
    }
}
