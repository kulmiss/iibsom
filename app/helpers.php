<?php

use App\Support\Auth\SignIn;
use App\Support\Features\FeatureManager;
use App\Support\Settings\SettingsManager;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\HtmlString;

if (! function_exists('feature')) {
    /** Is this feature switch ON? */
    function feature(string $key): bool
    {
        return app(FeatureManager::class)->enabled($key);
    }
}

if (! function_exists('sign_in_open')) {
    /** Is there any way to sign in right now (email, Google with keys, or test sign-in)? PR 105. */
    function sign_in_open(): bool
    {
        return SignIn::open();
    }
}

if (! function_exists('setting')) {
    /** Read a Super Admin setting (falls back to the default in config/iibsom.php). */
    function setting(string $key, mixed $fallback = null): mixed
    {
        return app(SettingsManager::class)->get($key, $fallback);
    }
}

if (! function_exists('lroute')) {
    /** Link to a public page in the current language (adds /so/ when needed). */
    /** @param  array<string, mixed>  $parameters */
    function lroute(string $name, array $parameters = [], bool $absolute = true): string
    {
        $locale = app()->getLocale();

        if ($locale === config('iibsom.default_locale')) {
            return route($name, $parameters, $absolute);
        }

        return route('loc.'.$name, ['locale' => $locale] + $parameters, $absolute);
    }
}

if (! function_exists('translated')) {
    /** Pick the current language from {"en": "...", "so": "..."}; fall back to English. */
    /** @param  array<string, string>|string|null  $value */
    function translated(array|string|null $value): string
    {
        if (! is_array($value)) {
            return (string) $value;
        }

        return (string) ($value[app()->getLocale()] ?? $value[config('iibsom.default_locale')] ?? reset($value) ?: '');
    }
}

if (! function_exists('icon')) {
    /** Inline SVG icon from resources/svg/icons (Lucide). Decorative: aria-hidden. */
    function icon(string $name, string $class = 'size-5'): HtmlString
    {
        static $cache = [];

        $svg = $cache[$name] ??= (function () use ($name) {
            $path = resource_path("svg/icons/{$name}.svg");
            $raw = file_get_contents(is_file($path) ? $path : resource_path('svg/icons/tag.svg'));
            if ($raw === false) {
                return ''; // unreadable icon file: show nothing rather than break the page
            }

            // Drop the licence comment and the size/class attributes; we set our own.
            $raw = preg_replace('/<!--.*?-->\s*/s', '', $raw) ?? '';
            // Only on the <svg> tag itself: inner shapes (<rect width=...>) must keep theirs.
            $raw = preg_replace_callback('/<svg\b[^>]*>/', fn (array $m) => preg_replace('/\s(class|width|height)="[^"]*"/', '', $m[0]) ?? $m[0], $raw, 1) ?? '';

            return preg_replace('/\s+/', ' ', trim($raw)) ?? '';
        })();

        return new HtmlString(
            str_replace('<svg ', '<svg class="'.e($class).'" aria-hidden="true" focusable="false" ', $svg)
        );
    }
}

if (! function_exists('icon_url')) {
    /**
     * The address of an icon file in /build (unique name, kept a year by browsers), for CSS (PR 98).
     * Null when the icon is not in the build (the page then shows the first letter instead).
     */
    function icon_url(string $name): ?string
    {
        if (! preg_match('/^[a-z0-9-]+$/', $name) || ! is_file(resource_path("svg/icons/{$name}.svg"))) {
            return null;
        }
        try {
            $url = Vite::asset("resources/svg/icons/{$name}.svg");
        } catch (Throwable) {
            return null;
        }

        $base = rtrim(url('/'), '/');

        return $url === '' ? null : (str_starts_with($url, $base.'/') ? substr($url, strlen($base)) : $url);
    }
}

if (! function_exists('mdate')) {
    /**
     * A date as people in Somalia see it (Africa/Mogadishu, UTC+3), in the current language.
     * Dates are kept in UTC; showing them in UTC can give the wrong day late at night.
     */
    function mdate(?DateTimeInterface $date, string $format = 'j M Y'): string
    {
        return $date === null ? '' : Carbon\Carbon::instance($date)->timezone('Africa/Mogadishu')->translatedFormat($format);
    }
}

if (! function_exists('scalar_input')) {
    /**
     * A request value as text. A value sent as a list (?q[]=x) becomes the default instead of crashing
     * with "Array to string conversion" (bug hunt, 2026-12-02).
     */
    function scalar_input(mixed $value, string $default = ''): string
    {
        return is_scalar($value) ? (string) $value : $default;
    }
}
