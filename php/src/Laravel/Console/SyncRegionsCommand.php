<?php

namespace Glhd\Regions\Laravel\Console;

use Glhd\Regions\Registry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Upserts the ledger into the `regions` and `region_aliases` tables. Rows are never
 * deleted, because other tables hold foreign keys to them; the ledger deprecates instead.
 */
class SyncRegionsCommand extends Command
{
	public const int CHUNK_SIZE = 1000;
	
	protected $signature = 'regions:sync
		{--localities= : Directory holding localities.csv and locality-aliases.csv from a release}';
	
	protected $description = 'Load region codes, names and aliases into the database';
	
	public function handle(): int
	{
		$this->sync(Registry::embeddedPath('regions.csv'), Registry::embeddedPath('aliases.csv'));
		
		if ($directory = $this->option('localities')) {
			$this->verify($directory, ['localities.csv', 'locality-aliases.csv']);
			$this->sync("{$directory}/localities.csv", "{$directory}/locality-aliases.csv");
		}
		
		return self::SUCCESS;
	}
	
	protected function sync(string $regions_path, string $aliases_path): void
	{
		$now = now();
		$count = 0;
		
		foreach (array_chunk(iterator_to_array(Registry::readCsv($regions_path), false), static::CHUNK_SIZE) as $rows) {
			DB::table('regions')->upsert(
				array_map(fn(array $row) => [
					...array_map(fn(string $value) => '' === $value ? null : $value, $row),
					'created_at' => $now,
					'updated_at' => $now,
				], $rows),
				['code'],
				['name', 'population', 'latitude', 'longitude', 'status', 'replaced_by', 'updated_at'],
			);
			
			$count += count($rows);
		}
		
		foreach (array_chunk(iterator_to_array(Registry::readCsv($aliases_path), false), static::CHUNK_SIZE) as $rows) {
			DB::table('region_aliases')->insertOrIgnore($rows);
		}
		
		$this->components->info("Synced {$count} regions from ".basename($regions_path).'.');
	}
	
	/** Locality files come from outside the package, so check them against its manifest */
	protected function verify(string $directory, array $files): void
	{
		$manifest = json_decode(file_get_contents(Registry::embeddedPath('manifest.json')), true, flags: JSON_THROW_ON_ERROR);
		
		foreach ($files as $file) {
			$expected = $manifest['files'][$file]['sha256'];
			
			if (hash_file('sha256', "{$directory}/{$file}") !== $expected) {
				throw new RuntimeException("{$file} doesn't match this version of glhd/regions. Download the release that matches the package.");
			}
		}
	}
}
