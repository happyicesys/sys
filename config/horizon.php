<?php

use Illuminate\Support\Str;

return [

    /*
    |--------------------------------------------------------------------------
    | Horizon Domain
    |--------------------------------------------------------------------------
    |
    | This is the subdomain where Horizon will be accessible from. If this
    | setting is null, Horizon will reside under the same domain as the
    | application. Otherwise, this value will serve as the subdomain.
    |
    */

    'domain' => env('HORIZON_DOMAIN'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Path
    |--------------------------------------------------------------------------
    |
    | This is the URI path where Horizon will be accessible from. Feel free
    | to change this path to anything you like. Note that the URI will not
    | affect the paths of its internal API that aren't exposed to users.
    |
    */

    'path' => env('HORIZON_PATH', 'horizon'),

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Connection
    |--------------------------------------------------------------------------
    |
    | This is the name of the Redis connection where Horizon will store the
    | meta information required for it to function. It includes the list
    | of supervisors, failed jobs, job metrics, and other information.
    |
    */

    'use' => 'default',

    /*
    |--------------------------------------------------------------------------
    | Horizon Redis Prefix
    |--------------------------------------------------------------------------
    |
    | This prefix will be used when storing all Horizon data in Redis. You
    | may modify the prefix when you are running multiple installations
    | of Horizon on the same server so that they don't have problems.
    |
    */

    'prefix' => env(
        'HORIZON_PREFIX',
        Str::slug(env('APP_NAME', 'laravel'), '_').'_horizon:'
    ),

    /*
    |--------------------------------------------------------------------------
    | Horizon Route Middleware
    |--------------------------------------------------------------------------
    |
    | These middleware will get attached onto each Horizon route, giving you
    | the chance to add your own middleware to this list or change any of
    | the existing middleware. Or, you can simply stick with this list.
    |
    */

    'middleware' => ['web'],

    /*
    |--------------------------------------------------------------------------
    | Queue Wait Time Thresholds
    |--------------------------------------------------------------------------
    |
    | This option allows you to configure when the LongWaitDetected event
    | will be fired. Every connection / queue combination may have its
    | own, unique threshold (in seconds) before this event is fired.
    |
    */

    'waits' => [
        'redis:default' => 60,
        'redis:low' => 120,
        // A 100-stop Create API Invoice(s) drains at 2 at a time; a few minutes is normal.
        'redis:cms' => 900,
    ],

    // Who is emailed when a wait above is exceeded (at most once per queue per
    // 5 min). Empty = no alert. Sent from inside the Horizon master loop, which
    // catches a failed send, so a bad address cannot stop the workers. (Slack
    // would need laravel/slack-notification-channel, not installed.)
    'notify_mail' => env('HORIZON_NOTIFY_MAIL'),

    /*
    |--------------------------------------------------------------------------
    | Job Trimming Times
    |--------------------------------------------------------------------------
    |
    | Here you can configure for how long (in minutes) you desire Horizon to
    | persist the recent and failed jobs. Typically, recent jobs are kept
    | for one hour while all failed jobs are stored for an entire week.
    |
    */

    'trim' => [
        'recent' => 20,
        'pending' => 20,
        'completed' => 20,
        'recent_failed' => 30,
        'failed' => 720,
        'monitored' => 30,
    ],

    /*
    |--------------------------------------------------------------------------
    | Metrics
    |--------------------------------------------------------------------------
    |
    | Here you can configure how many snapshots should be kept to display in
    | the metrics graph. This will get used in combination with Horizon's
    | `horizon:snapshot` schedule to define how long to retain metrics.
    |
    */

    'metrics' => [
        'trim_snapshots' => [
            'job' => 24,
            'queue' => 24,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Fast Termination
    |--------------------------------------------------------------------------
    |
    | When this option is enabled, Horizon's "terminate" command will not
    | wait on all of the workers to terminate unless the --wait option
    | is provided. Fast termination can shorten deployment delay by
    | allowing a new instance of Horizon to start while the last
    | instance will continue to terminate each of its workers.
    |
    */

    'fast_termination' => false,

    /*
    |--------------------------------------------------------------------------
    | Memory Limit (MB)
    |--------------------------------------------------------------------------
    |
    | This value describes the maximum amount of memory the Horizon master
    | supervisor may consume before it is terminated and restarted. For
    | configuring these limits on your workers, see the next section.
    |
    */

    'memory_limit' => 64,

    /*
    |--------------------------------------------------------------------------
    | Queue Worker Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may define the queue worker settings used by your application
    | in all environments. These supervisors and settings handle all your
    | queued jobs and will be provisioned by Horizon during deployment.
    |
    */

    'defaults' => [
        'supervisor-1' => [
            'connection' => 'redis',
            'queue' => ['high', 'default'],
            'balance' => 'auto',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 1,
            'timeout' => 1200,
            'nice' => 0,
        ],
        // Payment-path jobs (QR / dispense / purchase confirm / gateway sale) are
        // pushed to `high` by the app on the normal `redis` connection; this pool
        // pops the same list through `redis-high` (block_for), so a job starts the
        // moment it lands. On the shared pool a quiet `high` waited for an idle
        // worker's 3 s poll: p50 1.7 s, max 2.9 s per job (2026-10-10).
        // supervisor-1 still serves `high` too, as overflow.
        'supervisor-high' => [
            'connection' => 'redis-high',
            'queue' => ['high'],
            'balance' => false,
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 1,
            'timeout' => 1200,
            'nice' => 0,
        ],
        // Dedicated supervisor for low-priority batch jobs (e.g. DetectTempTrends).
        // Keeps a separate worker pool so low queue is never starved by high/default traffic.
        'supervisor-low' => [
            'connection' => 'redis',
            'queue' => ['low'],
            'balance' => 'auto',
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 1,
            'timeout' => 1200,
            'nice' => 0,
        ],
        // cms deal pushes (SyncOpsJobTransactionCMS). Fixed at a couple of workers
        // on purpose: cms is a 2-vCPU box and parallel pushes deadlock on its
        // `items` rows. Raising this brings the afternoon slowdown back.
        'supervisor-cms' => [
            'connection' => 'redis',
            'queue' => ['cms'],
            'balance' => false,
            'maxProcesses' => 1,
            'maxTime' => 0,
            'maxJobs' => 0,
            'memory' => 128,
            'tries' => 1,
            // Below the redis retry_after (90) so a slow push is never run twice;
            // the cms call itself times out at 30.
            'timeout' => 60,
            'nice' => 0,
        ],
    ],

    'environments' => [
        'production' => [
            // Sized for ONE Horizon master. Until 2026-08-15 the server ran up to
            // seven duplicate Forge daemons all issuing `php artisan horizon`, so
            // these caps were multiplied by seven — ~103 workers, ~8.6GB RAM, and
            // an OOM that took mysqld down. The duplicates are gone; these numbers
            // now mean what they say. If more throughput is needed, raise the cap
            // here — never by adding a second Horizon daemon.
            //
            // The defaults are sized for sys (mark1 prod). Smaller instances that
            // run this same code set the HORIZON_*_PROCESSES env vars lower: LSH (2 CPU,
            // 4 GB) let Horizon grow to 39 workers (~3 GB) and swapped itself
            // unresponsive on 2026-10-29 10:55–12:51.
            'supervisor-1' => [
                'maxProcesses' => (int) env('HORIZON_DEFAULT_PROCESSES', 35),
                'balanceMaxShift' => 1,
                'balanceCooldown' => 3,
            ],
            // Cap low queue tightly. Each worker holds a MySQL connection (often
            // two — read + write split), so concurrency here directly eats into
            // MySQL max_connections (151 on prod). Measured on 2026-08-15 across
            // load levels: ~0.95–1.4 connections per worker (41 workers → 39
            // connections idle; 46 → 66 under load). So 35 + 8 = 43 workers is
            // ~40–60 connections, leaving headroom for web requests and the
            // schedule. Bump only if you've raised MySQL max_connections.
            'supervisor-low' => [
                'maxProcesses' => (int) env('HORIZON_LOW_PROCESSES', 8),
                'balanceMaxShift' => 1,
                'balanceCooldown' => 3,
                'nice' => 10, // deprioritise CPU-wise vs real-time supervisor
            ],
            'supervisor-cms' => [
                'maxProcesses' => (int) env('HORIZON_CMS_PROCESSES', 2),
            ],
            // Two, so one long high job (SyncVendChannels) never parks the next
            // payment. +2 workers ≈ +2–3 MySQL connections.
            // min = max: Horizon still autoscales a balance=false pool between the two, and
            // idled it down to 1, so a busy worker sent payment jobs back to the 3 s poll
            // (purchase confirm p90 1.6 s, max 2.8 s on 2026-10-10 evening).
            'supervisor-high' => [
                'minProcesses' => 2,
                'maxProcesses' => 2,
            ],
        ],

        'local' => [
            'supervisor-1' => [
                'maxProcesses' => 3,
            ],
            'supervisor-low' => [
                'maxProcesses' => 2,
            ],
            'supervisor-cms' => [
                'maxProcesses' => 1,
            ],
        ],
    ],
];
