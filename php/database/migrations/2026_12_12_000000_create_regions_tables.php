<?php

use Glhd\Regions\Region;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration {
	public function up(): void
	{
		Schema::create('regions', function(Blueprint $table) {
			$table->regionCode('code')->primary();
			$table->string('kind', 16);
			$table->string('name');
			$table->string('slug', Region::MAX_LENGTH);
			$table->unsignedBigInteger('geoname_id')->nullable()->unique();
			$table->unsignedBigInteger('population')->nullable();
			$table->decimal('latitude', 8, 5)->nullable();
			$table->decimal('longitude', 8, 5)->nullable();
			$table->string('status', 16)->index();
			$table->regionCode('replaced_by')->nullable();
			$table->timestamps();
		});
		
		Schema::create('region_aliases', function(Blueprint $table) {
			// Empty for aliases at the top level, so the key can include it
			$table->regionCode('parent_code');
			$table->regionCode('alias');
			$table->regionCode('code');
			$table->primary(['parent_code', 'alias', 'code']);
			$table->foreign('code')->references('code')->on('regions');
		});
	}
	
	public function down(): void
	{
		Schema::dropIfExists('region_aliases');
		Schema::dropIfExists('regions');
	}
};
