<?php

// Fails when the new ledger breaks a promise the previous one made: every code must still
// exist, with the same slug and the same geoname id. Status and names may change.
// Usage: php build/check-ledger.php previous-data-directory new-data-directory

use Glhd\Regions\Build\LedgerBuilder;

require dirname(__DIR__).'/vendor/autoload.php';

ini_set('memory_limit', '-1');

[, $previous, $current] = $argv + [null, null, null];

if (null === $previous || null === $current) {
	fwrite(STDERR, "Usage: php build/check-ledger.php previous-data-directory new-data-directory\n");
	exit(2);
}

$violations = [];

foreach (['regions.csv', 'localities.csv'] as $file) {
	$new_rows = LedgerBuilder::readRows("{$current}/{$file}");
	
	foreach (LedgerBuilder::readRows("{$previous}/{$file}") as $code => $row) {
		$new_row = $new_rows[$code] ?? null;
		
		$violations[] = match (true) {
			null === $new_row => "{$code} was removed",
			$new_row['slug'] !== $row['slug'] => "{$code} changed its slug from '{$row['slug']}' to '{$new_row['slug']}'",
			$new_row['geoname_id'] !== $row['geoname_id'] => "{$code} moved from geoname {$row['geoname_id']} to {$new_row['geoname_id']}",
			default => null,
		};
	}
}

$violations = array_values(array_filter($violations));

foreach ($violations as $violation) {
	fwrite(STDERR, "{$violation}\n");
}

echo count($violations)." ledger violations\n";

exit([] === $violations ? 0 : 1);
