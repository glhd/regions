<?php

namespace Glhd\Regions\Build;

use Glhd\Regions\Kind;
use Glhd\Regions\Registry;
use Glhd\Regions\Slug;
use RuntimeException;

/**
 * Builds the ledger in data/ from the previous ledger plus fresh CLDR and GeoNames data.
 * Existing rows may change their name, population, coordinates and status, but never
 * their code, slug or geoname id. Rows are deprecated, never deleted.
 */
class LedgerBuilder
{
	public const array COLUMNS = ['code', 'kind', 'name', 'slug', 'geoname_id', 'population', 'latitude', 'longitude', 'status', 'replaced_by'];
	
	public const array ALIAS_COLUMNS = ['parent_code', 'alias', 'code'];
	
	/** Countries with locality data */
	public const array LOCALITY_COUNTRIES = ['US', 'CA'];
	
	/** CLDR territory codes that aren't countries: groupings, pseudo-locales and unknown */
	public const array NOT_COUNTRIES = ['EU', 'EZ', 'UN', 'QO', 'XA', 'XB', 'ZZ'];
	
	/** Directories that embed the small data files in each language's package */
	public const array EMBED_DIRECTORIES = ['php/resources/data', 'go/data', 'rust/data', 'ts/data'];
	
	public const array EMBEDDED_FILES = ['regions.csv', 'aliases.csv', 'manifest.json'];
	
	/** Same-named places in a subdivision this close together are one place GeoNames lists twice */
	public const float TWIN_DISTANCE_KM = 5.0;
	
	/** Places within this factor of the largest population are too close to call by population alone */
	public const float PEER_POPULATION_RATIO = 1.5;
	
	/** @var array<string, mixed> What the run did, for the pull request description */
	public array $report = [];
	
	public function __construct(
		public string $sources,
		public string $root,
	) {
	}
	
	public function run(): array
	{
		$data = "{$this->root}/data";
		$cldr = new Cldr("{$this->sources}/cldr");
		$geonames = new Geonames("{$this->sources}/geonames");
		
		$regions = $this->mergeRegions(static::readRows("{$data}/regions.csv"), $cldr);
		$aliases = $this->regionAliases($cldr, $regions);
		
		$subdivisions = array_filter($regions, fn(array $row) => Kind::Subdivision->value === $row['kind'] && Registry::ACTIVE === $row['status']);
		$previous = static::readRows("{$data}/localities.csv");
		$places = $this->withoutTwins($geonames->places(static::LOCALITY_COUNTRIES, $subdivisions), $previous);
		$localities = $this->mergeLocalities($previous, $places);
		$locality_aliases = $this->localityAliases($places, $localities);
		
		$this->report['geonames_skipped'] = $geonames->skipped;
		
		static::writeCsv("{$data}/regions.csv", static::COLUMNS, $regions);
		static::writeCsv("{$data}/aliases.csv", static::ALIAS_COLUMNS, $aliases);
		static::writeCsv("{$data}/localities.csv", static::COLUMNS, $localities);
		static::writeCsv("{$data}/locality-aliases.csv", static::ALIAS_COLUMNS, $locality_aliases);
		
		$this->writeManifest($data, $cldr->version(), $geonames->updated_at);
		$this->embed($data);
		
		return $this->report;
	}
	
	/**
	 * @param array<string, array<string, string>> $previous
	 * @return array<string, array<string, string>>
	 */
	public function mergeRegions(array $previous, Cldr $cldr): array
	{
		$current = ['001' => ['kind' => Kind::World->value, 'name' => 'World', 'slug' => 'world']];
		
		foreach ($cldr->territories() as $code => $name) {
			if (in_array($code, static::NOT_COUNTRIES, true) || in_array($code, Geonames::TERRITORY_FILES, true)) {
				continue;
			}
			
			$current[$code] = ['kind' => Kind::Country->value, 'name' => $name];
			
			foreach ($cldr->children($code) as $key) {
				$current[Cldr::code($key)] = [
					'kind' => Kind::Subdivision->value,
					'name' => $cldr->subdivisionName($key) ?? Cldr::code($key),
				];
			}
		}
		
		$seed_slugs = array_column(static::readRows("{$this->root}/build/seed-slugs.csv", 'code'), 'slug', 'code');
		
		return $this->merge($previous, $current, function(string $code, array $row, array $rows) use ($seed_slugs) {
			$slug = $seed_slugs[$code] ?? Slug::make($row['name']);
			$parent = Kind::Subdivision->value === $row['kind'] ? substr($code, 0, 2) : '';
			$taken = array_filter($rows, fn(array $other) => $other['slug'] === $slug && $other['kind'] === $row['kind'] && str_starts_with($other['code'], $parent));
			
			return [] === $taken ? $slug : $slug.'-'.Slug::make(substr($code, strlen($parent) ? 3 : 0));
		});
	}
	
