<?php

use App\Enums\PaymentAttemptStatus;
use App\Enums\PaymentStatus;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use App\Services\Catalogue\Inventory;
use App\Services\Catalogue\ProductVariants;
use App\Services\CheckoutException;
use App\Services\CheckoutService;
use App\Services\PaymentService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * EA-3 M-01 / P-01: concurrency on a FILE SQLite database, the old settings against the shipped ones.
 *
 *   php scripts/dev/sqlite-concurrency.php [rounds=3] [workdir]
 *
 * NOT a test and NOT run in CI. Local throwaway data only: it migrates a new SQLite file in a temporary directory
 * (never the app's own database), seeds a small marketplace with factories, then per round copies that file and starts
 * 36 PHP processes that all act at the same instant, each with its own connection, the way web requests, the payment
 * webhook and the seller's form hit production:
 *
 *   12 buyers check out one in-stock product              (checkout: read stock, then write)
 *    6 buyers check out one variant while
 *    6 seller stock edits (+1 each) land on that variant  (Inventory::setStock)
 *    6 Paystack webhook/callback deliveries of ONE charge (PaymentService::recordSuccessfulCharge)
 *    6 buyers race for the last unit of another product
 *
 * Profiles (set through the DB_* keys config/database.php reads):
 *   before  the R-43 settings: no busy_timeout (PDO's own 60 s applies), rollback journal, synchronous FULL, DEFERRED
 *   after   the EA-3 settings: busy_timeout 5000, WAL, synchronous NORMAL, IMMEDIATE
 *
 * Sessions, cache and the queue use the same file (database drivers), as on the host. Each worker reports its outcome
 * and how long its one action took; after each round the invariants are checked (stock arithmetic, one sale of the last
 * unit, the charge applied once). Results print as a Markdown table (docs/programme/EA_SQLITE_PERF.md).
 */

$root = dirname(__DIR__, 2);

if (($argv[1] ?? '') === '--worker') {
    probe_worker($root, $argv);
    exit(0);
}

$rounds = max(1, (int) ($argv[1] ?? 3));
$work = $argv[2] ?? sys_get_temp_dir().'/emall-sqlite-concurrency-'.getmypid();
@mkdir($work, 0700, true);
$template = $work.'/template.sqlite';
@unlink($template);
touch($template);

$profiles = [
    'before' => ['DB_BUSY_TIMEOUT' => 'null', 'DB_JOURNAL_MODE' => 'null', 'DB_SYNCHRONOUS' => 'null', 'DB_TRANSACTION_MODE' => 'DEFERRED'],
    'after' => ['DB_BUSY_TIMEOUT' => '5000', 'DB_JOURNAL_MODE' => 'wal', 'DB_SYNCHRONOUS' => 'normal', 'DB_TRANSACTION_MODE' => 'IMMEDIATE'],
];

// The template stays in rollback-journal mode: a WAL file stays WAL, so each "before" round must start from a non-WAL copy.
probe_run([PHP_BINARY, $root.'/artisan', 'migrate', '--force', '--no-interaction'], probe_env($template, $profiles['before']), $root);
$ids = json_decode(probe_run([PHP_BINARY, __FILE__, '--worker', 'seed', '0'], probe_env($template, $profiles['before']), $root, true), true);
if (! is_array($ids)) {
    fwrite(STDERR, "seeding failed\n");
    exit(1);
}

$rows = [];
foreach ($profiles as $name => $profile) {
    for ($round = 1; $round <= $rounds; $round++) {
        $file = "{$work}/{$name}-{$round}.sqlite";
        foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
            @unlink($file.$suffix);
        }
        copy($template, $file);
        $env = probe_env($file, $profile);

        $jobs = [];
        foreach ($ids['buyersP'] as $id) {
            $jobs[] = ['checkout', $id];
        }
        foreach ($ids['buyersM'] as $id) {
            $jobs[] = ['checkout', $id];
        }
        for ($i = 0; $i < 6; $i++) {
            $jobs[] = ['setstock', $ids['variantM'], $ids['variantMStock'] + 1, $ids['variantMStock']];
        }
        foreach (['webhook', 'callback', 'webhook', 'callback', 'webhook', 'callback'] as $source) {
            $jobs[] = ['charge', $ids['reference'], $ids['amountCents'], 'tx-race-1', $source];
        }
        foreach ($ids['buyersLast'] as $id) {
            $jobs[] = ['checkout', $id];
        }

        $results = probe_race($root, $jobs, $env);
        $check = json_decode(probe_run([PHP_BINARY, __FILE__, '--worker', 'verify', '0', json_encode($ids)], $env, $root, true), true);

        $failed = array_filter($results, fn ($r) => ! ($r['ok'] ?? false) && ! ($r['expected'] ?? false));
        $locked = array_filter($failed, fn ($r) => str_contains((string) ($r['why'] ?? ''), 'locked'));
        $ms = array_column($results, 'ms');
        sort($ms);
        $byKind = [];
        foreach ($results as $r) {
            $byKind[$r['kind']][] = $r;
        }

        $rows[] = [
            'profile' => $name,
            'round' => $round,
            'actions' => count($results),
            'failed' => count($failed),
            'locked' => count($locked),
            'failedByKind' => implode(', ', array_map(fn ($k) => $k.' '.count(array_filter($byKind[$k], fn ($r) => ! ($r['ok'] ?? false) && ! ($r['expected'] ?? false))).'/'.count($byKind[$k]), array_keys($byKind))),
            'p50' => probe_pct($ms, 50),
            'p95' => probe_pct($ms, 95),
            'max' => end($ms),
            'invariants' => $check['ok'] ? 'hold' : 'off: '.implode('; ', $check['problems']),
            'sample' => ($f = array_values($locked)[0] ?? array_values($failed)[0] ?? null) ? substr((string) $f['why'], 0, 110) : '',
        ];
        fwrite(STDERR, "{$name} round {$round}: ".count($failed).' failed of '.count($results)."\n");
    }
}

echo '| settings | round | actions | failed | of which "database is locked" | failed per kind | p50 ms | p95 ms | slowest ms | end state |'.PHP_EOL;
echo '|---|---:|---:|---:|---:|---|---:|---:|---:|---|'.PHP_EOL;
foreach ($rows as $r) {
    echo "| {$r['profile']} | {$r['round']} | {$r['actions']} | {$r['failed']} | {$r['locked']} | {$r['failedByKind']} | {$r['p50']} | {$r['p95']} | {$r['max']} | {$r['invariants']} |".PHP_EOL;
}
foreach ($rows as $r) {
    if ($r['sample'] !== '') {
        echo PHP_EOL.'First failure ('.$r['profile'].' round '.$r['round'].'): `'.$r['sample'].'`'.PHP_EOL;
        break;
    }
}

// ------------------------------------------------------------------------------------------------------------ helpers

/** @param array<string, string> $profile */
function probe_env(string $file, array $profile): array
{
    return array_merge(getenv(), [
        'APP_ENV' => 'local',
        'APP_DEBUG' => 'false',
        'DB_CONNECTION' => 'sqlite',
        'DB_DATABASE' => $file,
        'DB_URL' => '',
        'CACHE_STORE' => 'database',
        'SESSION_DRIVER' => 'database',
        'QUEUE_CONNECTION' => 'database',
        'MAIL_MAILER' => 'array',
        'BROADCAST_CONNECTION' => 'log',
        'LOG_CHANNEL' => 'null',
        'ANALYTICS_URL' => '',
        'NOTIFY_URL' => '',
    ], $profile);
}

function probe_run(array $command, array $env, string $cwd, bool $capture = false): string
{
    $proc = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $env);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    if ($code !== 0) {
        fwrite(STDERR, "command failed ({$code}): ".implode(' ', $command)."\n{$out}\n{$err}\n");
        exit(1);
    }

    return $capture ? trim((string) collect_last_json($out)) : $out;
}

