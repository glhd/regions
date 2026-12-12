<?php

namespace Glhd\Regions\Laravel;

use Glhd\Regions\Laravel\Console\SyncRegionsCommand;
use Glhd\Regions\Region;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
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