	/**
	 * @param array<int, array<string, mixed>> $places
	 * @return array<string, array<string, string>>
	 */
	public function mergeLocalities(array $previous, array $places): array
	{
		$rows = $previous;
		$by_geoname_id = array_column($previous, 'code', 'geoname_id');
		$seen = [];
		$new = [];
		
		foreach ($places as $place) {
			$code = $by_geoname_id[$place['id']] ?? null;
			
			if (null === $code) {
				$new[] = $place;
				continue;
			}
			
			$seen[$code] = true;
			$rows[$code] = [...$rows[$code], ...static::placeColumns($place), 'status' => Registry::ACTIVE];
		}
		
		// The first place to claim a key keeps it forever, so each name's claimant goes first. The
		// rest follow towns before sections, then the most populous.
		$claimants = [];
		
		foreach (static::groupByName($new) as $group) {
			$claimants[static::claimant($group)['id']] = true;
		}
		
		usort($new, fn(array $a, array $b) => [! isset($claimants[$a['id']]), $a['section'], $b['population'], $a['id']] <=> [! isset($claimants[$b['id']]), $b['section'], $a['population'], $b['id']]);
		
		$suffixed = [];
		
		foreach ($new as $place) {
			$base = static::baseKey($place);
			$keys = array_unique(array_filter([$base, $place['county'] ? "{$base}-{$place['county']}" : null, "{$base}-{$place['id']}"]));
			
			foreach ($keys as $key) {
				$code = "{$place['subdivision']}/{$key}";
				
				if (! isset($rows[$code])) {
					break;
				}
			}
			
			$rows[$code] = [
				'code' => $code,
				'kind' => Kind::Locality->value,
				...static::placeColumns($place),
				'slug' => $key,
				'geoname_id' => (string) $place['id'],
				'status' => Registry::ACTIVE,
				'replaced_by' => '',
			];
			
			$seen[$code] = true;
			
			if ($key !== $base) {
				$suffixed[] = [$code, $place['name'], $place['population']];
			}
		}
		
		foreach ($rows as $code => $row) {
			if (! isset($seen[$code])) {
				$rows[$code]['status'] = Registry::DEPRECATED;
			}
		}
		
		ksort($rows, SORT_STRING);
		
		usort($suffixed, fn(array $a, array $b) => [$b[2], $a[0]] <=> [$a[2], $b[0]]);
		$this->report['localities_added'] = count($new);
		$this->report['localities_deprecated'] = count($rows) - count($seen);
		$this->report['suffixed'] = $suffixed;
		
		return $rows;
	}
	
	/**
	 * GeoNames often lists one place twice, such as a township's town and the township itself, or a
	 * city section and a village of the same name on the same spot. Keep one of each pair: one
	 * already in the ledger, otherwise the most populous, carrying its twins' names and evidence.
	 */
	public function withoutTwins(array $places, array $previous): array
	{
		$issued = array_flip(array_column($previous, 'geoname_id'));
		$kept = [];
		$merged = 0;
		
		foreach (static::groupByName($places) as $group) {
			$clusters = [];
			
			foreach ($group as $place) {
				$near = array_keys(array_filter($clusters, fn(array $cluster) => [] !== array_filter($cluster, fn(array $other) => Geonames::distance($place['latitude'], $place['longitude'], $other['latitude'], $other['longitude']) <= static::TWIN_DISTANCE_KM)));
				$clusters[] = [$place, ...array_merge(...array_map(fn(int $index) => $clusters[$index], $near))];
				$clusters = array_values(array_diff_key($clusters, array_flip($near)));
			}
			
			foreach ($clusters as $cluster) {
				$previously_issued = array_filter($cluster, fn(array $place) => isset($issued[(string) $place['id']]));
				
				if ([] !== $previously_issued || 1 === count($cluster)) {
					array_push($kept, ...($previously_issued ?: $cluster));
					$merged += count($cluster) - count($previously_issued ?: $cluster);
					continue;
				}
				
				usort($cluster, fn(array $a, array $b) => [$b['population'], $a['section'], $b['postal_codes'], count($b['alternates']), $a['id']] <=> [$a['population'], $b['section'], $a['postal_codes'], count($a['alternates']), $b['id']]);
				
				$kept[] = [
					...$cluster[0],
					'alternates' => array_values(array_unique(array_merge(...array_column($cluster, 'alternates')))),
					'section' => ! in_array(false, array_column($cluster, 'section'), true),
					'seat' => min(array_column($cluster, 'seat')),
					'postal_codes' => array_sum(array_column($cluster, 'postal_codes')),
				];
				$merged += count($cluster) - 1;
			}
		}
		
		$this->report['twins_merged'] = $merged;
		
		return $kept;
	}
	
