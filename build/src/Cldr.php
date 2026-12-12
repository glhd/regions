<?php

namespace Glhd\Regions\Build;

use RuntimeException;

/** Reads the CLDR JSON files the build needs (see build/fetch-sources.sh) */
class Cldr
{
	/** @var array<string, mixed> */
	protected array $cache = [];
	
	public function __construct(
		public string $path,
	) {
	}
	
	public function version(): string
	{
		return $this->json('aliases.json')['supplemental']['version']['_cldrVersion'];
	}
	
	/** @return array<string, string> Two-letter territory code => English name */
	public function territories(): array
	{
		return array_filter(
			$this->json('territories-en.json')['main']['en']['localeDisplayNames']['territories'],
			fn(string $code) => 1 === preg_match('/^[A-Z]{2}$/', $code),
			ARRAY_FILTER_USE_KEY,
		);
	}
	
	/** @return array<string, string[]> Territory code => alternate names such as "UK" */
	public function territoryAlternateNames(): array
	{
		$names = [];
		
		foreach ($this->json('territories-en.json')['main']['en']['localeDisplayNames']['territories'] as $key => $name) {
			if (preg_match('/^([A-Z]{2})-alt-/', $key, $matches)) {
				$names[$matches[1]][] = $name;
			}
		}
		
		return $names;
	}
	
	/** @return string[] Lowercase CLDR subdivision keys directly inside a country or subdivision */
	public function children(string $key): array
	{
		return $this->json('subdivisionContainment.json')['supplemental']['subdivisionContainment'][$key]['_contains'] ?? [];
	}
	
	/** @return string[] Every key below a subdivision, at any depth */
	public function descendants(string $key): array
	{
		$descendants = [];
		
		foreach ($this->children($key) as $child) {
			array_push($descendants, $child, ...$this->descendants($child));
		}
		
		return $descendants;
	}
	
	public function subdivisionName(string $key): ?string
	{
		return $this->json('subdivisions-en.json')['subdivisions']['localeDisplayNames']['subdivisions'][$key] ?? null;
	}
	
	/** @return array<string, string> Deprecated or overlong territory code => its single replacement */
	public function territoryAliases(): array
	{
		return $this->singleReplacements('territoryAlias');
	}
	
	/** @return array<string, string> Deprecated subdivision key => its single replacement */
	public function subdivisionAliases(): array
	{
		return $this->singleReplacements('subdivisionAlias');
	}
	
	/** Convert a CLDR subdivision key such as `uspa` to its ISO 3166-2 code `US-PA` */
	public static function code(string $key): string
	{
		return strtoupper(substr($key, 0, 2)).'-'.strtoupper(substr($key, 2));
	}
	
	/** @return array<string, string> */
	protected function singleReplacements(string $type): array
	{
		$replacements = [];
		
		foreach ($this->json('aliases.json')['supplemental']['metadata']['alias'][$type] as $key => $alias) {
			// Codes that split into several (SU, YU, AN) can't be resolved to one region
			if (! str_contains($alias['_replacement'], ' ')) {
				$replacements[(string) $key] = $alias['_replacement'];
			}
		}
		
		return $replacements;
	}
	
	protected function json(string $file): array
	{
		return $this->cache[$file] ??= json_decode(
			file_get_contents("{$this->path}/{$file}") ?: throw new RuntimeException("Missing CLDR file {$file}"),
			true,
			flags: JSON_THROW_ON_ERROR,
		);
	}
}
