# Regions API

Every implementation (PHP, Go, Rust, TypeScript) exposes the operations below and passes every case in
`spec/fixtures/`. Each language has a small runner that maps an operation name to its own
function; a fixture naming an operation the runner doesn't map fails the run, so a missing
operation fails CI the same way a wrong answer does.

Fixtures run with the embedded data plus `data/localities.csv` and `data/locality-aliases.csv`
loaded. Because the ledger never changes or reuses an issued code, fixtures that name real
places stay valid as the data grows.

TypeScript doesn't load locality data yet, so its `normalize` stops at the subdivision with
`localities_unavailable` in the US and Canada. Its runner applies this spec's rules for missing
locality data to each fixture's expectation: `normalize` stops at step 5, a locality's name is
null, and a well-formed locality under a known subdivision parses. Its `normalize` returns a
promise, so locality data can later load one subdivision at a time.

## Codes

| Kind | Example | Pattern |
|---|---|---|
| world | `001` | `001` |
| country | `US` | `[A-Z]{2}` |
| subdivision | `US-PA` | `[A-Z]{2}-[A-Z0-9]{1,3}` |
| locality | `US-PA/philadelphia` | subdivision + `/` + `[a-z0-9]+(-[a-z0-9]+)*` |

A code's kind comes from its shape alone. Its parent comes from its shape too: a locality's
parent is the part before `/`, a subdivision's is its first two letters, a country's is `001`,
and the world has none.

## Operations

| Operation | Arguments | Result | PHP | Go | Rust | TypeScript |
|---|---|---|---|---|---|---|
| `slugify` | `input` | string | `Slug::make()` | `Slugify()` | `slugify()` | `slugify()` |
| `parse` | `code` | `{code, kind}` or null | `Region::tryFrom()` | `TryFrom()` | `Region::try_from()` | `Region.tryFrom()` |
| `parent` | `code` | code or null | `parent()` | `Parent()` | `parent()` | `parent()` |
| `ancestors` | `code` | codes, nearest first | `ancestors()` | `Ancestors()` | `ancestors()` | `ancestors()` |
| `self_and_ancestors` | `code` | codes | `selfAndAncestorCodes()` | `SelfAndAncestorCodes()` | `self_and_ancestor_codes()` | `selfAndAncestorCodes()` |
| `contains` | `code`, `other` | bool | `contains()` | `Contains()` | `contains()` | `contains()` |
| `country` | `code` | code or null | `country()` | `Country()` | `country()` | `country()` |
| `descendant_pattern` | `code` | LIKE pattern or null | `descendantPattern()` | `DescendantPattern()` | `descendant_pattern()` | `descendantPattern()` |
| `name` | `code` | string or null | `name()` | `Name()` | `name()` | `name()` |
| `slug` | `code` | string or null | `slug()` | `Slug()` | `slug()` | `slug()` |
| `children` | `code` | codes, sorted | `children()` | `Children()` | `children()` | `children()` |
| `has_child` | `code`, `other` | bool | `children()->contains()` | `slices.Contains(Children(), …)` | `children().contains(…)` | `children().some(…)` |
| `resolve` | `parent` (code or null), `input` | codes, sorted | `Registry::lookup()` | `Registry.Lookup()` | `Registry::lookup()` | `Registry.lookup()` |
| `normalize` | `country`, `administrative_area`, `locality`, `latitude`, `longitude` | `{region, reason}` | `Normalizer::normalize()` | `Normalize()` | `normalize()` | `Normalizer.normalize()` |

Each language also reproduces the digests in `data/manifest.json` for the data it loaded
(`Registry::digest()` / `Registry.Digest()` / `Registry::digest()`). TypeScript reproduces the
`regions` digest only, with `registry.digest()`, which returns a promise because the browser's
SHA-256 is asynchronous.

### parse

Valid when the code matches its pattern and:

- a world, country or subdivision code is a row in `regions.csv` (active or deprecated);
- a locality's subdivision is a row, and the locality is a row in `localities.csv` whenever
  locality data for its country is loaded. Without locality data, any well-formed locality
  under a known subdivision is accepted, so apps can use the value object without the data.

### contains

A region contains itself and every region below it. The world contains everything.

### children

The active regions directly below a code, sorted by code: every country under the world, a
country's first-level subdivisions, and a subdivision's localities when locality data for its
country is loaded (none otherwise). A locality has none. Deprecated rows never appear, though
they still parse. `has_child` is whether `other` is among them, so fixtures can check lists that
grow with the data.

PHP returns an `Enumerable`: a `Collection` for the world and countries, and a `LazyCollection`
for a subdivision's localities.

### descendant_pattern

