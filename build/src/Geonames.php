<?php

namespace Glhd\Regions\Build;

use Glhd\Regions\Slug;
use RuntimeException;
use SplFileObject;

/** Reads GeoNames place files (see build/fetch-sources.sh) into locality candidates */
class Geonames
{
	/** Abandoned, historical and religious features aren't localities */
	public const array EXCLUDED_FEATURE_CODES = ['PPLW', 'PPLQ', 'PPLH', 'PPLCH'];
	
	/**
	 * GeoNames files cities inside a larger one, such as Beverly Hills in Los Angeles,
	 * as sections of it. Only populated sections are kept, which drops most neighborhoods.
	 */
	public const string SECTION_FEATURE_CODE = 'PPLX';
	
	/** Capitals and administrative seats, most important first; every other place ranks after them */
	public const array SEAT_FEATURE_CODES = ['PPLC', 'PPLA', 'PPLA2', 'PPLA3', 'PPLA4'];
	
	/** GeoNames postal code files (in postal/), whose place names are what addresses use */
	public const array POSTAL_FILES = ['US.txt', 'CA_full.txt'];
	
	/** How far a postal code's coordinates may be from the place it names */
	public const float POSTAL_DISTANCE_KM = 25.0;
	
	/** Territories GeoNames files as countries, which we fold into US subdivisions */
	public const array TERRITORY_FILES = ['PR', 'GU', 'VI', 'AS', 'MP', 'UM'];
	
	public const array COUNTY_SUFFIXES = [
		' City and Borough',
		' Census Area',
		' County',
		' Parish',
		' Borough',
		' Municipality',
		' Municipio',
	];
	
	/** @var array<string, int> */
	public array $skipped = [];
	
	public string $updated_at = '';
	
	/** @var array<string, string>|null */
	protected ?array $admin1 = null;
	
	/** @var array<string, string>|null */
	protected ?array $admin2 = null;
	
	public function __construct(
		public string $path,
	) {
	}
	
	/**
	 * @param array<string, array<string, string>> $subdivisions Active subdivision rows by code
	 * @return array<int, array{id: int, name: string, ascii: string, alternates: string[], latitude: float, longitude: float, population: int, subdivision: string, county: string, section: bool, seat: int, postal_codes: int}>
	 */
	public function places(array $countries, array $subdivisions): array
	{
		$admin1_codes = $this->canadianAdmin1Codes($subdivisions);
		$places = [];
		
		foreach ([...$countries, ...static::TERRITORY_FILES] as $file) {
			$handle = new SplFileObject("{$this->path}/{$file}.txt");
			
			while (! $handle->eof()) {
				$line = rtrim((string) $handle->fgets(), "\n");
				
				if ('' === $line) {
					continue;
				}
				
				$columns = explode("\t", $line);
				
				if (
					'P' !== $columns[6]
					|| in_array($columns[7], static::EXCLUDED_FEATURE_CODES, true)
					|| (static::SECTION_FEATURE_CODE === $columns[7] && (int) $columns[14] <= 0)
				) {
					continue;
				}
				
				[$id, $name, $ascii, $alternates] = $columns;
				[$country_code, $admin1, $admin2, $population, $updated_at] = [$columns[8], $columns[10], $columns[11], $columns[14], $columns[18]];
				
				$this->updated_at = max($this->updated_at, $updated_at);
				
				$subdivision = match (true) {
					in_array($file, static::TERRITORY_FILES, true) => "US-{$file}",
					'CA' === $country_code => $admin1_codes[$admin1] ?? null,
					default => "{$country_code}-{$admin1}",
				};
				
				if (null === $subdivision || ! isset($subdivisions[$subdivision])) {
					$key = "{$country_code}.{$admin1}";
					$this->skipped[$key] = ($this->skipped[$key] ?? 0) + 1;
					continue;
				}
				
				// Territories have no counties; their admin1 is the municipality, which serves the same purpose
				$county = in_array($file, static::TERRITORY_FILES, true)
					? $this->admin1()["{$country_code}.{$admin1}"] ?? ''
					: $this->admin2()["{$country_code}.{$admin1}.{$admin2}"] ?? '';
				
				$places[] = [
					'id' => (int) $id,
					'name' => $name,
					'ascii' => $ascii,
					'alternates' => '' === $alternates ? [] : explode(',', $alternates),
					'latitude' => (float) $columns[4],
					'longitude' => (float) $columns[5],
					'population' => (int) $population,
					'subdivision' => $subdivision,
					'county' => static::countySlug($county),
					'section' => static::SECTION_FEATURE_CODE === $columns[7],
					'seat' => false === ($seat = array_search($columns[7], static::SEAT_FEATURE_CODES, true)) ? count(static::SEAT_FEATURE_CODES) : $seat,
					'postal_codes' => 0,
				];
			}
		}
		
		ksort($this->skipped);
		
		return $this->countPostalCodes($places);
	}
	
