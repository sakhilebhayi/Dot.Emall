<?php

use App\Services\Search\SearchIndexer;
use App\Services\Search\SearchRequest;
use App\Services\Search\SearchService;
use App\Services\Search\Suggest;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

/*
 * EA-3 P-02: how fast the portable (SQLite LIKE) search engine answers at catalogue scale.
 *
 *   php scripts/dev/sqlite-search-timing.php [sizes=10000,50000] [workdir]
 *
 * NOT a test and NOT run in CI. Local throwaway data only: for each size it migrates a new SQLite file in a temporary
 * directory (never the app's own database) with the shipped settings (WAL, busy timeout, IMMEDIATE), seeds the category
 * tree, 50 stores and N approved listings built from a fixed vocabulary (so some words are common, some rare), builds
 * the search index with the real SearchIndexer, then times the real SearchService (facets on, as the storefront asks)
 * and the search-box suggestions. Each query runs 7 times; the first is dropped (warm-up), the median and the slowest
 * of the other six are printed as a Markdown table (docs/programme/EA_SQLITE_PERF.md).
 */

$root = dirname(__DIR__, 2);

if (($argv[1] ?? '') === '--worker') {
    timing_worker($root, $argv);
    exit(0);
}

$sizes = array_map('intval', explode(',', $argv[1] ?? '10000,50000'));
$work = $argv[2] ?? sys_get_temp_dir().'/emall-search-timing-'.getmypid();
@mkdir($work, 0700, true);

$table = [];
foreach ($sizes as $size) {
    $file = "{$work}/search-{$size}.sqlite";
    foreach (['', '-wal', '-shm'] as $suffix) {
        @unlink($file.$suffix);
    }
    touch($file);
    $env = array_merge(getenv(), [
        'APP_ENV' => 'local', 'APP_DEBUG' => 'false', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $file, 'DB_URL' => '',
        'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array',
        'BROADCAST_CONNECTION' => 'log', 'LOG_CHANNEL' => 'null',
    ]);
    timing_run([PHP_BINARY, $root.'/artisan', 'migrate', '--force', '--no-interaction'], $env, $root);
    timing_run([PHP_BINARY, $root.'/artisan', 'emall:seed-categories', '--no-interaction'], $env, $root);
    $out = timing_run([PHP_BINARY, '-d', 'memory_limit=2G', __FILE__, '--worker', 'seed', (string) $size], $env, $root);
    $lines = explode("\n", trim($out));
    $seed = json_decode((string) end($lines), true);
    $out = timing_run([PHP_BINARY, '-d', 'memory_limit=1G', __FILE__, '--worker', 'time'], $env, $root);
    $lines = explode("\n", trim($out));
    $rows = json_decode((string) end($lines), true);
    $table[$size] = ['seed' => $seed, 'rows' => $rows, 'bytes' => filesize($file)];
    fwrite(STDERR, "{$size}: done\n");
}

echo '| query | '.implode(' | ', array_map(fn ($s) => number_format($s).' listings: median ms (slowest), hits', $sizes)).' |'.PHP_EOL;
echo '|---|'.str_repeat('---:|', count($sizes)).PHP_EOL;
$labels = array_keys(reset($table)['rows']);
foreach ($labels as $label) {
    $cells = [];
    foreach ($sizes as $size) {
        $r = $table[$size]['rows'][$label];
        $cells[] = "{$r['median']} ({$r['max']}), {$r['hits']}";
    }
    echo "| {$label} | ".implode(' | ', $cells).' |'.PHP_EOL;
}
echo PHP_EOL;
foreach ($sizes as $size) {
    $s = $table[$size]['seed'];
    echo '- '.number_format($size).' listings: seeded in '.$s['seed_s'].' s, index built in '.$s['index_s'].' s ('.$s['indexed'].' documents), database file '.round($table[$size]['bytes'] / 1048576, 1).' MB.'.PHP_EOL;
}

function timing_run(array $command, array $env, string $cwd): string
{
    $proc = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $env);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($proc) !== 0) {
        fwrite(STDERR, 'command failed: '.implode(' ', $command)."\n{$out}\n{$err}\n");
        exit(1);
    }

    return $out;
}

