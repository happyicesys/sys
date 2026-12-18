<?php

use Illuminate\Support\Facades\Facade;

return [

    /*
    |--------------------------------------------------------------------------
    | Application Name
    |--------------------------------------------------------------------------
    |
    | This value is the name of your application. This value is used when the
    | framework needs to place the application's name in a notification or
    | any other location as required by the application or its packages.
    |
    */

    'name' => env('APP_NAME', 'Laravel'),

    /*
    |--------------------------------------------------------------------------
    | Application Environment
    |--------------------------------------------------------------------------
    |
    | This value determines the "environment" your application is currently
    | running in. This may determine how you prefer to configure various
    | services the application utilizes. Set this in your ".env" file.
    |
    */

    'env' => env('APP_ENV', 'production'),

    /*
    |--------------------------------------------------------------------------
    | Application Debug Mode
    |--------------------------------------------------------------------------
    |
    | When your application is in debug mode, detailed error messages with
    | stack traces will be shown on every error that occurs within your
    | application. If disabled, a simple generic error page is shown.
    |
    */

    'debug' => (bool) env('APP_DEBUG', false),

    /*
    |--------------------------------------------------------------------------
    | Application URL
    |--------------------------------------------------------------------------
    |
    | This URL is used by the console to properly generate URLs when using
    | the Artisan command line tool. You should set this to the root of
    | your application so that it is used when running Artisan tasks.
    |
    */

    'url' => env('APP_URL', 'http://localhost'),

    // Null when this deployment has no legacy CMS (e.g. LSH): every consumer
    // guards on falsy, and the warehouse pages then treat the self-system
    // ledger as the only truth. The old 'http://localhost' default made an
    // absent CMS_URL look like a configured CMS.
    'cms_url' => env('CMS_URL'),

    // Shared key for Product → Edit "Create in CMS" (sent as X-Sys-Api-Key; CMS reads it as SYS_ITEM_CREATE_KEY).
    // Unset = the button is hidden; CMS refuses every create while its own copy is unset too.
    'cms_item_create_key' => env('CMS_ITEM_CREATE_KEY'),

    // Read through config, never env() in app code: env() returns null once config is cached
    // (SG 2026-11-22: a config:cache blanked the logo, CMS link and map provider).
    'logo_url' => env('APP_LOGO_URL'),
    'small_logo_url' => env('APP_SMALL_LOGO_URL'),
    'map_provider' => env('MAP_PROVIDER'),
    'vend_init_binded' => env('VEND_INIT_BINDED'),

    // Public base URL of CMS file storage (DigitalOcean Spaces), used to turn
    // a CMS file_person `path` (e.g. /person_asset/file/x.pdf) into a fetchable
    // URL when backfilling Customer "Attachment(s)". e.g.
    // https://<bucket>.<region>.digitaloceanspaces.com
    'cms_files_url' => env('CMS_FILES_URL'),

    'dcvend_url' => env('DCVEND_URL'),

    'log_server_url' => env('LOG_SERVER_URL'),

    'log_server_access_token' => env('LOG_SERVER_ACCESS_TOKEN'),

    // Kill switch for local vend_data logging (CreateVendData job).
    // STRICT OPT-IN: logging is OFF unless LOG_TO_VEND_DATA is explicitly truthy
    // (true / 1 / yes / on). If the var is missing, empty, or false → no logging.
    // This means after a fresh deploy, you MUST set LOG_TO_VEND_DATA=true in .env
    // to start logging — otherwise vend_data stays untouched.
    // Run `php artisan config:clear` (or config:cache for prod) after changing .env.
    'log_to_vend_data' => filter_var(env('LOG_TO_VEND_DATA'), FILTER_VALIDATE_BOOLEAN),

    // Staged restore of the RAW vend-data ack (see ACK_FIX_PLAN.md in
    // apk/mark1-apk). Since commit d0d32c431f (2025-07-05) the ack has been
    // JSON-encoded — "17,4,MQ==" WITH literal quotes — which no APK can parse,
    // so every machine treats every HTTP POST as unacknowledged and re-uploads
    // its trades. Vend codes listed here get the raw pre-2025 ack back.
    // RAW_ACK_VENDS is comma-separated codes, or '*' for the whole fleet once
    // the staged machines prove out. Default stages only bench vend 2031.
    // Run `php artisan config:cache` after changing .env.
    'raw_ack_vends' => array_values(array_filter(array_map(
        function ($code) {
            $code = trim($code);

            return $code === '*' ? '*' : (int) $code;
        },
        explode(',', (string) env('RAW_ACK_VENDS', '2031'))
    ))),

    // Controls the "create the vend_transaction at gateway paid-time" behaviour
    // (merge of Payment Gateway Transactions into Sales Transactions). While OFF,
    // gateway payments behave exactly as before (transaction created by TRADE).
    // Resolved centrally by App\Support\GatewayUnifiedTransaction. Two ways to
    // turn it on (either is enough):
    //   GATEWAY_UNIFIED_TXN_ENABLED=true        → force on immediately
    //   GATEWAY_UNIFIED_TXN_START_AT="2026-05-26 00:00:00"
    //                                           → auto-on once that moment passes,
    //                                             compared in the app timezone and
    //                                             evaluated at runtime (no midnight
    //                                             step, works with config:cache)
    // Optional pilot allowlist: GATEWAY_UNIFIED_TXN_VEND_CODES="2007,2003" limits
    // it to those machine codes (empty = all machines once on).
    // Run `php artisan config:clear` (or config:cache) after changing .env.
    'gateway_unified_txn_enabled' => filter_var(env('GATEWAY_UNIFIED_TXN_ENABLED'), FILTER_VALIDATE_BOOLEAN),
    'gateway_unified_txn_start_at' => env('GATEWAY_UNIFIED_TXN_START_AT'),
    'gateway_unified_txn_vend_codes' => env('GATEWAY_UNIFIED_TXN_VEND_CODES', ''),

    'asset_url' => env('ASSET_URL'),

    /*
    |--------------------------------------------------------------------------
    | Application Timezone
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default timezone for your application, which
    | will be used by the PHP date and date-time functions. We have gone
    | ahead and set this to a sensible default for you out of the box.
    |
    */

    'timezone' => env('APP_TIMEZONE', 'Asia/Singapore'),

    /*
    |--------------------------------------------------------------------------
    | Application Locale Configuration
    |--------------------------------------------------------------------------
    |
    | The application locale determines the default locale that will be used
    | by the translation service provider. You are free to set this value
    | to any of the locales which will be supported by the application.
    |
    */

    'locale' => 'en',

    /*
    |--------------------------------------------------------------------------
    | Application Fallback Locale
    |--------------------------------------------------------------------------
    |
    | The fallback locale determines the locale to use when the current one
    | is not available. You may change the value to correspond to any of
    | the language folders that are provided through your application.
    |
    */

    'fallback_locale' => 'en',

    /*
    |--------------------------------------------------------------------------
    | Faker Locale
    |--------------------------------------------------------------------------
    |
    | This locale will be used by the Faker PHP library when generating fake
    | data for your database seeds. For example, this will be used to get
    | localized telephone numbers, street address information and more.
    |
    */

    'faker_locale' => 'en_US',

    /*
    |--------------------------------------------------------------------------
    | Encryption Key
    |--------------------------------------------------------------------------
    |
    | This key is used by the Illuminate encrypter service and should be set
    | to a random, 32 character string, otherwise these encrypted strings
    | will not be safe. Please do this before deploying an application!
    |
    */

    'key' => env('APP_KEY'),

    'cipher' => 'AES-256-CBC',

    /*
    |--------------------------------------------------------------------------
    | Maintenance Mode Driver
    |--------------------------------------------------------------------------
    |
    | These configuration options determine the driver used to determine and
    | manage Laravel's "maintenance mode" status. The "cache" driver will
    | allow maintenance mode to be controlled across multiple machines.
    |
    | Supported drivers: "file", "cache"
    |
    */

    'maintenance' => [
        'driver' => 'file',
        // 'store'  => 'redis',
    ],

    /*
    |--------------------------------------------------------------------------
    | Autoloaded Service Providers
    |--------------------------------------------------------------------------
    |
    | The service providers listed here will be automatically loaded on the
    | request to your application. Feel free to add your own services to
    | this array to grant expanded functionality to your applications.
    |
    */

    'providers' => [

        /*
         * Laravel Framework Service Providers...
         */
        Illuminate\Auth\AuthServiceProvider::class,
        Illuminate\Broadcasting\BroadcastServiceProvider::class,
        Illuminate\Bus\BusServiceProvider::class,
        Illuminate\Cache\CacheServiceProvider::class,
        Illuminate\Foundation\Providers\ConsoleSupportServiceProvider::class,
        Illuminate\Cookie\CookieServiceProvider::class,
        Illuminate\Database\DatabaseServiceProvider::class,
        Illuminate\Encryption\EncryptionServiceProvider::class,
        Illuminate\Filesystem\FilesystemServiceProvider::class,
        Illuminate\Foundation\Providers\FoundationServiceProvider::class,
        Illuminate\Hashing\HashServiceProvider::class,
        Illuminate\Mail\MailServiceProvider::class,
        Illuminate\Notifications\NotificationServiceProvider::class,
        Illuminate\Pagination\PaginationServiceProvider::class,
        Illuminate\Pipeline\PipelineServiceProvider::class,
        Illuminate\Queue\QueueServiceProvider::class,
        Illuminate\Redis\RedisServiceProvider::class,
        Illuminate\Auth\Passwords\PasswordResetServiceProvider::class,
        Illuminate\Session\SessionServiceProvider::class,
        Illuminate\Translation\TranslationServiceProvider::class,
        Illuminate\Validation\ValidationServiceProvider::class,
        Illuminate\View\ViewServiceProvider::class,

        /*
         * Package Service Providers...
         */
        // Intervention\Image\ImageServiceProvider::class,

        /*
         * Application Service Providers...
         */
        App\Providers\AppServiceProvider::class,
        App\Providers\AuthServiceProvider::class,
        App\Providers\CityboxServiceProvider::class,
        // App\Providers\BroadcastServiceProvider::class,
        App\Providers\EventServiceProvider::class,
        App\Providers\HorizonServiceProvider::class,
        App\Providers\RouteServiceProvider::class,
        App\Providers\TelescopeServiceProvider::class,

    ],

    /*
    |--------------------------------------------------------------------------
    | Class Aliases
    |--------------------------------------------------------------------------
    |
    | This array of class aliases will be registered when this application
    | is started. However, feel free to register as many as you wish as
    | the aliases are "lazy" loaded so they don't hinder performance.
    |
    */

    'aliases' => Facade::defaultAliases()->merge([
        // 'ExampleClass' => App\Example\ExampleClass::class,
        // 'Image' => Intervention\Image\Facades\Image::class,
    ])->toArray(),

];