function collect_last_json(string $out): ?string
{
    $lines = array_values(array_filter(explode("\n", trim($out)), fn ($l) => str_starts_with($l, '{')));

    return $lines === [] ? null : end($lines);
}

/** @return list<array<string, mixed>> */
function probe_race(string $root, array $jobs, array $env): array
{
    // Every process boots first and then waits for the same instant, so the actions really overlap.
    $startAt = sprintf('%.6f', microtime(true) + 4.0);
    $procs = [];
    foreach ($jobs as $i => $job) {
        $command = array_merge([PHP_BINARY, __FILE__, '--worker', $job[0], $startAt], array_map('strval', array_slice($job, 1)));
        $procs[$i] = [proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env), $pipes, $job[0]];
    }
    $results = [];
    foreach ($procs as [$proc, $pipes, $kind]) {
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        $line = collect_last_json($out);
        $results[] = $line === null ? ['kind' => $kind, 'ok' => false, 'why' => 'no result: '.substr($out.$err, 0, 200), 'ms' => 0] : json_decode($line, true);
    }

    return $results;
}

function probe_pct(array $sorted, int $p): float
{
    if ($sorted === []) {
        return 0;
    }

    return $sorted[(int) min(count($sorted) - 1, ceil($p / 100 * count($sorted)) - 1)];
}

