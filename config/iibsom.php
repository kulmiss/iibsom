<?php

return [

    /*
    | Where the site runs: "vps" or "shared".
    | Shared hosting mode: no Redis, no always-running worker. Cron runs the
    | scheduler every minute, and the scheduler also works the queue.
    */
    'hosting' => env('HOSTING_MODE', env('IIBSOM_HOSTING', 'vps')) === 'shared' ? 'shared' : 'vps',

    // Search: MySQL FULLTEXT for words of 3+ letters (off = LIKE only; tests use LIKE
    // because FULLTEXT can't see rows inside a test transaction).
    'search_fulltext' => (bool) env('SEARCH_FULLTEXT', true),

    // Where finished ad photos go: "public" (your PC) or "r2" (live site).
    'photos_disk' => env('PHOTOS_DISK', 'public'),

    // Photo sizes made in the background (longest side, px).
    'photo_sizes' => ['thumb' => 400, 'medium' => 900, 'large' => 1600],

    // How long feature switches and settings are cached (seconds).
    'cache_ttl' => (int) env('IIBSOM_CACHE_TTL', 3600),

    // The scheduler writes a heartbeat; older than this = "not running".
    'heartbeat_max_age' => 180,

    /*
    | Languages the site knows. The default language has no URL prefix;
    | others use /{code}/... Which ones are ON is a setting (languages.enabled).
    | Add a language: add it here + create lang/{code}/ files.
    */
    'default_locale' => 'en',
    'locales' => [
        'en' => ['name' => 'English', 'native' => 'English', 'dir' => 'ltr'],
        'so' => ['name' => 'Somali', 'native' => 'Soomaali', 'dir' => 'ltr'],
    ],

    // "Popular" label on ad cards (switches "ads.card_badges" + "ad_stats"): at least this many views.
    'popular_views' => 100,

    // Page cache (PR 90): after an ad changes, pages that list ads are refreshed at most once per this many seconds
    // (the ad's own page at once). 0 = at once every time (tests).
    'page_cache_list_delay' => (int) env('PAGE_CACHE_LIST_DELAY', 30),

    // Default values for settings the Super Admin can change.
    'settings' => [
        'languages.enabled' => ['en'],
        'admin.brand_color' => '#1f6fd1',
        // The website's main colour (PR 88, Admin → Settings → Appearance); = brand-700 in resources/css/app.css.
        'site.brand_color' => '#1d6bca',
        'ads.expiry_days' => 60,
        'ads.max_per_day' => 5,
        'ads.max_photos' => 8,
        // Auto-hide (PR 89): an ad is hidden for a staff check after reports from this many different signed-in people.
        'reports.auto_hide_at' => 3,
        // Watchdog (PR 94): the owner's choices (defaults in config/watchdog.php) and the Telegram bot token (kept encrypted).
        'watchdog' => [],
        'watchdog.telegram_token' => '',
        'currency' => 'USD',
        'phone.country_codes' => ['+252'],
        // One word or phrase per line. Matched as whole words, any case. Admin → Settings → General.
        'safety.bad_words' => ['fuck', 'shit', 'bitch', 'porn', 'escort', 'sex service', 'western union only', 'send money first'],
        // Drugs are not allowed (switch "safety.no_drugs", Settings → General). English, Somali and common spellings.
        // NOT here on purpose: "qaad", "jaad" and "jaadka" (Somali also for "take" and "kind/type"), "chat", "crack", "hash",
        // "grinder" and "drugs": normal words in normal ads. Their drug meanings are covered by the forms below.
        'safety.drug_words' => [
            'khat', 'qat', 'miraa', 'mirraa', 'catha edulis', 'qaadka', 'qaadkii',
            'qaad cusub', 'qaad fresh', 'jaad fresh',
            'cannabis', 'marijuana', 'marihuana', 'weed', 'ganja', 'hashish', 'hash oil', 'thc', 'xashiish', 'xashiishad',
            'heroin', 'cocaine', 'crack cocaine', 'meth', 'methamphetamine', 'crystal meth', 'amphetamine',
            'ecstasy pills', 'mdma', 'lsd', 'opium', 'ketamine', 'rohypnol',
            'tramadol', 'tramadool', 'codeine', 'diazepam', 'valium', 'xanax', 'alprazolam', 'pethidine', 'morphine', 'pregabalin',
            'daroogo', 'maandooriye', 'mukhaadaraad', 'narcotics',
            'bong', 'rolling papers', 'drug pipe', 'weed pipe',
        ],
        'ads.renew_days_before' => 7, // "Renew" shows this many days before an ad ends
        'reports.weekly_emails' => [], // Admin → Settings → General → Weekly summary
        'reports.weekly_last_sent' => '', // e.g. "2026-W46" (set by the command)
        // Verified badge (PR 107): individuals are always free. Businesses (sellers with a shop) pay this, in USD;
        // 0 = free for them too (the owner's choice for launch). No payment is taken on the site for it yet.
        'verification.business_price' => 0,
        'payments.test_mode' => true, // TEST MODE: nobody should send real money; test payments stay out of the real books
        'payments.numbers' => ['evc_plus' => '', 'zaad' => '', 'sahal' => '', 'edahab' => ''], // merchant numbers buyers pay to
        'setup.completed_at' => '', // first-time setup wizard: '' = not done yet
        // The iibsom WhatsApp number sellers send their "confirm my number" code to (PR 108). Empty = no WhatsApp button.
        'contact.confirm_whatsapp' => '',
        'site.support_email' => '', // shown on the Help page ("Still need help?") and as "Contact us" in the footer; empty = hidden
        // Footer (switch "site.new_footer"): social pages (empty = hidden) and which links are ON.
        'footer.social' => ['facebook' => '', 'instagram' => '', 'tiktok' => '', 'youtube' => '', 'telegram' => '', 'whatsapp' => ''],
        'footer.links' => ['about', 'terms', 'privacy', 'cookies', 'copyright', 'contact', 'safety', 'help', 'popular'],
        // Diaspora prices (switch "diaspora"): how much 1 US dollar is in each money. 0 = not shown.
        'diaspora.rates' => ['EUR' => 0, 'GBP' => 0, 'SEK' => 0, 'NOK' => 0, 'CAD' => 0, 'AUD' => 0, 'AED' => 0, 'KES' => 0],
        'diaspora.rates_date' => '', // the day the rates were last changed (shown as "rate of ...")
    ],

    // Money shown to buyers abroad, picked from the phone's time zone (nothing is stored).
    'diaspora_currencies' => [
        'EUR' => 'Euro', 'GBP' => 'British pound', 'SEK' => 'Swedish krona', 'NOK' => 'Norwegian krone',
        'CAD' => 'Canadian dollar', 'AUD' => 'Australian dollar', 'AED' => 'UAE dirham', 'KES' => 'Kenyan shilling',
    ],

    // Demo site only (go-live prep 2026-12-02): every demo seller shows this number, e.g. the owner's own.
    // Set it in the demo server's .env, never in code (the repo is public). Empty = made-up numbers (local).
    'demo_phone' => env('DEMO_PHONE'),

];