`US` gives `US-%`, `US-PA` gives `US-PA/%`; the world and localities give null. Query
descendants with `code = X OR code LIKE pattern`. The separator in the pattern keeps `US-PA`
from matching a sibling with a longer code.

## Query scopes (framework layers)

`spec/fixtures/framework/` holds cases each framework layer runs against a table of rows with
the listed region codes. `within` returns rows in the region or below it; for the world, every
row with a region, since NULL means the region is unknown. `applies_to` returns rows whose region
is the given region or one of its ancestors.

### name and slug

From the data row. A locality's slug is the key after `/` even without locality data.

## slugify

1. Replace the letters NFKD doesn't decompose: ß→ss, ẞ→SS, æ→ae, Æ→AE, ø→o, Ø→O, œ→oe,
   Œ→OE, đ→d, Đ→D, ł→l, Ł→L, þ→th, Þ→TH, ð→d, Ð→D, ı→i, ħ→h, Ħ→H.
2. Normalize to NFKD and remove nonspacing marks (`\p{Mn}`).
3. Lowercase ASCII letters.
4. Remove `'`, `’`, `‘`, `ʻ`, `` ` `` and `.`, so "St. John's" becomes `st-johns`.
5. Replace each run of characters other than `a-z0-9` with `-`, and trim `-` from both ends.

## resolve

Slugify the input. Under the parent (the top level when null), return the codes of active
regions whose own code part (`PA` in `US-PA`), slug or slugified name equals the key.
Only if there are none, return the codes of aliases in `aliases.csv` with that parent and key.
Results are sorted by code.

## normalize

Inputs are trimmed; a missing value is empty. Coordinates count only when both are present
and not both zero.

Text variants of a country or administrative area, tried in order until one resolves:
the text; the text with parenthesized parts and digits removed; the first parenthesized part.

1. Empty country → `{null, country_missing}`.
2. Resolve the country at the top level. Anything other than exactly one non-world code →
   `{null, country_not_found}`.
3. If it resolved to a **country**:
   - empty administrative area → `{country, subdivision_missing}`;
   - resolve the area under the country; none → `{country, subdivision_not_found}`, several →
     `{country, subdivision_ambiguous}`;
   - if the area resolved to a country (military mail `AE` → `US`, `PW` → Palau) →
     `{that country, null}`.
4. If it resolved to a **subdivision** (a territory typed as a country, such as `PR`), keep it.
   A non-empty administrative area that doesn't resolve to that same subdivision, under its
   country or at the top level, becomes the *hint* (often a municipality).
5. If no locality data is loaded for the subdivision → `{subdivision, localities_unavailable}`.
   The check is per subdivision so an implementation can load localities one subdivision at a
   time; a subdivision that isn't loaded yet never reports `locality_not_found`.
6. Empty locality and no hint → `{subdivision, locality_missing}`.
7. Match the locality, then, if it wasn't found, the hint. Not found → `{subdivision,
   locality_not_found}`; several candidates that picking can't settle → `{subdivision,
   locality_ambiguous}`; otherwise `{locality, null}`.

**Locality keys** for a text, deduplicated, in order: take the text before the first comma
and remove parenthesized parts; `k` is its slug; `s` is `k` without a trailing `-township` or
`-twp`. Keys are `k`, `expand(k)`, `s`, `expand(s)`, where `expand` replaces the first matching
prefix: `st-`→`saint-`, `ste-`→`sainte-`, `mt-`→`mount-`, `ft-`→`fort-`, `n-`→`north-`,
`s-`→`south-`, `e-`→`east-`, `w-`→`west-`.

**Candidates:** for each key in order, active localities in the subdivision whose
slugified name equals it; the first key with any wins. If no key matches a name, repeat with
`locality-aliases.csv` entries for the subdivision. Candidates are sorted by code.

**Picking** among several candidates:

1. With coordinates, the nearest candidate wins if it is within 50 km (haversine, earth
   radius 6371.0088 km; ties go to the first by code).
2. Otherwise the most populous wins if its population is above zero and at least 10 times the
   next (a stable sort by population, descending, over the code-sorted candidates).
3. Otherwise the result is ambiguous.

## Digest

SHA-256 (hex) of, concatenated:

- one line per loaded row, sorted by code (byte order):
  `{R|L}\t{code}\t{kind}\t{name}\t{slug}\t{geoname_id}\t{status}\n`, `R` for regions, `L` for localities;
- one line per loaded alias, with the lines sorted (byte order): `A\t{parent_code}\t{alias}\t{code}\n`.

`regions` covers `regions.csv` and `aliases.csv`; `localities` covers `localities.csv` and
`locality-aliases.csv`.