function timing_worker(string $root, array $argv): void
{
    require $root.'/vendor/autoload.php';
    $app = require $root.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();

    $db = DB::connection();

    if ($argv[2] === 'seed') {
        $size = (int) $argv[3];
        $t = microtime(true);
        $now = now()->toDateTimeString();
        $adjectives = ['red', 'blue', 'black', 'white', 'green', 'classic', 'slim', 'large', 'small', 'organic', 'vintage', 'leather', 'cotton', 'wooden', 'stainless', 'wireless', 'portable', 'handmade', 'premium', 'kids'];
        $nouns = ['shirt', 'dress', 'kettle', 'mug', 'chair', 'table', 'lamp', 'speaker', 'headphones', 'backpack', 'sneakers', 'jacket', 'blanket', 'candle', 'notebook', 'charger', 'bottle', 'basket', 'scarf', 'watch', 'rug', 'pan', 'knife', 'pillow', 'towel'];
        $rare = ['zanzibar', 'okavango', 'drakensberg', 'karoo', 'kalahari'];
        $leaves = $db->table('store_categories')->whereNotIn('id', $db->table('store_categories')->whereNotNull('parent_id')->select('parent_id'))->pluck('id')->all();
        if ($leaves === []) {
            $leaves = [null];
        }

        $stores = [];
        for ($i = 1; $i <= 50; $i++) {
            $uid = $db->table('users')->insertGetId(['name' => "Seller {$i}", 'email' => "seller{$i}@example.test", 'password' => 'x', 'created_at' => $now, 'updated_at' => $now]);
            $stores[] = $db->table('stores')->insertGetId(['owner_id' => $uid, 'name' => "Store {$i}", 'slug' => "store-{$i}", 'is_active' => 1, 'status' => 'active', 'region' => ['Gauteng', 'Western Cape', 'KwaZulu-Natal'][$i % 3], 'created_at' => $now, 'updated_at' => $now]);
        }

        mt_srand(43);
        // Bulk insert without model events; the index is built afterwards by the real indexer.
        $db->transaction(function () use ($db, $size, $adjectives, $nouns, $rare, $leaves, $stores, $now) {
            $batch = [];
            for ($i = 1; $i <= $size; $i++) {
                $name = ucfirst($adjectives[mt_rand(0, count($adjectives) - 1)].' '.$adjectives[mt_rand(0, count($adjectives) - 1)].' '.$nouns[mt_rand(0, count($nouns) - 1)]);
                if ($i % 997 === 0) {
                    $name .= ' '.$rare[mt_rand(0, count($rare) - 1)];
                }
                $batch[] = [
                    'store_id' => $stores[mt_rand(0, count($stores) - 1)], 'category_id' => $leaves[mt_rand(0, count($leaves) - 1)],
                    'name' => $name, 'slug' => 'p-'.$i, 'description' => "{$name}. Made to last, sold by a local seller. Item {$i}.",
                    'price' => mt_rand(500, 500000) / 100, 'stock' => mt_rand(0, 40), 'is_active' => 1, 'status' => 'approved',
                    'created_at' => $now, 'updated_at' => $now,
                ];
                if (count($batch) === 500) {
                    $db->table('products')->insert($batch);
                    $batch = [];
                }
            }
            if ($batch !== []) {
                $db->table('products')->insert($batch);
            }
        });
        $seeded = microtime(true) - $t;

        $t = microtime(true);
        [$indexed] = $app->make(SearchIndexer::class)->rebuild();
        echo json_encode(['seed_s' => round($seeded, 1), 'index_s' => round(microtime(true) - $t, 1), 'indexed' => $indexed]), "\n";

        return;
    }

    $search = $app->make(SearchService::class);
    $suggest = $app->make(Suggest::class);
    $category = (int) $db->table('products')->whereNotNull('category_id')->groupBy('category_id')->orderByRaw('count(*) desc')->value('category_id');
    $engine = $search->engine()->name();

    $cases = [
        'one common word: "shirt"' => fn () => $search->search(new SearchRequest(text: 'shirt')),
        'three words: "red cotton shirt"' => fn () => $search->search(new SearchRequest(text: 'red cotton shirt')),
        'word start: "head"' => fn () => $search->search(new SearchRequest(text: 'head')),
        'rare word: "zanzibar"' => fn () => $search->search(new SearchRequest(text: 'zanzibar')),
        'no match: "xylophonez"' => fn () => $search->search(new SearchRequest(text: 'xylophonez')),
        '"lamp" + category + in stock + price sort' => fn () => $search->search(new SearchRequest(text: 'lamp', categoryId: $category, inStock: true, sort: 'price_asc')),
        '"mug", page 20' => fn () => $search->search(new SearchRequest(text: 'mug', page: 20)),
        'browse, no words (category only)' => fn () => $search->search(new SearchRequest(categoryId: $category)),
        'suggestions while typing "sne"' => fn () => $suggest->for('sne'),
    ];

    $rows = [];
    foreach ($cases as $label => $case) {
        $times = [];
        $hits = 0;
        for ($i = 0; $i < 7; $i++) {
            $t = hrtime(true);
            $result = $case();
            $times[] = (hrtime(true) - $t) / 1e6;
            $hits = is_object($result) && property_exists($result, 'total') ? $result->total : (is_array($result) ? count($result['products'] ?? $result) : 0);
        }
        array_shift($times);
        sort($times);
        $rows[$label." [{$engine}]"] = ['median' => round(($times[2] + $times[3]) / 2, 1), 'max' => round(end($times), 1), 'hits' => $hits];
    }

    echo json_encode($rows), "\n";
}
