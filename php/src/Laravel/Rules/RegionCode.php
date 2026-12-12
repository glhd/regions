<?php

namespace Glhd\Regions\Laravel\Rules;

use Closure;
use Glhd\Regions\Kind;
use Glhd\Regions\Region;
use Illuminate\Contracts\Validation\ValidationRule;

/** Passes for a known region code, optionally limited to some kinds */
class RegionCode implements ValidationRule
{
	/** @var Kind[] */
	public array $kinds;
	
	public function __construct(Kind ...$kinds)
	{
		$this->kinds = $kinds;
	}
	
	public function validate(string $attribute, mixed $value, Closure $fail): void
	{
		$region = is_string($value) ? Region::tryFrom($value) : null;
		
		if (null === $region || ([] !== $this->kinds && ! in_array($region->kind(), $this->kinds, true))) {
			$fail('The :attribute must be a valid region.');
		}
	}
}
