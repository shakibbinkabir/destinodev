<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'exchange_rate' => [
        // USD→JPY is sourced from MUFG Bank's published TT rates and applying
        // `rate = USD T.T.B. - offset` (client requirement; deviates from
        // PRD §6.4.4 — see App\Services\ExchangeRateService docblock).
        //
        // We fetch the JSON-ish data feed, NOT the kawase.html page: that page
        // renders every rate cell as "----" and only fills them in client-side
        // from this same feed (kawase_utf8.js). USD T.T.B. is keyed G001TTBZ.
        'mufg_url' => env('EXCHANGE_RATE_MUFG_URL', 'https://www.bk.mufg.jp/gdocs/kinri/kinri_data_utf8.js'),
        'ttb_offset' => (float) env('EXCHANGE_RATE_TTB_OFFSET', 4),
    ],

    'youtube' => [
        'channel_id' => env('YOUTUBE_CHANNEL_ID', 'UC9r_ugFs9RL4OkeEAwztQ7g'),
    ],

    'shipping_schedule' => [
        // RoRo vessel schedule directory (region → carrier → outbound SCHEDULE
        // / NEWS links). The page is a static HTML table maintained by a third
        // party; App\Services\ShippingScheduleService scrapes + caches it and
        // falls back to the last-known value on upstream failure.
        'source_url' => env('SHIPPING_SCHEDULE_URL', 'https://planetcars.jp/index.php/en/shipping-schedule-en/roro-vessel'),
    ],

    'one_price_stock' => [
        'base_url' => env('ONE_PRICE_STOCK_API_URL', 'https://jdmauction.live/oneprice/api'),
        'username' => env('ONE_PRICE_STOCK_API_USERNAME'),
        'key' => env('ONE_PRICE_STOCK_API_KEY'),
        // CSV of maker.company_id values to iterate during scheduled sync.
        // See database/data/oneprice/makers.json for the lookup (e.g. 9 = TOYOTA).
        'makers' => env('ONE_PRICE_STOCK_MAKERS'),
    ],

    // AUCNET shared-inventory feed. JSON snapshot over SFTP (disk
    // `aucnet_sftp` in config/filesystems.php); images fetched on demand
    // from the IP-restricted image host. See App\Services\AucnetStockService.
    'aucnet' => [
        // The .zip is ~10x smaller (39 MB vs 390 MB) and is read without extracting.
        'file' => env('AUCNET_SFTP_FILE', 'aucnet_data.json.zip'),
        'image_base_url' => env('AUCNET_IMAGE_BASE_URL'),
        // Destino's margin added to every AUCNET price; the result is the FOB
        // yen price shown on the site (client decision 2026-12-01).
        'price_markup_jpy' => (int) env('AUCNET_PRICE_MARKUP_JPY', 50000),
        // CSV of English maker names (TOYOTA,NISSAN,HONDA) and/or MAKER_CD codes
        // (spec "Notes" No.8). Empty = every maker (~74k cars in Nov 2026).
        'makers' => env('AUCNET_MAKERS'),
    ],

];
