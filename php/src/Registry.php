<?php

namespace Glhd\Regions;

use RuntimeException;

/**
 * Region data loaded from the ledger. Countries, subdivisions and their aliases are
 * embedded in the package. Localities are large, so they load only on request.
 */
class Registry
{
	public const string ACTIVE = 'active';
	
	public const string DEPRECATED = 'deprecated';
	
	protected static ?Registry $instance = null;
	
	/** @var array<string, array<string, string>> World, countries and subdivisions by code */
	public array $regions = [];
	
	/** @var array<string, array<string, string>> */
	public array $localities = [];
	
	/** @var array<string, array<string, string>> */
	public array $aliases = [];
	
	/** @var array<string, array<string, string>> */
	public array $locality_aliases = [];
	
	/** @var array<string, array<string, array<string, true>>> parent => key => codes */
	protected array $region_keys = [];
	
	/** @var array<string, array<string, array<string, true>>> parent => key => codes */
	protected array $alias_keys = [];
	
	/** @var array<string, array<string, array<string, true>>> subdivision => key => codes */
	protected array $locality_keys = [];
	
	/** @var array<string, array<string, array<string, true>>> subdivision => key => codes */
	protected array $locality_alias_keys = [];
	
	/** @var array<string, true> Countries and subdivisions with locality data */
	protected array $locality_regions = [];
	
	public static function instance(): static
	{
		return static::$instance ??= static::embedded();
	}
	
	public static function setInstance(?Registry $registry): void
	{
		static::$instance = $registry;
	}
	
	public static function embedded(): static
	{
		return (new static())->load(static::embeddedPath('regions.csv'), static::embeddedPath('aliases.csv'));
	}
	
	public static function embeddedPath(string $file): string
	{
		return dirname(__DIR__)."/resources/data/{$file}";
	}
	
	/** @return iterable<array<string, string>> */
	public static function readCsv(string $path): iterable
	{
		$handle = @fopen($path, 'r');
		
		if (false === $handle) {
			throw new RuntimeException("Unable to read region data from '{$path}'.");
		}
		
		$header = fgetcsv($handle, escape: '');
		
		while (false !== ($row = fgetcsv($handle, escape: ''))) {
			if ([null] !== $row) {
				yield array_combine($header, $row);
			}
		}
		
		fclose($handle);
	}
	
	public function load(string $regions_path, string $aliases_path): static
	{
		foreach (static::readCsv($regions_path) as $row) {
			$this->regions[$row['code']] = $row;
			
			if (static::ACTIVE !== $row['status']) {
				continue;
			}
			
			$parent = Region::parentCode($row['code']) ?? '';
			$parent = Region::WORLD === $parent ? '' : $parent;
			$own_key = Kind::Subdivision->value === $row['kind']
				? substr($row['code'], 3)
				: $row['code'];
			
			foreach ([$own_key, $row['slug'], $row['name']] as $key) {
				$this->addKey($this->region_keys, $parent, Slug::make($key), $row['code']);
			}
		}
		
		foreach (static::readCsv($aliases_path) as $row) {
			$this->aliases[] = $row;
			$this->addKey($this->alias_keys, $row['parent_code'], $row['alias'], $row['code']);
		}
		
		return $this;
	}
	
	public function loadLocalities(string $localities_path, ?string $aliases_path = null): static
	{
		foreach (static::readCsv($localities_path) as $row) {
			$this->localities[$row['code']] = $row;
			
			if (static::ACTIVE !== $row['status']) {
				continue;
			}
			
			$subdivision = Region::parentCode($row['code']);
			$this->locality_regions[substr($row['code'], 0, 2)] = true;
			$this->locality_regions[$subdivision] = true;
			$this->addKey($this->locality_keys, $subdivision, Slug::make($row['name']), $row['code']);
		}
		
		if (null !== $aliases_path) {
			foreach (static::readCsv($aliases_path) as $row) {
				$this->locality_aliases[] = $row;
				$this->addKey($this->locality_alias_keys, $row['parent_code'], $row['alias'], $row['code']);
			}
		}
		
		return $this;
	}
	
	/** @return array<string, string>|null */
	public function row(string $code): ?array
	{
		return $this->regions[$code] ?? $this->localities[$code] ?? null;
	}
	
	/**
	 * Codes of the active regions directly below a code, in code order: countries under the
	 * world, subdivisions under a country, and loaded localities under a subdivision.
	 *
	 * @return iterable<string>
	 */
	public function childCodes(string $code): iterable
	{
		[$rows, $prefix] = match (Kind::fromCode($code)) {
			Kind::World => [$this->regions, null],
			Kind::Country => [$this->regions, "{$code}-"],
			Kind::Subdivision => [$this->localities, "{$code}/"],
			Kind::Locality => [[], null],
		};
		
		foreach ($rows as $child => $row) {
			$child = (string) $child;
			$is_child = null === $prefix ? Kind::Country->value === $row['kind'] : str_starts_with($child, $prefix);
			
			if ($is_child && static::ACTIVE === $row['status']) {
				yield $child;
			}
		}
	}
	
	/** Whether locality data is loaded for a country or a subdivision */
	public function hasLocalities(string $code): bool
	{
		return isset($this->locality_regions[$code]);
	}
	
	/**
	 * Codes a piece of text names directly under a parent (null for the top level):
	 * a code, slug or name first, then an alias.
	 *
	 * @return string[]
	 */
	public function lookup(?string $parent, string $text): array
	{
		$key = Slug::make($text);
		$parent ??= '';
		
		return static::codes($this->region_keys[$parent][$key] ?? $this->alias_keys[$parent][$key] ?? []);
	}
	
	/** @return string[] */
	public function lookupLocality(string $subdivision, string $key, bool $aliases = false): array
	{
		return static::codes($aliases
			? $this->locality_alias_keys[$subdivision][$key] ?? []
			: $this->locality_keys[$subdivision][$key] ?? []);
	}
	
	/** Canonical hash of what was loaded, which every implementation must reproduce */
	public function digest(string $set): string
	{
		[$rows, $aliases, $prefix] = 'localities' === $set
			? [$this->localities, $this->locality_aliases, 'L']
			: [$this->regions, $this->aliases, 'R'];
		
		ksort($rows, SORT_STRING);
		
		$lines = array_map(
			fn(array $row) => implode("\t", [$prefix, $row['code'], $row['kind'], $row['name'], $row['slug'], $row['geoname_id'], $row['status']])."\n",
			$rows,
		);
		
		$alias_lines = array_map(fn(array $row) => "A\t{$row['parent_code']}\t{$row['alias']}\t{$row['code']}\n", $aliases);
		sort($alias_lines, SORT_STRING);
		
		return hash('sha256', implode('', $lines).implode('', $alias_lines));
	}
	
	protected function addKey(array &$index, string $parent, string $key, string $code): void
	{
		if ('' !== $key) {
			$index[$parent][$key][$code] = true;
		}
	}
	
	/** @return string[] */
	protected static function codes(array $set): array
	{
		$codes = array_map('strval', array_keys($set));
		sort($codes, SORT_STRING);
		
		return $codes;
	}
}
