<?php

namespace Glhd\Regions\Tests;

use Glhd\Regions\Exceptions\InvalidRegionCode;
use Glhd\Regions\Kind;
use Glhd\Regions\Laravel\AsRegion;
use Glhd\Regions\Laravel\Concerns\HasRegion;
use Glhd\Regions\Laravel\RegionRecord;
use Glhd\Regions\Laravel\RegionsServiceProvider;
use Glhd\Regions\Laravel\Rules\RegionCode;
use Glhd\Regions\Region;
use Glhd\Regions\Registry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class LaravelTest extends TestCase
{
	use RefreshDatabase;
	
	public static function queryFixtures(): iterable
	{
		$fixture = static::queryFixture();
		
		foreach ($fixture['cases'] as $index => $case) {
			yield "#{$index} {$case['op']} {$case['args']['code']}" => [$case['op'], $case['args']['code'], $case['expect']];
		}
	}
	
	public static function queryFixture(): array
	{
		return json_decode(file_get_contents(ConformanceTest::root().'/spec/fixtures/framework/queries.json'), true, flags: JSON_THROW_ON_ERROR);
	}
	
	protected function getPackageProviders($app): array
	{
		return [RegionsServiceProvider::class];
	}
	
	protected function setUp(): void
	{
		parent::setUp();
		
		Registry::setInstance(ConformanceTest::registry());
		
		Schema::create('places', function(Blueprint $table) {
			$table->id();
			$table->regionCode('region')->nullable();
			$table->foreign('region')->references('code')->on('regions');
		});
	}
	
	protected function tearDown(): void
	{
		Registry::setInstance(null);
		
		parent::tearDown();
	}
	
	#[DataProvider('queryFixtures')]
	public function test_query_fixture(string $op, string $code, array $expect): void
	{
		// Rows hold codes that may not be in the ledger, so they go in without the foreign key
		Schema::disableForeignKeyConstraints();
		DB::table('places')->insert(array_map(fn(?string $region) => ['region' => $region], static::queryFixture()['rows']));
		
		$query = match ($op) {
			'within' => Place::query()->withinRegion($code),
			'applies_to' => Place::query()->appliesToRegion($code),
		};
		
		// Read raw codes, since some fixture rows aren't regions the cast would accept
		$this->assertSame($expect, $query->orderBy('region')->toBase()->pluck('region')->all());
	}
	
	public function test_sync_loads_regions_and_aliases_and_never_deletes(): void
	{
		$this->artisan('regions:sync')->assertSuccessful();
		
		$this->assertSame('district-of-columbia', RegionRecord::find('US-DC')->slug);
		$this->assertSame(Kind::Subdivision, RegionRecord::find('US-PR')->kind);
		$this->assertTrue(DB::table('region_aliases')->where(['parent_code' => 'CA', 'alias' => 'nf', 'code' => 'CA-NL'])->exists());
		
		// A row the ledger no longer has stays, because other tables may point at it
		DB::table('regions')->insert(['code' => 'ZZ', 'kind' => 'country', 'name' => 'Gone', 'slug' => 'gone', 'status' => 'deprecated']);
		DB::table('regions')->where('code', 'US-PA')->update(['name' => 'Stale']);
		
		$this->artisan('regions:sync')->assertSuccessful();
		
		$this->assertTrue(RegionRecord::whereKey('ZZ')->exists());
		$this->assertSame('Pennsylvania', RegionRecord::find('US-PA')->name);
	}
	
	public function test_sync_loads_localities_only_when_they_match_the_manifest(): void
	{
		$directory = sys_get_temp_dir().'/regions-localities-'.getmypid();
		@mkdir($directory);
		copy(ConformanceTest::root().'/data/localities.csv', "{$directory}/localities.csv");
		file_put_contents("{$directory}/locality-aliases.csv", "parent_code,alias,code\n");
		
		$this->expectExceptionMessage("locality-aliases.csv doesn't match");
		$this->artisan('regions:sync', ['--localities' => $directory]);
	}
	
	public function test_cast_stores_codes_and_rejects_unknown_ones(): void
	{
		$this->artisan('regions:sync')->assertSuccessful();
		
		$place = Place::create(['region' => 'US-PA']);
		
		$this->assertSame('US-PA', DB::table('places')->value('region'));
		$this->assertTrue(Region::from('US-PA')->is($place->fresh()->region));
		$this->assertSame('US-PR', Place::create(['region' => Region::from('US-PR')])->fresh()->region->code);
		$this->assertNull(Place::create(['region' => null])->fresh()->region);
		
		$this->expectException(InvalidRegionCode::class);
		Place::create(['region' => 'us-pa']);
	}
	
	public function test_rule_accepts_known_codes_of_the_allowed_kinds(): void
	{
		$passes = fn(mixed $value, Kind ...$kinds) => Validator::make(['region' => $value], ['region' => [new RegionCode(...$kinds)]])->passes();
		
		$this->assertTrue($passes('US-PA'));
		$this->assertTrue($passes('US-PA/philadelphia', Kind::Locality));
		$this->assertFalse($passes('US-PA', Kind::Country));
		$this->assertFalse($passes('PR'));
		$this->assertFalse($passes(['US']));
	}
	
	public function test_route_binding_resolves_codes_in_any_case(): void
	{
		RegionsServiceProvider::bindRoute();
		Route::get('regions/{region}', fn(Region $region) => $region->code)->where('region', '.+')->middleware(SubstituteBindings::class);
		
		$this->get('regions/us-pa')->assertOk()->assertSeeText('US-PA');
		$this->get('regions/us-pa/Philadelphia')->assertOk()->assertSeeText('US-PA/philadelphia');
		$this->get('regions/us-zz')->assertNotFound();
	}
	
	public function test_request_region_reads_a_code_or_builds_one_from_address_parts(): void
	{
		$region = fn(array $input, ...$keys) => Request::create('/', 'POST', $input)->region(...$keys)?->code;
		
		$this->assertSame('US-PA/philadelphia', $region(['region' => 'us-pa/Philadelphia']));
		$this->assertSame('US-PA/philadelphia', $region(['country' => 'us', 'administrative_area' => 'Pennsylvania', 'locality' => 'Philadelphia']));
		$this->assertSame('US-PR', $region(['country' => 'PR']));
		$this->assertSame('CA-NL', $region(['country' => 'CA', 'administrative_area' => 'NF']));
		
		// A filled code wins over the parts, even when it isn't a region
		$this->assertSame('US-PA', $region(['region' => 'US-PA', 'country' => 'CA']));
		$this->assertNull($region(['region' => 'US-ZZ', 'country' => 'US']));
		
		$this->assertSame('US-NY', $region(['mailing' => ['state' => 'NY', 'country' => 'US']], null, 'mailing.country', 'mailing.state'));
		$this->assertSame('US', $region(['region' => 'CA', 'country' => 'US'], region: null, administrative_area: null));
		$this->assertNull($region(['region' => ['US'], 'country' => '']));
		$this->assertNull($region([]));
	}
}

class Place extends Model
{
	use HasRegion;
	
	public $timestamps = false;
	
	protected $guarded = [];
	
	protected function casts(): array
	{
		return ['region' => AsRegion::class];
	}
}
