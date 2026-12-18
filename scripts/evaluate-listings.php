<?php

use App\Agent\Integrations\StoreRegistry;
use App\Agent\Team\ContentWriter;
use App\Agent\Team\SpecConsistency;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// Only published products from this store. No approval, queue or publication.
$ids = array_unique(array_slice($argv, 1));
if (! $ids || count($ids) > 20 || array_filter($ids, fn ($id) => ! ctype_digit($id))) {
    fwrite(STDERR, "Usage: php scripts/evaluate-listings.php ID [ID ...] (1-20)\n");
    exit(2);
}
$store = app(StoreRegistry::class)->wooCommerceFor('chermory');
$writer = app(ContentWriter::class);
$path = storage_path('app/private/listings-'.date('Ymd-His').'.jsonl');
$file = fopen($path, 'xb');
echo $path.PHP_EOL;
$failed = 0;
foreach ($ids as $id) {
    $start = microtime(true);
    $row = ['id' => $id, 'locale' => 'en', 'model' => config('team.agents.geo.model') ?: config('agent.model'), 'status' => 'failed'];
    try {
        $item = $store->getProduct($id);
        if (($item['status'] ?? '') !== 'publish' || ($item['id'] ?? '') !== $id || empty($item['sku'])) {
            throw new DomainException('PRODUCT_UNAVAILABLE');
        }
        $task = (object) ['sku' => $item['sku'], 'store_name' => 'chermory', 'locale' => 'en'];
        $row['name'] = $item['name'];
        $product = $writer->snapshot($task, $item);
        $row['specs'] = $product['specs'];
        $row['warnings'] = SpecConsistency::titleWarnings($item['name'], $product['specs']);
        $result = $writer->article($task, ['issues' => []], fn () => true, $product);
        $row['status'] = 'passed';
        $row['attempts'] = count($result['lint']['attempts']);
        $row['result'] = $result;
    } catch (Throwable $e) {
        $failed++;
        $row['error'] = $e instanceof DomainException ? $e->getMessage() : get_class($e);
    }
    $row['seconds'] = round(microtime(true) - $start, 2);
    fwrite($file, json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL);
    fflush($file);
    echo $id.' '.($row['error'] ?? $row['status']).PHP_EOL;
}
fclose($file);
exit($failed ? 1 : 0);
