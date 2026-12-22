<?php

namespace App\Support;

use App\Models\Category;
use App\Models\City;
use App\Support\Cache\PageCache;
use Illuminate\Contracts\Cache\Repository as Cache;

/**
 * Fast, cached lists for public pages: live categories (with sub categories)
 * and live cities. Stored as plain arrays so they are cheap to cache.
 * The cache is cleared whenever a category/city/region/area changes.
 *
 * @phpstan-type CategoryRow array{id: int, slug: string, icon: string, name: array<string, string>, ads_count: int, popular: bool}
 * @phpstan-type MainCategoryRow array{id: int, slug: string, icon: string, name: array<string, string>, ads_count: int, popular: bool, children: list<CategoryRow>}
 * @phpstan-type CityRow array{id: int, slug: string, name: array<string, string>, popular: bool, ads_count: int, region_id: int, region: array<string, string>}
 */
class Catalog
{
    public const CATEGORIES_KEY = 'iibsom.catalog.categories.v1';

    public const CITIES_KEY = 'iibsom.catalog.cities.v2';

    public const HIDDEN_KEY = 'iibsom.catalog.hidden-categories.v1';

    public function __construct(private readonly Cache $cache) {}

    /** @return list<MainCategoryRow> */
    public function categories(): array
    {
        return $this->cache->remember(self::CATEGORIES_KEY, config('iibsom.cache_ttl'), function () {
            $mains = Category::query()
                ->topLevel()->enabled()->orderBy('sort')
                ->with(['children' => fn ($q) => $q->enabled()->orderBy('sort')])
                ->get()->all();

            return array_map(fn (Category $c) => $this->categoryRow($c) + [
                'children' => array_map(fn (Category $child) => $this->categoryRow($child), array_values($c->children->all())),
            ], array_values($mains));
        });
    }

    /**
     * Sub categories marked "popular" (for the home page tiles).
     *
     * @return list<array<string, mixed>>
     */
    public function popularCategories(int $limit = 8): array
    {
        return array_values(collect($this->categories())
            ->flatMap(fn (array $parent) => collect($parent['children'])->map(fn ($c) => $c + ['parent_slug' => $parent['slug']]))
            ->where('popular', true)
            ->take($limit)
            ->all());
    }

    /**
     * Sub categories to show in lists (home panel, category page). With the switch
     * "catalog.hide_empty" ON, those with no live ads are left out (posting still offers all).
     *
     * @param  MainCategoryRow  $main
     * @return list<CategoryRow>
     */
    public function visibleChildren(array $main): array
    {
        $children = $main['children'];

        return feature('catalog.hide_empty') ? array_values(array_filter($children, fn (array $c) => $c['ads_count'] > 0)) : $children;
    }

    /**
     * Categories that are switched OFF (or whose main category is OFF). Their ads are left out of every public
     * list (bug hunt 2026-12-22: they stayed in search, on home and in the sitemap but opened a 404).
     * Usually empty, so the lists get no extra condition.
     *
     * @return list<int>
     */
    public function hiddenCategoryIds(): array
    {
        return $this->cache->remember(self::HIDDEN_KEY, config('iibsom.cache_ttl'), function () {
            $live = [];
            foreach ($this->categories() as $main) {
                $live[$main['id']] = true;
                foreach ($main['children'] as $child) {
                    $live[$child['id']] = true;
                }
            }

            return array_values(array_map('intval', Category::query()->pluck('id')->reject(fn ($id) => isset($live[$id]))->all()));
        });
    }

    /** @return list<CityRow> */
    public function cities(): array
    {
        return $this->cache->remember(self::CITIES_KEY, config('iibsom.cache_ttl'), function () {
            return array_map(fn (City $c) => [
                'id' => $c->id,
                'slug' => $c->slug,
                'name' => $c->name,
                'popular' => $c->popular,
                'ads_count' => $c->ads_count,
                'region_id' => $c->region_id,
                'region' => $c->region->name,
            ], array_values(City::query()->enabled()->with('region:id,name')->orderBy('sort')->get(['id', 'slug', 'name', 'popular', 'ads_count', 'region_id'])->all()));
        });
    }

    /**
     * Forget the kept lists. $everywhere = false when only the live-ad counts changed (an ad went live or away):
     * then only pages that list ads are refreshed, with the ad-change wait (PR 90).
     */
    public function flush(bool $everywhere = true): void
    {
        $this->cache->forget(self::CATEGORIES_KEY);
        $this->cache->forget(self::CITIES_KEY);
        $this->cache->forget(self::HIDDEN_KEY);
        $everywhere ? PageCache::bump() : PageCache::listsChanged();
    }

    /** @return CategoryRow */
    private function categoryRow(Category $c): array
    {
        return [
            'id' => $c->id,
            'slug' => $c->slug,
            'icon' => $c->icon,
            'name' => $c->name,
            'ads_count' => $c->ads_count,
            'popular' => $c->popular,
        ];
    }
}