	/**
	 * Credit each postal code to the nearest place in its subdivision with the same name. A place
	 * that addresses name is one people mean, even when GeoNames has no population for it.
	 */
	public function countPostalCodes(array $places): array
	{
		$by_name = [];
		
		foreach ($places as $index => $place) {
			$by_name[$place['subdivision']."\t".Slug::make($place['name'])][] = $index;
		}
		
		foreach (static::POSTAL_FILES as $file) {
			$handle = new SplFileObject("{$this->path}/postal/{$file}");
			
			while (! $handle->eof()) {
				$columns = explode("\t", rtrim((string) $handle->fgets(), "\n"));
				
				if (count($columns) < 11 || '' === $columns[9]) {
					continue;
				}
				
				$nearest = null;
				$nearest_km = static::POSTAL_DISTANCE_KM;
				
				foreach ($by_name["{$columns[0]}-{$columns[4]}\t".Slug::make($columns[2])] ?? [] as $index) {
					$km = static::distance($places[$index]['latitude'], $places[$index]['longitude'], (float) $columns[9], (float) $columns[10]);
					
					if ($km <= $nearest_km) {
						[$nearest, $nearest_km] = [$index, $km];
					}
				}
				
				if (null !== $nearest) {
					$places[$nearest]['postal_codes']++;
				}
			}
		}
		
		return $places;
	}
	
	public static function distance(float $latitude, float $longitude, float $other_latitude, float $other_longitude): float
	{
		[$a, $b, $c, $d] = array_map(deg2rad(...), [$latitude, $longitude, $other_latitude, $other_longitude]);
		$h = sin(($c - $a) / 2) ** 2 + cos($a) * cos($c) * sin(($d - $b) / 2) ** 2;
		
		return 2 * 6371.0088 * asin(sqrt($h));
	}
	
	public static function countySlug(string $county): string
	{
		foreach (static::COUNTY_SUFFIXES as $suffix) {
			if (str_ends_with($county, $suffix)) {
				$county = substr($county, 0, -strlen($suffix));
				break;
			}
		}
		
		return Slug::make($county);
	}
	
	/** @return array<string, string> GeoNames' numeric Canadian admin1 code => ISO code, matched by name */
	protected function canadianAdmin1Codes(array $subdivisions): array
	{
		$by_name = [];
		
		foreach ($subdivisions as $code => $row) {
			if (str_starts_with($code, 'CA-')) {
				$by_name[Slug::make($row['name'])] = $code;
			}
		}
		
		$codes = [];
		
		foreach ($this->admin1() as $key => $name) {
			if (str_starts_with($key, 'CA.')) {
				$codes[substr($key, 3)] = $by_name[Slug::make($name)]
					?? throw new RuntimeException("No CLDR subdivision matches GeoNames' {$key} ({$name}).");
			}
		}
		
		return $codes;
	}
	
	/** @return array<string, string> */
	protected function admin1(): array
	{
		return $this->admin1 ??= static::readNames("{$this->path}/admin1CodesASCII.txt");
	}
	
	/** @return array<string, string> */
	protected function admin2(): array
	{
		return $this->admin2 ??= static::readNames("{$this->path}/admin2Codes.txt");
	}
	
	/** @return array<string, string> Code => ASCII name */
	protected static function readNames(string $path): array
	{
		$names = [];
		
		foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
			$columns = explode("\t", $line);
			$names[$columns[0]] = $columns[2];
		}
		
		return $names;
	}
}