	/**
	 * The place that gets a name's plain key. Places with evidence that people use the name (a
	 * population or a postal code) come first, and towns before sections of a city. GeoNames
	 * populations are often stale or copied between same-named places, so among those within
	 * PEER_POPULATION_RATIO of the largest, seats, postal codes and alternate names decide.
	 */
	public static function claimant(array $group): array
	{
		$pool = array_filter($group, fn(array $place) => ! $place['section'] && ($place['population'] > 0 || $place['postal_codes'] > 0))
			?: array_filter($group, fn(array $place) => $place['section'])
			?: $group;
		
		$top = max(array_column($pool, 'population'));
		$peers = array_filter($pool, fn(array $place) => $place['population'] * static::PEER_POPULATION_RATIO >= $top);
		
		usort($peers, fn(array $a, array $b) => [$a['seat'], $b['postal_codes'], count($b['alternates']), $b['population'], $a['id']] <=> [$b['seat'], $a['postal_codes'], count($a['alternates']), $a['population'], $b['id']]);
		
		return $peers[0];
	}
	
	/** @return array<string, array<int, array<string, mixed>>> Places by subdivision and plain key */
	protected static function groupByName(array $places): array
	{
		$groups = [];
		
		foreach ($places as $place) {
			$groups[$place['subdivision'].'/'.static::baseKey($place)][] = $place;
		}
		
		return $groups;
	}
	
	protected static function baseKey(array $place): string
	{
		return Slug::make($place['name']) ?: Slug::make($place['ascii']) ?: (string) $place['id'];
	}
	
	/** @return array<int, array<string, string>> */
	public function regionAliases(Cldr $cldr, array $regions): array
	{
		$active = fn(string $code) => Registry::ACTIVE === ($regions[$code]['status'] ?? null);
		$fold = fn(string $code) => in_array($code, Geonames::TERRITORY_FILES, true) ? "US-{$code}" : $code;
		$aliases = [];
		
		$add = function(string $parent, ?string $alias, string $code) use (&$aliases, $active) {
			if ($active($code) && '' !== ($key = Slug::make($alias))) {
				$aliases["{$parent}\t{$key}\t{$code}"] = ['parent_code' => $parent, 'alias' => $key, 'code' => $code];
			}
		};
		
		// Territories are US subdivisions; their country codes and names are only ways to type them
		$territories = $cldr->territories();
		
		foreach (Geonames::TERRITORY_FILES as $territory) {
			$add('', $territory, "US-{$territory}");
			$add('', $territories[$territory], "US-{$territory}");
		}
		
		foreach ($cldr->territoryAlternateNames() as $code => $names) {
			foreach ($names as $name) {
				$add('', $name, $fold($code));
			}
		}
		
		foreach ($cldr->territoryAliases() as $alias => $replacement) {
			$add('', $alias, $fold($replacement));
		}
		
		foreach ($cldr->subdivisionAliases() as $key => $replacement) {
			$country = strtoupper(substr($key, 0, 2));
			$code = preg_match('/^[A-Z]{2}$/', $replacement) ? $fold($replacement) : Cldr::code($replacement);
			
			if ($active($country) && $code !== Cldr::code($key)) {
				$add($country, substr($key, 2), $code);
			}
		}
		
		// Codes and names below the first level resolve to their first-level parent
		foreach ($regions as $code => $row) {
			if (Kind::Subdivision->value !== $row['kind']) {
				continue;
			}
			
			foreach ($cldr->descendants(strtolower(str_replace('-', '', $code))) as $key) {
				$add(substr($code, 0, 2), substr($key, 2), $code);
				$add(substr($code, 0, 2), $cldr->subdivisionName($key), $code);
			}
		}
		
		foreach (static::readRows("{$this->root}/build/aliases.csv", null) as $row) {
			$active($row['code']) || throw new RuntimeException("Hand-kept alias points to unknown region {$row['code']}.");
			$add($row['parent_code'], $row['alias'], $row['code']);
		}
		
		// Drop aliases that only repeat what a region's own code, slug or name already says
		$keys = [];
		
		foreach ($regions as $code => $row) {
			$parent = Kind::Subdivision->value === $row['kind'] ? substr($code, 0, 2) : '';
			$own = Kind::Subdivision->value === $row['kind'] ? substr($code, 3) : $code;
			
			if (Registry::ACTIVE === $row['status']) {
				foreach ([$own, $row['slug'], $row['name']] as $key) {
					$keys[$parent."\t".Slug::make($key)] = true;
				}
			}
		}
		
		$aliases = array_filter($aliases, fn(array $alias) => ! isset($keys[$alias['parent_code']."\t".$alias['alias']]));
		ksort($aliases, SORT_STRING);
		
		return array_values($aliases);
	}
	
