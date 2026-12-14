<?php

namespace Glhd\Regions\Tests;

use Glhd\Regions\Build\LedgerBuilder;
use PHPUnit\Framework\TestCase;

/** Locality keys are permanent, so the rules that issue them are tested directly */
class LedgerBuilderTest extends TestCase
{
	public function test_towns_with_evidence_claim_a_name_before_sections_and_then_by_population(): void
	{
		$rows = $this->builder()->mergeLocalities([], [
			$this->place(1, 'Chatham', 31392, 'cook', latitude: 41.7, section: true),
			$this->place(2, 'Chatham', 12351, 'sangamon', latitude: 39.7),
			$this->place(3, 'Chatham', 40, 'menard', latitude: 40.0),
			$this->place(4, 'Chatham', 40, 'menard', latitude: 40.3),
			$this->place(5, 'Elmhurst', 0, 'kane', latitude: 41.9),
			$this->place(6, 'Elmhurst', 113364, 'cook', latitude: 41.7, section: true),
		]);
		
		$this->assertSame([
			'US-IL/chatham' => '2',
			'US-IL/chatham-4' => '4',
			'US-IL/chatham-cook' => '1',
			'US-IL/chatham-menard' => '3',
			'US-IL/elmhurst' => '6',
			'US-IL/elmhurst-kane' => '5',
		], array_column($rows, 'geoname_id', 'code'));
	}
	
	public function test_prominence_decides_between_places_of_similar_population(): void
	{
		$rows = $this->builder()->mergeLocalities([], [
			$this->place(1, 'Florence', 4426, 'camden', latitude: 39.7),
			$this->place(2, 'Florence', 4426, 'burlington', latitude: 40.1, postal_codes: 1),
			$this->place(3, 'Geneva', 6447, 'fairfield', latitude: 39.7),
			$this->place(4, 'Geneva', 6051, 'ashtabula', latitude: 41.8, alternates: ['Geneva-on-the-Lake', 'Genf']),
			$this->place(5, 'Holly Springs', 7901, 'marion', latitude: 31.1, alternates: ['Holly Spgs']),
			$this->place(6, 'Holly Springs', 7610, 'marshall', latitude: 34.8, seat: 2),
			$this->place(7, 'Shiloh', 11272, 'montgomery', latitude: 39.8),
			$this->place(8, 'Shiloh', 630, 'richland', latitude: 40.9, postal_codes: 1, seat: 2),
		]);
		
		$this->assertSame('2', $rows['US-IL/florence']['geoname_id']);
		$this->assertSame('4', $rows['US-IL/geneva']['geoname_id']);
		$this->assertSame('6', $rows['US-IL/holly-springs']['geoname_id']);
		$this->assertSame('7', $rows['US-IL/shiloh']['geoname_id']);
	}
	
	public function test_a_place_listed_twice_becomes_one_locality_unless_both_were_issued(): void
	{
		$builder = $this->builder();
		$twins = [
			$this->place(1, 'Penn Hills', 0, 'allegheny', latitude: 40.476, alternates: ['Penn Hills Township']),
			$this->place(2, 'Penn Hills', 44610, 'allegheny', latitude: 40.501, section: true),
			$this->place(3, 'Penn Hills', 900, 'clearfield', latitude: 41.0),
		];
		
		$rows = $builder->mergeLocalities([], $builder->withoutTwins($twins, []));
		
		$this->assertSame(['US-IL/penn-hills' => '2', 'US-IL/penn-hills-clearfield' => '3'], array_column($rows, 'geoname_id', 'code'));
		$this->assertSame(1, $builder->report['twins_merged']);
		
		$issued = $builder->mergeLocalities([], $twins);
		$this->assertCount(3, $builder->withoutTwins($twins, $issued));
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
	
	protected function place(
		int $id,
		string $name,
		int $population,
		string $county,
		float $latitude = 40.0,
		bool $section = false,
		int $postal_codes = 0,
		int $seat = 5,
		array $alternates = [],
	): array {
		return [
			'id' => $id,
			'name' => $name,
			'ascii' => $name,
			'alternates' => $alternates,
			'latitude' => $latitude,
			'longitude' => -89.0,
			'population' => $population,
			'subdivision' => 'US-IL',
			'county' => $county,
			'section' => $section,
			'seat' => $seat,
			'postal_codes' => $postal_codes,
		];
	}
}
