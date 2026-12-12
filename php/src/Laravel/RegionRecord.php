<?php

namespace Glhd\Regions\Laravel;

use Glhd\Regions\Kind;
use Glhd\Regions\Region;
use Illuminate\Database\Eloquent\Model;

/**
 * A row in the `regions` table. Use it to join or eager load names; use the Region
 * value object for everything else, since it needs no query.
 */
class RegionRecord extends Model
{
	protected $table = 'regions';
	
	protected $primaryKey = 'code';
	
	protected $keyType = 'string';
	
	public $incrementing = false;
	
	protected $guarded = [];
	
	public function region(): Region
	{
		return Region::from($this->code);
	}
	
	protected function casts(): array
	{
		return [
			'kind' => Kind::class,
			'population' => 'int',
			'latitude' => 'float',
			'longitude' => 'float',
		];
	}
}
