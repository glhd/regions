<?php

namespace Glhd\Regions;

/**
 * Turns raw address parts into the most specific region they name. Every step here
 * is specified in spec/api.md, because the Go and Rust ports must agree exactly.
 */
class Normalizer
{
	/** A candidate this close to the given coordinates wins over its namesakes */
	public const float NEAREST_KM = 50.0;
	
	/** Without coordinates, the most populous namesake wins only by this margin */
	public const int DOMINANT_POPULATION_FACTOR = 10;
	
	public const float EARTH_RADIUS_KM = 6371.0088;
	
	public const array LOCALITY_PREFIXES = [
		'st-' => 'saint-',
		'ste-' => 'sainte-',
		'mt-' => 'mount-',
		'ft-' => 'fort-',
		'n-' => 'north-',
		's-' => 'south-',
		'e-' => 'east-',
		'w-' => 'west-',
	];
	
	public const array LOCALITY_SUFFIXES = ['-township', '-twp'];
	
	public function __construct(
		public ?Registry $registry = null,
	) {
		$this->registry ??= Registry::instance();
	}
	
	public function normalize(
		?string $country,
		?string $administrative_area = null,
		?string $locality = null,
		?float $latitude = null,
		?float $longitude = null,
	): NormalizedRegion {
		$country = trim($country ?? '');
		$administrative_area = trim($administrative_area ?? '');
		$locality = trim($locality ?? '');
		$coordinates = null === $latitude || null === $longitude || (0.0 === $latitude && 0.0 === $longitude)
			? null
			: [$latitude, $longitude];
		
		if ('' === $country) {
			return new NormalizedRegion(null, FallbackReason::CountryMissing);
		}
		
		$top = $this->lookupVariants(null, $country);
		
		if (1 !== count($top) || Region::WORLD === $top[0]) {
			return new NormalizedRegion(null, FallbackReason::CountryNotFound);
		}
		
		$region = Region::from($top[0]);
		$hint = '';
		
		if (Kind::Country === $region->kind()) {
			if ('' === $administrative_area) {
				return new NormalizedRegion($region, FallbackReason::SubdivisionMissing);
			}
			
			$candidates = $this->lookupVariants($region->code, $administrative_area);
			
			if ([] === $candidates) {
				return new NormalizedRegion($region, FallbackReason::SubdivisionNotFound);
			}
			
			if (count($candidates) > 1) {
				return new NormalizedRegion($region, FallbackReason::SubdivisionAmbiguous);
			}
			
			$subdivision = Region::from($candidates[0]);
			
			// An alias can name a country: military mail resolves to `US`, Palau typed as a state to `PW`
			if (Kind::Subdivision !== $subdivision->kind()) {
				return new NormalizedRegion($subdivision, null);
			}
		} else {
			// The country field named a subdivision (a territory such as `PR`), so the
			// administrative area is either that same subdivision or a hint, like a municipality.
			$subdivision = $region;
			
			if ('' !== $administrative_area && ! $this->namesSubdivision($subdivision, $administrative_area)) {
				$hint = $administrative_area;
			}
		}
		
		if (! $this->registry->hasLocalities($subdivision->country()->code)) {
			return new NormalizedRegion($subdivision, FallbackReason::LocalitiesUnavailable);
		}
		
		if ('' === $locality && '' === $hint) {
			return new NormalizedRegion($subdivision, FallbackReason::LocalityMissing);
		}
		
		[$code, $reason] = $this->matchLocality($subdivision->code, $locality, $coordinates);
		
		if (FallbackReason::LocalityNotFound === $reason && '' !== $hint) {
			[$code, $reason] = $this->matchLocality($subdivision->code, $hint, $coordinates);
		}
		
		return null === $code
			? new NormalizedRegion($subdivision, $reason)
			: new NormalizedRegion(Region::from($code), null);
	}
	
	/** @return string[] */
	public function lookupVariants(?string $parent, string $text): array
	{
		foreach (static::textVariants($text) as $variant) {
			if ([] !== ($codes = $this->registry->lookup($parent, $variant))) {
				return $codes;
			}
		}
		
		return [];
	}
	
