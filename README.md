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
```

## TypeScript

The package has no runtime dependencies and no Node built-ins, so it runs as-is in a browser.
Countries, subdivisions and aliases are embedded (about 250 KB before compression).

```ts
import { normalize, Region, Registry, setDefaultRegistry } from '@glhd/regions'

Region.from('US-PA/philadelphia').parent()?.code  // 'US-PA'

normalize({ country: 'US', administrativeArea: 'Georgia' }).region?.code // 'US-GA'
```

Localities aren't embedded. Without them, the normalizer stops at the subdivision with
`localities_unavailable`, and any well-formed locality code under a known subdivision parses.
To resolve localities, pass the CSV text in. `loadLocalities()` adds to what's already loaded,
so it can be called again with more rows, such as one file per subdivision:

```ts
const registry = Registry.embedded().loadLocalities(
	await (await fetch('/regions/localities.csv')).text(),
	await (await fetch('/regions/locality-aliases.csv')).text(),
)
setDefaultRegistry(registry)
```

The full locality files are about 23 MB, which is too much for most pages. Where the package
gets them on a server (Node, Bun, Workers) or a database isn't decided yet; nothing in `ts/`
depends on that choice. The TypeScript package has no framework layer, so the query-scope
fixtures in `spec/fixtures/framework/` don't apply to it.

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
