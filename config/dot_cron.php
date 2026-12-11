<?php

// Owner order 2026-11-27: until the whole Dot ecosystem is built, the shared host runs only scheduled work that
// sends email and notifications (plus queue workers that deliver queued mail and the heartbeats the watchdogs
// read). Everything else, nightly backups included, is paused. Restart: DOT_CRON_ESSENTIAL_ONLY=false, then
// `php artisan config:cache`. See App\Support\EssentialCron and `php artisan dot:cron-status`.
return [
    'essential_only' => (bool) env('DOT_CRON_ESSENTIAL_ONLY', true),

    // Kept on every platform: queue workers deliver queued email and notifications; heartbeats keep the
    // scheduler watchdogs quiet.
    'always' => [
        'queue:work',
        'heartbeat',
    ],

    // This platform's scheduled jobs that send email or notifications (matched against the command or name). EA-2 / E-01:
    //   orders:expire-unpaid    tells the buyer their unpaid order was cancelled
    //   emall:release-ledger    releases seller earnings and tells the seller
    //   emall:escalate-returns  sends unanswered returns to the operator queue and tells buyer and seller
    //   emall:alerts-evaluate   back-in-stock, price-drop and saved-search digest notifications
    //   emall:refunds-recheck   settles refunds Paystack has processed and tells the buyer
    // Paused (they send nothing): emall:reconcile, emall:search-reindex, emall:recommendations-rebuild,
    // emall:discovery-prune, emall:publish-metrics. tests/Feature/EssentialCronTest.php classifies every scheduled
    // command and fails when a new one is added without deciding which side it is on.
    'essential' => [
        'orders:expire-unpaid',
        'emall:release-ledger',
        'emall:escalate-returns',
        'emall:alerts-evaluate',
        'emall:refunds-recheck',
        // Digital office, O5: tells each company's InfoDot office what waits in its shop (it notifies the seller there).
        'emall:report-activity',
    ],
];
