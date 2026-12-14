<?php

namespace Glhd\Regions;

use Glhd\Regions\Exceptions\InvalidRegionCode;
use Illuminate\Support\Collection;
use Illuminate\Support\Enumerable;
use Illuminate\Support\LazyCollection;
use JsonSerializable;
use Stringable;

/**
 * A region identified by its code: `001`, `US`, `US-PA` or `US-PA/philadelphia`.
 * The parent chain comes from the code itself, so a stored code needs no path.
 */
class Region implements Stringable, JsonSerializable
{
	public const string WORLD = '001';
	
	/** Room for the longest locality key plus a county and geoname id suffix */
	public const int MAX_LENGTH = 128;
	
	public const string PATTERN = '/^(?:001|[A-Z]{2}(?:-[A-Z0-9]{1,3}(?:\/[a-z0-9]+(?:-[a-z0-9]+)*)?)?)$/';
	
	protected function __construct(
		public string $code,
	) {
	}
	
	public static function from(Region|string $code): static
	{
		return static::tryFrom($code) ?? throw new InvalidRegionCode($code);
	}
	
	public static function tryFrom(Region|string|null $code): ?static
	{
		if ($code instanceof Region) {
			return new static($code->code);
		}
		
		if (null === $code || ! preg_match(static::PATTERN, $code)) {
			return null;
		}
		
		$registry = Registry::instance();
		
		if (Kind::Locality !== Kind::fromCode($code)) {
			return null === $registry->row($code) ? null : new static($code);
		}
		
		// Without locality data loaded, a well-formed locality under a known subdivision is accepted
		$subdivision = static::parentCode($code);
		$known = null !== $registry->row($subdivision)
			&& (! $registry->hasLocalities(substr($code, 0, 2)) || null !== $registry->row($code));
		
		return $known ? new static($code) : null;
	}
	
	public static function world(): static
	{
		return new static(static::WORLD);
	}
	
	public static function parentCode(string $code): ?string
	{
		return match (Kind::fromCode($code)) {
			Kind::World => null,
			Kind::Country => static::WORLD,
			Kind::Subdivision => substr($code, 0, 2),
			Kind::Locality => strstr($code, '/', true),
		};
	}
	
	public function kind(): Kind
	{
		return Kind::fromCode($this->code);
	}
	
	public function parent(): ?static
	{
		$parent = static::parentCode($this->code);
		
		return null === $parent ? null : new static($parent);
	}
	
	/** @return static[] Nearest first, ending with the world */
	public function ancestors(): array
	{
		$ancestors = [];
		
		for ($region = $this->parent(); null !== $region; $region = $region->parent()) {
			$ancestors[] = $region;
		}
		
		return $ancestors;
	}
	
	/** @return string[] This code and every ancestor's, for "what applies here" queries */
	public function selfAndAncestorCodes(): array
	{
		return [$this->code, ...array_map(fn(Region $region) => $region->code, $this->ancestors())];
	}
	
	/**
	 * The known regions directly below this one: countries under the world, subdivisions under
	 * a country, and localities under a subdivision when locality data is loaded. Localities
	 * run to thousands per subdivision, so they come lazily.
	 *
	 * @return Enumerable<int, static>
	 */
	public function children(): Enumerable
	{
		$children = function() {
			foreach (Registry::instance()->childCodes($this->code) as $code) {
				yield new static($code);
			}
		};
		
		return Kind::Subdivision === $this->kind()
			? LazyCollection::make($children)
			: Collection::make($children());
	}
	
	/** A region contains itself and everything below it */
	public function contains(Region|string $other): bool
	{
		$other = $other instanceof Region ? $other->code : $other;
		
		for ($code = $other; null !== $code; $code = static::parentCode($code)) {
			if ($code === $this->code) {
				return true;
			}
		}
		
		return false;
	}
	
	/**
	 * The LIKE pattern for strict descendants, used alongside an equality check.
	 * The separator is part of the pattern so `US-PA` never matches `US-PAX`.
	 */
	public function descendantPattern(): ?string
	{
		return match ($this->kind()) {
			Kind::Country => "{$this->code}-%",
			Kind::Subdivision => "{$this->code}/%",
			Kind::World, Kind::Locality => null,
		};
	}
	
	public function country(): ?static
	{
		return Kind::World === $this->kind() ? null : new static(substr($this->code, 0, 2));
	}
	
	public function name(): ?string
	{
		return Registry::instance()->row($this->code)['name'] ?? null;
	}
	
	public function slug(): ?string
	{
		return Kind::Locality === $this->kind()
			? substr(strstr($this->code, '/'), 1)
			: Registry::instance()->row($this->code)['slug'] ?? null;
	}
	
	public function is(Region|string|null $other): bool
	{
		return ($other instanceof Region ? $other->code : $other) === $this->code;
	}
	
	public function __toString(): string
	{
		return $this->code;
	}
	
	public function jsonSerialize(): string
	{
		return $this->code;
	}
}