	/**
	 * GeoNames' ASCII and alternate names, in Latin script, as aliases within the subdivision.
	 *
	 * @return array<int, array<string, string>>
	 */
	public function localityAliases(array $places, array $localities): array
	{
		$codes = array_column(array_filter($localities, fn(array $row) => Registry::ACTIVE === $row['status']), 'code', 'geoname_id');
		$aliases = [];
		
		foreach ($places as $place) {
			$code = $codes[$place['id']];
			$own = Slug::make($place['name']);
			
			foreach ([$place['ascii'], ...$place['alternates']] as $alternate) {
				// Skip other scripts, short codes such as airport identifiers, and links
				if (
					! preg_match('/^[\p{Latin}\p{N}\s\'’.,\-()&]+$/u', $alternate)
					|| preg_match('/^[A-Z0-9]{2,5}$/', $alternate)
					|| mb_strlen($alternate) < 3
				) {
					continue;
				}
				
				$key = Slug::make($alternate);
				
				if ('' !== $key && $key !== $own) {
					$aliases["{$place['subdivision']}\t{$key}\t{$code}"] = ['parent_code' => $place['subdivision'], 'alias' => $key, 'code' => $code];
				}
			}
		}
		
		ksort($aliases, SORT_STRING);
		
		return array_values($aliases);
	}
	
	/** @return array<string, array<string, string>> */
	public static function readRows(string $path, ?string $key = 'code'): array
	{
		if (! file_exists($path)) {
			return [];
		}
		
		$rows = [];
		
		foreach (Registry::readCsv($path) as $row) {
			null === $key ? $rows[] = $row : $rows[$row[$key]] = $row;
		}
		
		return $rows;
	}
	
	public static function writeCsv(string $path, array $columns, array $rows): void
	{
		$handle = fopen($path, 'w');
		fputcsv($handle, $columns, eol: "\n", escape: '');
		
		foreach ($rows as $row) {
			fputcsv($handle, array_map(fn(string $column) => $row[$column], $columns), eol: "\n", escape: '');
		}
		
		fclose($handle);
	}
	
	/**
	 * Apply current source rows to the previous ledger: update names, activate what
	 * is present, deprecate what isn't, and give new rows a slug once.
	 *
	 * @param callable(string, array, array): string $slug
	 */
	protected function merge(array $previous, array $current, callable $slug): array
	{
		$rows = $previous;
		ksort($current, SORT_STRING);
		
		foreach ($current as $code => $row) {
			$code = (string) $code;
			
			if (isset($rows[$code])) {
				$rows[$code] = [...$rows[$code], 'name' => $row['name'], 'status' => Registry::ACTIVE];
				continue;
			}
			
			$rows[$code] = [
				'code' => $code,
				'kind' => $row['kind'],
				'name' => $row['name'],
				'slug' => $row['slug'] ?? $slug($code, $row, $rows),
				'geoname_id' => '',
				'population' => '',
				'latitude' => '',
				'longitude' => '',
				'status' => Registry::ACTIVE,
				'replaced_by' => '',
			];
		}
		
		foreach ($rows as $code => $row) {
			if (! isset($current[$code])) {
				$rows[$code]['status'] = Registry::DEPRECATED;
			}
		}
		
		ksort($rows, SORT_STRING);
		
		return $rows;
	}
	
	protected static function placeColumns(array $place): array
	{
		return [
			'name' => $place['name'],
			'population' => $place['population'] > 0 ? (string) $place['population'] : '',
			'latitude' => sprintf('%.5f', $place['latitude']),
			'longitude' => sprintf('%.5f', $place['longitude']),
		];
	}
	
	protected function writeManifest(string $data, string $cldr_version, string $geonames_updated_at): void
	{
		$registry = (new Registry())
			->load("{$data}/regions.csv", "{$data}/aliases.csv")
			->loadLocalities("{$data}/localities.csv", "{$data}/locality-aliases.csv");
		
		$files = [];
		
		foreach (['regions.csv', 'aliases.csv', 'localities.csv', 'locality-aliases.csv'] as $file) {
			$files[$file] = [
				'rows' => count(file("{$data}/{$file}")) - 1,
				'sha256' => hash_file('sha256', "{$data}/{$file}"),
			];
		}
		
		$manifest = [
			'sources' => ['cldr' => $cldr_version, 'geonames' => $geonames_updated_at],
			'files' => $files,
			'digests' => ['regions' => $registry->digest('regions'), 'localities' => $registry->digest('localities')],
		];
		
		file_put_contents("{$data}/manifest.json", json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
	}
	
	protected function embed(string $data): void
	{
		foreach (static::EMBED_DIRECTORIES as $directory) {
			@mkdir("{$this->root}/{$directory}", 0755, true);
			
			foreach (static::EMBEDDED_FILES as $file) {
				copy("{$data}/{$file}", "{$this->root}/{$directory}/{$file}");
			}
		}
	}
}
