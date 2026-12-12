<?php

namespace Glhd\Regions;

enum Kind: string
{
	case World = 'world';
	
	case Country = 'country';
	
	case Subdivision = 'subdivision';
	
	case Locality = 'locality';
	
	public static function fromCode(string $code): self
	{
		return match (true) {
			Region::WORLD === $code => self::World,
			str_contains($code, '/') => self::Locality,
			str_contains($code, '-') => self::Subdivision,
			default => self::Country,
		};
	}
}
