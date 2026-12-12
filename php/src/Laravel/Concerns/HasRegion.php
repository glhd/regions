<?php

namespace Glhd\Regions\Laravel\Concerns;

use Glhd\Regions\Kind;
use Glhd\Regions\Region;
use Illuminate\Database\Eloquent\Builder;

/**
 * Query scopes for a model with a region column (`region` unless the model sets
 * `$region_column`).
 */
trait HasRegion
{
	/** Rows in the region or anywhere below it: everything in the US, or in Pennsylvania */
	public function scopeWithinRegion(Builder $query, Region|string $region): void
	{
		$region = Region::from($region);
		$column = $query->qualifyColumn($this->regionColumn());
		
		// An unknown region (NULL) isn't anywhere, not even in the world
		if (Kind::World === $region->kind()) {
			$query->whereNotNull($column);
			return;
		}
		
		$query->where(function(Builder $query) use ($region, $column) {
			$query->where($column, $region->code);
			
			if (null !== ($pattern = $region->descendantPattern())) {
				$query->orWhere($column, 'like', $pattern);
			}
		});
	}
	
	/** Rows whose region covers the given one: rules for the world, the US, Pennsylvania or Philadelphia */
	public function scopeAppliesToRegion(Builder $query, Region|string $region): void
	{
		$query->whereIn($query->qualifyColumn($this->regionColumn()), Region::from($region)->selfAndAncestorCodes());
	}
	
	public function regionColumn(): string
	{
		return $this->region_column ?? 'region';
	}
}
