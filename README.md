# glhd/regions

Stable codes and URL slugs for the world, its countries, their first-level subdivisions,
and the cities and towns of the US and Canada, with the same API in PHP, Go, Rust and TypeScript.

| Kind | Example |
|---|---|
| World | `001` |
| Country | `US` |
| Subdivision | `US-PA`, `US-PR`, `CA-QC` |
| Locality | `US-PA/philadelphia` |

A code carries its own ancestry (`US-PA/philadelphia` → `US-PA` → `US` → `001`), so a model
stores one code and queries any level. **An issued code and its slug never change.** The data
build only adds codes or marks them deprecated, and CI fails any change that would break one.

## Packages

| Language | Package | Directory |
|---|---|---|
| PHP (with a Laravel layer) | `glhd/regions` | `php/` |
| Go | `github.com/glhd/regions/go` | `go/` |
| Rust | `glhd-regions` | `rust/` |
| TypeScript (browser and server) | `@glhd/regions` | `ts/` |

Every package embeds countries, subdivisions and aliases. Localities are about 25 MB, so they
ship as `localities.csv` and `locality-aliases.csv` in each release and load on request.

## PHP

```php
use Glhd\Regions\Normalizer;
use Glhd\Regions\Region;

$region = Region::from('US-PA/philadelphia');
$region->parent();               // US-PA
$region->contains('US-PA');      // false
Region::from('US')->contains($region); // true

// Turn what a person typed into the most specific region it names
$result = (new Normalizer())->normalize('PR', 'SAN JUAN', 'San Juan');
$result->region;  // US-PR/san-juan
$result->reason;  // null, or why it stopped at a subdivision or country
```

In Laravel, `php artisan regions:sync` loads the data into `regions` and `region_aliases`
(add `--localities=dir` for localities). Then:

```php
Schema::table('listings', fn(Blueprint $table) => $table->regionCode('region')->nullable());

class Listing extends Model
{
	use HasRegion;

	protected function casts(): array
	{
		return ['region' => AsRegion::class];
	}
}

Listing::withinRegion('US-PA')->get();          // Pennsylvania and every place in it
Requirement::query()->appliesToRegion('US-PA/philadelphia')->get(); // rules for Philadelphia, PA, US or the world

Region::from('US')->children();               // the 57 US subdivisions, territories included

// A code from the `region` field, or else the normalized `country`, `administrative_area` and `locality` fields
$request->region();
$request->region(null, 'mailing.country', 'mailing.state', 'mailing.city');
```

## TypeScript

The package has no runtime dependencies and no Node built-ins, so it runs as-is in a browser.
Countries, subdivisions and aliases are embedded (about 250 KB before compression).

```ts
import { normalize, Region } from '@glhd/regions'

Region.from('US-PA/philadelphia').parent()?.code  // 'US-PA'

await normalize({ country: 'PR', administrativeArea: 'SAN JUAN', locality: 'San Juan' })
// { region: US-PR, reason: 'localities_unavailable' }
```

**TypeScript doesn't resolve localities yet.** `normalize` stops at the subdivision with
`localities_unavailable`, and any well-formed locality code under a known subdivision parses.
`normalize` is async so that locality data can later load one subdivision at a time without an
API change. The package has no framework layer, so the query-scope fixtures in
`spec/fixtures/framework/` don't apply to it.

## How the languages stay in step

`spec/api.md` defines every operation, and `spec/fixtures/` holds language-neutral cases.
Each language's test suite runs every fixture; an operation it doesn't implement fails the run.
Each also reproduces the data digests in `data/manifest.json`.

## Data

`data/` is the ledger. `build/` rebuilds it every week from Unicode CLDR and GeoNames and opens
a pull request; `build/check-ledger.php` fails the build if any issued code disappears, changes
its slug, or moves to another place.

```sh
composer update
build/fetch-sources.sh
php build/build.php
```

Data © Unicode, Inc. (CLDR) and GeoNames (CC BY 4.0). See `NOTICE`.
