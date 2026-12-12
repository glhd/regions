<?php

// Rebuild data/ from the previous ledger plus the sources fetched by build/fetch-sources.sh.
// Usage: php build/build.php [sources-directory]

use Glhd\Regions\Build\LedgerBuilder;

require dirname(__DIR__).'/vendor/autoload.php';

ini_set('memory_limit', '-1');

$report = (new LedgerBuilder($argv[1] ?? dirname(__DIR__).'/.sources', dirname(__DIR__)))->run();

$suffixed = $report['suffixed'];
$report['suffixed'] = count($suffixed);

echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";

if (null !== ($path = getenv('SUFFIXED_REPORT') ?: null)) {
	$handle = fopen($path, 'w');
	fputcsv($handle, ['code', 'name', 'population'], eol: "\n", escape: '');
	array_map(fn(array $row) => fputcsv($handle, $row, eol: "\n", escape: ''), $suffixed);
	fclose($handle);
}
