<?php

namespace Glhd\Regions\Tests;

use Glhd\Regions\Build\LedgerBuilder;
use PHPUnit\Framework\TestCase;

/** Locality keys are permanent, so the rules that issue them are tested directly */
class LedgerBuilderTest extends TestCase
{
	public function test_towns_claim_a_name_before_sections_and_then_by_population(): void
	{
		$rows = $this->builder()->mergeLocalities([], [
			$this->place(1, 'Chatham', 31392, 'cook', section: true),
			$this->place(2, 'Chatham', 12351, 'sangamon'),
			$this->place(3, 'Chatham', 40, 'menard'),
			$this->place(4, 'Chatham', 40, 'menard'),
		]);
		
		$this->assertSame([
			'US-IL/chatham' => '2',
			'US-IL/chatham-4' => '4',
			'US-IL/chatham-cook' => '1',
			'US-IL/chatham-menard' => '3',
		], array_column($rows, 'geoname_id', 'code'));
	}
	
	public function test_issued_keys_survive_bigger_newcomers_and_disappearing_places(): void
	{
		$builder = $this->builder();
		$first = $builder->mergeLocalities([], [$this->place(10, 'Spring Hill', 160, 'santa-rosa')]);
		
		$second = $builder->mergeLocalities($first, [$this->place(11, 'Spring Hill', 98621, 'hernando')]);
		
		$this->assertSame('10', $second['US-IL/spring-hill']['geoname_id']);
		$this->assertSame('deprecated', $second['US-IL/spring-hill']['status']);
		$this->assertSame('11', $second['US-IL/spring-hill-hernando']['geoname_id']);
		$this->assertSame('active', $second['US-IL/spring-hill-hernando']['status']);
	}
	
	protected function builder(): LedgerBuilder
	{
		return new LedgerBuilder(sys_get_temp_dir(), ConformanceTest::root());
	}
	
	protected function place(int $id, string $name, int $population, string $county, bool $section = false): array
	{
		return [
			'id' => $id,
			'name' => $name,
			'ascii' => $name,
			'alternates' => [],
			'latitude' => 40.0,
			'longitude' => -89.0,
			'population' => $population,
			'subdivision' => 'US-IL',
			'county' => $county,
			'section' => $section,
		];
	}
}
