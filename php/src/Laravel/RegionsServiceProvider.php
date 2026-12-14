<?php

namespace Glhd\Regions\Laravel;

use Glhd\Regions\Laravel\Console\SyncRegionsCommand;
use Glhd\Regions\Normalizer;
use Glhd\Regions\Region;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class RegionsServiceProvider extends ServiceProvider
{
	public function boot(): void
	{
		$this->loadMigrationsFrom(dirname(__DIR__, 2).'/database/migrations');
		
		if ($this->app->runningInConsole()) {
			$this->commands([SyncRegionsCommand::class]);
		}
		
		// Region codes compare byte for byte, so `US-PA` never equals `us-pa` and prefix
		// queries can use the index. Foreign keys need the same collation on both sides.
		Blueprint::macro('regionCode', function(string $column = 'region'): ColumnDefinition {
			/** @var Blueprint $this */
			return RegionsServiceProvider::binary($this->string($column, Region::MAX_LENGTH), $this->connection->getDriverName());
		});
		
		Request::macro('region', function(
			?string $region = 'region',
			?string $country = 'country',
			?string $administrative_area = 'administrative_area',
			?string $locality = 'locality',
		): ?Region {
			/** @var Request $this */
			return RegionsServiceProvider::requestRegion($this, $region, $country, $administrative_area, $locality);
		});
	}
	
	/**
	 * The region named by request input, from a full code in the `$region` field or else from
	 * the address parts. Each argument is an input key; pass null to ignore that field.
	 */
	public static function requestRegion(
		Request $request,
		?string $region = 'region',
		?string $country = 'country',
		?string $administrative_area = 'administrative_area',
		?string $locality = 'locality',
	): ?Region {
		$input = fn(?string $key) => null !== $key && is_string($value = $request->input($key)) ? trim($value) : '';
		
		// A filled code field is the whole answer, so an invalid code never falls back to the parts
		if ('' !== ($code = $input($region))) {
			return static::routeRegion($code);
		}
		
		return (new Normalizer())->normalize($input($country), $input($administrative_area), $input($locality))->region;
	}
	
	/** Bind a route parameter to a region by its code, ignoring case outside the locality key */
	public static function bindRoute(string $parameter = 'region'): void
	{
		Route::bind($parameter, fn(string $value) => static::routeRegion($value) ?? abort(404));
	}
	
	public static function routeRegion(string $value): ?Region
	{
		[$prefix, $key] = array_pad(explode('/', $value, 2), 2, null);
		
		return Region::tryFrom(null === $key ? strtoupper($prefix) : strtoupper($prefix).'/'.strtolower($key));
	}
	
	public static function binary(ColumnDefinition $column, ?string $driver): ColumnDefinition
	{
		return match ($driver) {
			'mysql', 'mariadb' => $column->charset('ascii')->collation('ascii_bin'),
			'pgsql' => $column->collation('C'),
			'sqlsrv' => $column->collation('Latin1_General_BIN2'),
			default => $column,
		};
	}
}
