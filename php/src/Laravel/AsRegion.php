<?php

namespace Glhd\Regions\Laravel;

use Glhd\Regions\Region;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/** @implements CastsAttributes<Region|null, Region|string|null> */
class AsRegion implements CastsAttributes
{
	public function get(Model $model, string $key, mixed $value, array $attributes): ?Region
	{
		return null === $value ? null : Region::tryFrom($value);
	}
	
	public function set(Model $model, string $key, mixed $value, array $attributes): ?string
	{
		return null === $value ? null : Region::from($value)->code;
	}
}
