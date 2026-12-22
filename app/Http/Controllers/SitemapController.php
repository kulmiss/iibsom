<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\City;
use App\Models\Shop;
use App\Search\DatabaseAdSearch;
use App\Support\Catalog;
use App\Support\Help\HelpCentre;
use App\Support\Seo\Landing;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/** sitemap.xml (cached 1 hour) and robots.txt. Switched-off things are never listed. */
class SitemapController extends Controller
{
    public function sitemap(Catalog $catalog): Response
    {
        $xml = Cache::remember('iibsom.sitemap.'.(feature('site.demo_data') ? 'demo' : 'real'), 3600, function () use ($catalog) {
            $urls = [['loc' => url('/'), 'changefreq' => 'hourly']];
            foreach (['about', 'safety', 'terms', 'privacy'] as $page) {
                $urls[] = ['loc' => url('/'.$page), 'changefreq' => 'monthly'];
            }
            if (feature('shops')) {
                foreach (Shop::active()->orderBy('id')->limit(5000)->get(['slug', 'updated_at']) as $shop) {
                    $urls[] = ['loc' => route('shop.show', ['shop' => $shop->slug]), 'lastmod' => $shop->updated_at?->toAtomString(), 'changefreq' => 'daily'];
                }
            }
            if (feature('help.centre')) {
                $urls[] = ['loc' => route('help'), 'changefreq' => 'monthly'];
                foreach (HelpCentre::articles((string) config('iibsom.default_locale')) as $article) {
                    $urls[] = ['loc' => route('help.show', ['article' => $article['slug']]), 'changefreq' => 'monthly'];
                }
            }
            foreach ($catalog->categories() as $main) {
                $urls[] = ['loc' => url('/'.$main['slug']), 'changefreq' => 'hourly'];
                foreach ($main['children'] as $sub) {
                    $urls[] = ['loc' => url('/'.$sub['slug']), 'changefreq' => 'hourly'];
                }
            }
            // Landing pages that have at least one live ad: category + city, and brand + category + city.
            $landing = [];
            $brands = [];
            // Plain rows, read one by one (bug hunt 2026-12-02): a model per ad needed ~200 MB with 100k ads.
            $categories = Category::query()->with('parent:id,enabled')->get(['id', 'slug', 'parent_id', 'enabled'])->keyBy('id');
            $cities = City::query()->pluck('slug', 'id');
            // Lists exist only for cities that are ON (an ad in a city switched OFF keeps its own page; bug hunt 2026-12-22).
            $liveCities = array_flip(array_column($catalog->cities(), 'id'));
            DatabaseAdSearch::publicQuery()->toBase()
                ->latest('ads.published_at')->limit(45000)
                ->select(['ads.id', 'ads.slug', 'ads.category_id', 'ads.city_id', 'ads.fields', 'ads.updated_at'])
                ->cursor()
                ->each(function (object $ad) use (&$urls, &$landing, &$brands, $categories, $cities, $liveCities) {
                    $category = $categories->get($ad->category_id);
                    $city = $cities->get($ad->city_id);
                    if ($category === null || $city === null || ! $category->isLive()) {
                        return;
                    }
                    $urls[] = ['loc' => url("/{$category->slug}/{$city}/{$ad->slug}-{$ad->id}"), 'lastmod' => $ad->updated_at !== null ? Carbon::parse($ad->updated_at)->toAtomString() : null];
                    if (! isset($liveCities[$ad->city_id])) {
                        return;
                    }
                    $landing["/{$category->slug}/{$city}"] = true;
                    $fields = is_string($ad->fields) ? json_decode($ad->fields, true) : null;
                    $brand = is_array($fields) ? ($fields['brand'] ?? null) : null;
                    if (is_string($brand) && feature('seo.landing_pages')) {
                        $brands[$ad->category_id] ??= Landing::brands($category);
                        if (isset($brands[$ad->category_id][$brand])) {
                            $landing["/{$category->slug}/{$city}/{$brand}"] = true;
                        }
                    }
                });
            foreach (array_keys($landing) as $path) {
                $urls[] = ['loc' => url($path), 'changefreq' => 'daily'];
            }

            $body = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
            foreach ($urls as $u) {
                $body .= '<url><loc>'.e($u['loc']).'</loc>'.(isset($u['lastmod']) ? '<lastmod>'.$u['lastmod'].'</lastmod>' : '').(isset($u['changefreq']) ? '<changefreq>'.$u['changefreq'].'</changefreq>' : '').'</url>';
            }

            return $body.'</urlset>';
        });

        return response($xml)->header('Content-Type', 'application/xml');
    }

    public function robots(): Response
    {
        $lines = app()->environment('production')
            ? ['User-agent: *', 'Disallow: /admin', 'Disallow: /post', 'Disallow: /account', 'Disallow: /welcome', 'Disallow: /search', 'Sitemap: '.url('/sitemap.xml')]
            : ['User-agent: *', 'Disallow: /']; // never index test sites

        return response(implode("\n", $lines)."\n")->header('Content-Type', 'text/plain');
    }
}
