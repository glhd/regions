<?php

namespace Glhd\Regions\Tests;

use Glhd\Regions\Normalizer;
use Glhd\Regions\Region;
use Glhd\Regions\Registry;
use Glhd\Regions\Slug;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Runs the shared fixtures in spec/fixtures, which the Go and Rust packages also run */
class ConformanceTest extends TestCase
{
	protected static ?Registry $registry = null;
	
	public static function registry(): Registry
	{
		return static::$registry ??= Registry::embedded()->loadLocalities(
			static::root().'/data/localities.csv',
			static::root().'/data/locality-aliases.csv',
		);
	}
	
	public static function root(): string
	{
		return dirname(__DIR__, 2);
	}
	
	public static function fixtures(): iterable
	{
		foreach (glob(static::root().'/spec/fixtures/*.json') as $path) {
			$fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
			
			foreach ($fixture['cases'] as $index => $case) {
				yield basename($path, '.json')." #{$index} {$case['op']}" => [$case['op'], $case['args'], $case['expect']];
			}
		}
	}
	
	protected function setUp(): void
	{
		Registry::setInstance(static::registry());
	}
	
	protected function tearDown(): void
	{
		Registry::setInstance(null);
	}
	
	#[DataProvider('fixtures')]
	public function test_fixture(string $op, array $args, mixed $expect): void
	{
		$this->assertSame($expect, $this->perform($op, $args), json_encode($args, JSON_UNESCAPED_UNICODE));
	}
	
	public function test_loaded_data_matches_the_manifest_digests(): void
	{
		$manifest = json_decode(file_get_contents(static::root().'/data/manifest.json'), true);
		
		$this->assertSame($manifest['digests']['regions'], static::registry()->digest('regions'));
		$this->assertSame($manifest['digests']['localities'], static::registry()->digest('localities'));
	}
	
	protected function perform(string $op, array $args): mixed
	{
		$region = fn() => Region::from($args['code']);
		$codes = fn(array $regions) => array_map(fn(Region $region) => $region->code, $regions);
		
		return match ($op) {
			'slugify' => Slug::make($args['input']),
			'parse' => ($parsed = Region::tryFrom($args['code'])) ? ['code' => $parsed->code, 'kind' => $parsed->kind()->value] : null,
			'parent' => $region()->parent()?->code,
			'ancestors' => $codes($region()->ancestors()),
			'self_and_ancestors' => $region()->selfAndAncestorCodes(),
			'contains' => $region()->contains($args['other']),
			'country' => $region()->country()?->code,
			'descendant_pattern' => $region()->descendantPattern(),
			'name' => $region()->name(),
			'slug' => $region()->slug(),
			'children' => $region()->children()->map(fn(Region $child) => $child->code)->values()->all(),
			'has_child' => $region()->children()->contains(fn(Region $child) => $child->is($args['other'])),
			'resolve' => static::registry()->lookup($args['parent'], $args['input']),
			'normalize' => $this->normalize($args),
			default => $this->fail("The PHP runner has no mapping for the '{$op}' operation."),
		};
	}
	
	protected function normalize(array $args): array
	{
		$result = (new Normalizer(static::registry()))->normalize(
			$args['country'] ?? null,
			$args['administrative_area'] ?? null,
			$args['locality'] ?? null,
			isset($args['latitude']) ? (float) $args['latitude'] : null,
			isset($args['longitude']) ? (float) $args['longitude'] : null,
		);
		
		return ['region' => $result->region?->code, 'reason' => $result->reason?->value];
	}
}