// ------------------------------------------------------------------------------------------------------------- worker

function probe_worker(string $root, array $argv): void
{
    require $root.'/vendor/autoload.php';
    $app = require $root.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();

    $mode = $argv[2];

    if ($mode === 'seed') {
        echo json_encode(probe_seed()), "\n";

        return;
    }

    if ($mode === 'verify') {
        echo json_encode(probe_verify(json_decode($argv[4], true))), "\n";

        return;
    }

    $startAt = (float) $argv[3];
    $args = array_slice($argv, 4);

    // Warm the connection (the pragmas run here) before the start line, as a running web worker would have it.
    DB::connection()->getPdo();

    while (microtime(true) < $startAt) {
        usleep(200);
    }

    $t = hrtime(true);
    try {
        if ($mode === 'checkout') {
            $order = $app->make(CheckoutService::class)->place(User::findOrFail((int) $args[0]), ['shipping_address' => '1 Test Street, Testville'], (string) Str::uuid(), '127.0.0.1');
            $result = ['ok' => true, 'order' => $order->id];
        } elseif ($mode === 'setstock') {
            $stored = $app->make(Inventory::class)->setStock(ProductVariant::findOrFail((int) $args[0]), (int) $args[1], (int) $args[2], null);
            $result = ['ok' => true, 'stored' => $stored];
        } elseif ($mode === 'charge') {
            $outcome = $app->make(PaymentService::class)->recordSuccessfulCharge($args[0], (int) $args[1], 'ZAR', $args[2], ['status' => 'success'], $args[3]);
            $result = ['ok' => true, 'outcome' => $outcome];
        } else {
            $result = ['ok' => false, 'why' => 'unknown mode'];
        }
    } catch (CheckoutException $e) {
        // A refused checkout (sold out) is a correct answer, not a failure.
        $result = ['ok' => false, 'expected' => true, 'why' => $e->getMessage()];
    } catch (Throwable $e) {
        $result = ['ok' => false, 'why' => get_class($e).': '.$e->getMessage()];
    }
    $result['kind'] = $mode;
    $result['ms'] = round((hrtime(true) - $t) / 1e6, 1);
    echo json_encode($result), "\n";
}