	/** @return string[] Locality keys to try, in order */
	public static function localityKeys(string $text): array
	{
		$text = static::removeParentheticals(explode(',', $text)[0]);
		$key = Slug::make($text);
		$stripped = $key;
		
		foreach (static::LOCALITY_SUFFIXES as $suffix) {
			if (str_ends_with($stripped, $suffix) && strlen($stripped) > strlen($suffix)) {
				$stripped = substr($stripped, 0, -strlen($suffix));
				break;
			}
		}
		
		$keys = [$key, static::expandPrefix($key), $stripped, static::expandPrefix($stripped)];
		
		return array_values(array_unique(array_filter($keys, fn(string $key) => '' !== $key)));
	}
	
	/** @return string[] Ways to read a country or administrative area, such as "TX 78734" or "South Carolina (SC)" */
	public static function textVariants(string $text): array
	{
		$variants = [$text, trim(preg_replace('/\d+/', '', static::removeParentheticals($text)))];
		
		if (preg_match('/\(([^)]*)\)/', $text, $matches)) {
			$variants[] = trim($matches[1]);
		}
		
		return array_values(array_unique(array_filter($variants, fn(string $variant) => '' !== $variant)));
	}
	
	public static function distanceKm(float $latitude1, float $longitude1, float $latitude2, float $longitude2): float
	{
		$d_latitude = deg2rad($latitude2 - $latitude1);
		$d_longitude = deg2rad($longitude2 - $longitude1);
		$a = sin($d_latitude / 2) ** 2 + cos(deg2rad($latitude1)) * cos(deg2rad($latitude2)) * sin($d_longitude / 2) ** 2;
		
		return 2 * static::EARTH_RADIUS_KM * asin(min(1.0, sqrt($a)));
	}
	
	protected function namesSubdivision(Region $subdivision, string $text): bool
	{
		return [$subdivision->code] === $this->lookupVariants($subdivision->country()->code, $text)
			|| [$subdivision->code] === $this->lookupVariants(null, $text);
	}
	
	/** @return array{0: ?string, 1: ?FallbackReason} */
	protected function matchLocality(string $subdivision, string $text, ?array $coordinates): array
	{
		$candidates = $this->localityCandidates($subdivision, $text);
		
		if ([] === $candidates) {
			return [null, FallbackReason::LocalityNotFound];
		}
		
		if (1 === count($candidates)) {
			return [$candidates[0], null];
		}
		
		$code = $this->pick($candidates, $coordinates);
		
		return null === $code ? [null, FallbackReason::LocalityAmbiguous] : [$code, null];
	}
	
	/** @return string[] */
	protected function localityCandidates(string $subdivision, string $text): array
	{
		$keys = static::localityKeys($text);
		
		foreach ([false, true] as $aliases) {
			foreach ($keys as $key) {
				if ([] !== ($codes = $this->registry->lookupLocality($subdivision, $key, $aliases))) {
					return $codes;
				}
			}
		}
		
		return [];
	}
	
	/** @param string[] $candidates Sorted by code */
	protected function pick(array $candidates, ?array $coordinates): ?string
	{
		$rows = array_map(fn(string $code) => $this->registry->row($code), $candidates);
		
		if (null !== $coordinates) {
			$nearest = null;
			$nearest_distance = INF;
			
			foreach ($rows as $row) {
				$distance = static::distanceKm($coordinates[0], $coordinates[1], (float) $row['latitude'], (float) $row['longitude']);
				
				if ($distance < $nearest_distance) {
					$nearest = $row['code'];
					$nearest_distance = $distance;
				}
			}
			
			if ($nearest_distance <= static::NEAREST_KM) {
				return $nearest;
			}
		}
		
		// Stable sort keeps code order among equal populations
		usort($rows, fn(array $a, array $b) => (int) $b['population'] <=> (int) $a['population']);
		
		$top = (int) $rows[0]['population'];
		$runner_up = (int) $rows[1]['population'];
		
		return $top > 0 && $top >= static::DOMINANT_POPULATION_FACTOR * $runner_up ? $rows[0]['code'] : null;
	}
	
	protected static function expandPrefix(string $key): string
	{
		foreach (static::LOCALITY_PREFIXES as $prefix => $expanded) {
			if (str_starts_with($key, $prefix)) {
				return $expanded.substr($key, strlen($prefix));
			}
		}
		
		return $key;
	}
	
	protected static function removeParentheticals(string $text): string
	{
		return trim(preg_replace('/\([^)]*\)?/', ' ', $text));
	}
}
