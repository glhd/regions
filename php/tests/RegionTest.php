<?php

namespace Glhd\Regions\Tests;

use Glhd\Regions\Region;
use Glhd\Regions\Registry;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;
use PHPUnit\Framework\TestCase;

/** Behavior that isn't in the shared fixtures yet, because only PHP implements it */
class RegionTest extends TestCase
{
	protected function tearDown(): void
	{
		Registry::setInstance(null);
		
		parent::tearDown();
	}
	
	public function test_children_lists_countries_subdivisions_and_loaded_localities(): void
	{
		Registry::setInstance(ConformanceTest::registry());
		
		$countries = Region::world()->children();
		$this->assertInstanceOf(Collection::class, $countries);
		$this->assertContains('US', $countries->map->code);
		$this->assertContains('PW', $countries->map->code);
		$this->assertNotContains('US-PR', $countries->map->code);
		$this->assertNotContains('001', $countries->map->code);
		
		$subdivisions = Region::from('US')->children();
		$this->assertInstanceOf(Collection::class, $subdivisions);
		$this->assertCount(57, $subdivisions);
		$this->assertContains('US-PR', $subdivisions->map->code);
		$this->assertSame('US-AK', $subdivisions->first()->code);
		
		$localities = Region::from('US-PA')->children();
		$this->assertInstanceOf(LazyCollection::class, $localities);
		$this->assertTrue($localities->contains(fn(Region $region) => $region->is('US-PA/philadelphia')));
		$this->assertTrue($localities->every(fn(Region $region) => $region->parent()->is('US-PA')));
		
		$this->assertTrue(Region::from('US-PA/philadelphia')->children()->isEmpty());
	}
	
	public function test_children_skip_deprecated_regions_and_are_empty_without_locality_data(): void
	{
		$dir = sys_get_temp_dir().'/regions-'.uniqid();
		mkdir($dir);
		$header = "code,kind,name,slug,geoname_id,population,latitude,longitude,status,replaced_by\n";
		file_put_contents("{$dir}/regions.csv", $header
			."001,world,World,world,,,,,active,\n"
			."XA,country,Alpha,alpha,,,,,active,\n"
			."XA-1,subdivision,One,one,,,,,active,\n"
			."XA-2,subdivision,Two,two,,,,,deprecated,XA-1\n"
			."XB,country,Beta,beta,,,,,deprecated,\n");
		file_put_contents("{$dir}/aliases.csv", "parent_code,alias,code\n");
		file_put_contents("{$dir}/localities.csv", $header
			."XA-1/old,locality,Old,old,1,10,0,0,deprecated,XA-1/new\n"
			."XA-1/new,locality,New,new,2,10,0,0,active,\n");
		
		Registry::setInstance((new Registry())->load("{$dir}/regions.csv", "{$dir}/aliases.csv"));
		$this->assertSame(['XA'], Region::world()->children()->map->code->all());
		$this->assertSame(['XA-1'], Region::from('XA')->children()->map->code->all());
		$this->assertSame([], Region::from('XA-1')->children()->all());
		
		Registry::instance()->loadLocalities("{$dir}/localities.csv");
		$this->assertSame(['XA-1/new'], Region::from('XA-1')->children()->map->code->values()->all());
		
		array_map('unlink', glob("{$dir}/*"));
		rmdir($dir);
	}
}