/** @return array<string, mixed> */
function probe_seed(): array
{
    $seller = User::factory()->create();
    $store = Store::factory()->create(['owner_id' => $seller->id]);
    $p = Product::factory()->create(['store_id' => $store->id, 'stock' => 1000, 'price' => '50.00']);
    $last = Product::factory()->create(['store_id' => $store->id, 'stock' => 1, 'price' => '30.00']);
    $shirt = Product::factory()->create(['store_id' => $store->id, 'stock' => 0, 'price' => '100.00']);
    $variants = app(ProductVariants::class);
    $variants->defineOptions($shirt, ['Size' => ['M', 'L']]);
    $m = $variants->saveVariant($shirt, ['Size' => 'M'], ['price' => 100, 'stock' => 1000]);
    $variants->saveVariant($shirt, ['Size' => 'L'], ['price' => 110, 'stock' => 5]);

    $buyers = fn (int $n, array $cart) => User::factory()->count($n)->create()->each(fn ($b) => CartItem::withoutGlobalScopes()->create(['user_id' => $b->id, 'quantity' => 1] + $cart))->pluck('id')->all();

    $buyersP = $buyers(12, ['product_id' => $p->id]);
    $buyersM = $buyers(6, ['product_id' => $shirt->id, 'variant_id' => $m->id]);
    $buyersLast = $buyers(6, ['product_id' => $last->id]);

    // One order awaiting payment, whose charge the webhook and the callback both report.
    [$payer] = $buyers(1, ['product_id' => $p->id]);
    $order = app(CheckoutService::class)->place(User::findOrFail($payer), ['shipping_address' => '1 Test Street']);
    $order->forceFill(['requires_payment' => true])->save();
    $cents = (int) round((float) $order->total * 100);
    $payment = Payment::create([
        'order_id' => $order->id, 'provider' => 'paystack', 'reference' => 'EMALL-RACE-'.$order->id, 'amount_cents' => $cents,
        'currency' => 'ZAR', 'status' => PaymentAttemptStatus::Pending, 'authorization_url' => 'https://checkout.paystack.com/x',
    ]);

    return [
        'productP' => $p->id, 'productPStock' => (int) $p->fresh()->stock, 'productLast' => $last->id,
        'variantM' => $m->id, 'variantMStock' => (int) $m->fresh()->stock,
        'editsBefore' => (int) DB::table('stock_movements')->where('variant_id', $m->id)->where('reason', 'seller_edit')->count(),
        'buyersP' => $buyersP, 'buyersM' => $buyersM, 'buyersLast' => $buyersLast,
        'reference' => $payment->reference, 'amountCents' => $cents, 'order' => $order->id,
    ];
}

/** @return array{ok: bool, problems: list<string>} */
function probe_verify(array $ids): array
{
    $problems = [];
    $sold = fn (array $buyers) => Order::query()->whereIn('user_id', $buyers)->count();

    $pStock = (int) Product::findOrFail($ids['productP'])->stock;
    if ($pStock !== $ids['productPStock'] - $sold($ids['buyersP'])) {
        $problems[] = "product stock {$pStock} but ".$sold($ids['buyersP']).' sold';
    }

    $mStock = (int) ProductVariant::findOrFail($ids['variantM'])->stock;
    $edits = (int) DB::table('stock_movements')->where('variant_id', $ids['variantM'])->where('reason', 'seller_edit')->count() - $ids['editsBefore'];
    if ($mStock !== $ids['variantMStock'] - $sold($ids['buyersM']) + $edits) {
        $problems[] = "variant stock {$mStock}, sold ".$sold($ids['buyersM']).", seller edits {$edits}";
    }

    $lastOrders = $sold($ids['buyersLast']);
    $lastStock = (int) Product::findOrFail($ids['productLast'])->stock;
    if ($lastOrders > 1 || $lastStock < 0 || $lastStock + $lastOrders !== 1) {
        $problems[] = "last unit: {$lastOrders} orders, stock {$lastStock}";
    }

    $applied = DB::table('payment_events')->where('reference', $ids['reference'])->where('outcome', 'applied')->count();
    $paid = Order::findOrFail($ids['order'])->payment_status === PaymentStatus::Paid;
    if ($applied !== 1 || ! $paid) {
        $problems[] = "charge applied {$applied} times, order ".($paid ? 'paid' : 'NOT paid');
    }

    return ['ok' => $problems === [], 'problems' => $problems];
}
