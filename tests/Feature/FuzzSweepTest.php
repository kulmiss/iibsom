<?php

namespace Tests\Feature;

use App\Models\Ad;
use App\Models\AdPhoto;
use App\Models\Category;
use App\Models\User;
use App\Support\Features\FeatureManager;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Admin\AdminTestCase;

/**
 * Sends many broken requests to every route (guest, customer, staff) with every feature ON.
 * No request may cause a server error (500). Slow (about 10 minutes), so not in the normal run:
 * php artisan test --group=fuzz   (bug hunt 2026-12-02)
 */
#[Group('fuzz')]
class FuzzSweepTest extends AdminTestCase
{
    public function test_no_route_gives_a_server_error(): void
    {
        $features = app(FeatureManager::class);
        foreach (array_keys($features->all()) as $key) {
            $features->set($key, true);
        }
        $seller = User::factory()->create();
        $ad = Ad::factory()->for($seller)->create();
        AdPhoto::factory()->for($ad)->create();
        $other = User::factory()->create();
        $category = Category::whereNotNull('parent_id')->first();

        $valid = [
            'ad' => $ad->id, 'id' => $ad->id, 'user' => $seller->id, 'category' => $category->slug, 'locale' => 'so',
            'city' => 'mogadishu', 'slugId' => 'x-'.$ad->id, 'photo' => $ad->photos()->value('id'),
        ];
        $bad = ['0', '999999999', 'abc', "x'\"<>", str_repeat('a', 300), '-1', '1.5', '😀'];
        $bodies = [
            [],
            ['title' => str_repeat('😀', 500), 'price' => 'abc', 'email' => 'not-email', 'phone' => '+252'.str_repeat('9', 40), 'q' => str_repeat('x', 5000), 'page' => '-5', 'id' => ['a' => 'b']],
            ['title' => ['x'], 'price' => ['1'], 'description' => ['y'], 'category_id' => 'x', 'city_id' => '999999', 'fields' => 'notarray', 'photos' => 'x', 'reason' => ['a'], 'body' => ['a'], 'message' => ['a'], 'ids' => 'x', 'status' => 'x', 'role' => ['x'], 'enabled' => 'maybe', 'value' => ['a' => ['b' => 'c']], 'per_page' => '100000', 'sort' => '; drop table', 'from' => 'yesterday', 'to' => '2026-13-45'],
            ['price' => '-1', 'price' => '99999999999999999999', 'min_price' => 'x', 'max_price' => ['1'], 'lat' => 'x', 'lng' => '1e999', 'rating' => '99', 'stars' => '-3', 'code' => str_repeat('1', 100), 'password' => str_repeat('a', 2000), 'token' => ['x'], 'url' => 'javascript:alert(1)', 'redirect' => 'https://evil.example', 'next' => '//evil.example'],
        ];
        $queries = ['', '?page=-1', '?page=abc', '?q[]=x', '?sort=;drop', '?min_price=abc&max_price[]=1', '?per_page=999999', '?city=999999&area[]=x', '?condition[]=x&posted=x', '?q='.str_repeat('a', 3000), '?cursor=xyz', '?from=2026-99-99&to=x'];

        // Every parameter name the code reads, sent as an array (a common cause of "Array to string conversion").
        $allArrays = array_fill_keys(['after', 'area', 'brand', 'category', 'channels', 'city', 'city_id', 'condition', 'digest_day', 'digest_email', 'e', 'email', 'enabled', 'error', 'fields', 'filter', 'in', 'lang', 'like', 'max', 'min', 'mine', 'offer', 'on', 'page', 'per_page', 'phone', 'photos', 'placement', 'posted', 'price_negotiable', 'q', 'quick', 'say', 'search', 'show', 'shown', 'stars', 'status', 'sum', 't', 'tab', 'verified', 'website', 'write', 'id', 'token', 'title', 'description', 'name', 'price', 'code', 'reason', 'body', 'message', 'password', 'sort', 'cursor', 'from', 'to', 'type', 'kind', 'role'], ['x' => ['y']]);
        $queries[] = '?'.http_build_query($allArrays);
        $bodies[] = $allArrays;
        $queries[] = '?'.http_build_query(array_fill_keys(array_keys($allArrays), '😀'.str_repeat('é', 400)));

        $who = [
            'guest' => null,
            'seller' => $seller,
            'other' => $other,
            'staff' => 'staff',
        ];
        $errors = [];
        $routes = collect(Route::getRoutes()->getRoutes())->reject(fn ($r) => str_starts_with($r->uri(), '_') || str_contains($r->uri(), 'telescope') || str_starts_with($r->uri(), 'up'));
        $this->withoutMiddleware([ValidateCsrfToken::class, ThrottleRequests::class, ThrottleRequestsWithRedis::class]);

        foreach ($who as $label => $user) {
            foreach ($routes as $route) {
                $params = $route->parameterNames();
                $uris = [];
                $fill = fn ($pick) => preg_replace_callback('/\{(\w+)\??\}/', fn ($m) => (string) $pick($m[1]), $route->uri());
                $uris[] = $fill(fn ($p) => $valid[$p] ?? '1');
                if ($params) {
                    foreach ($bad as $b) {
                        $uris[] = $fill(fn ($p) => rawurlencode($b));
                    }
                }
                foreach (array_values(array_unique($uris)) as $n => $uri) {
                    foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                        $sets = $method === 'GET' ? array_map(fn ($q) => [$q, []], $queries) : array_map(fn ($b) => ['', $b], $bodies);
                        if ($n > 0) {
                            $sets = [$sets[0], $sets[1]]; // broken ids: fewer bodies
                        }
                        foreach ($sets as [$q, $body]) {
                            $this->app['auth']->forgetGuards();
                            $this->flushSession();
                            if ($user === 'staff') {
                                $this->asStaff();
                            } elseif ($user) {
                                $this->actingAs($user);
                            }
                            $res = $this->call($method, '/'.ltrim($uri, '/').$q, $body, [], [], ['HTTP_ACCEPT' => str_contains($uri, 'api/') || str_contains($uri, 'admin/api') ? 'application/json' : 'text/html']);
                            if ($res->getStatusCode() >= 500) {
                                $e = $res->exception;
                                $key = $method.' '.$route->uri().' | '.($e ? class_basename($e).': '.mb_substr($e->getMessage(), 0, 160).' @ '.basename($e->getFile()).':'.$e->getLine() : $res->getStatusCode());
                                $errors[$key] ??= "{$label} {$method} /".mb_substr($uri.$q, 0, 100).' '.mb_substr(json_encode($body), 0, 80);
                            }
                        }
                    }
                }
            }
        }

        file_put_contents(storage_path('logs/fuzz-errors.txt'), implode("\n", array_map(fn ($k, $v) => "$k\n    $v", array_keys($errors), $errors)));
        $this->assertSame([], array_keys($errors));
    }
}
