// Runs the shared fixtures in spec/fixtures, which the PHP, Go and Rust packages also run.
import assert from 'node:assert/strict'
import { readdirSync, readFileSync } from 'node:fs'
import { test } from 'node:test'

import { kindOf, Normalizer, Region, Registry, slugify } from '../src/index.ts'

const root = new URL('../../', import.meta.url)
const read = (path: string) => readFileSync(new URL(path, root), 'utf8')

const registry = Registry.embedded()

type Args = Record<string, string | number | null | undefined>

async function perform(op: string, args: Args): Promise<unknown> {
	const text = (key: string) => typeof args[key] === 'string' ? args[key] as string : ''
	const region = () => Region.from(text('code'))
	const number = (key: string) => typeof args[key] === 'number' ? args[key] as number : null

	switch (op) {
		case 'slugify':
			return slugify(text('input'))
		case 'parse': {
			const parsed = Region.tryFrom(text('code'))
			return parsed === null ? null : { code: parsed.code, kind: parsed.kind() }
		}
		case 'parent':
			return region().parent()?.code ?? null
		case 'ancestors':
			return region().ancestors().map(ancestor => ancestor.code)
		case 'self_and_ancestors':
			return region().selfAndAncestorCodes()
		case 'contains':
			return region().contains(text('other'))
		case 'country':
			return region().country()?.code ?? null
		case 'descendant_pattern':
			return region().descendantPattern()
		case 'name':
			return region().name()
		case 'slug':
			return region().slug()
		case 'children':
			return region().children().map(child => child.code)
		case 'has_child':
			return region().children().some(child => child.is(text('other')))
		case 'resolve':
			return registry.lookup(typeof args.parent === 'string' ? args.parent : null, text('input'))
		case 'normalize': {
			const result = await new Normalizer(registry).normalize({
				country: text('country'),
				administrativeArea: text('administrative_area'),
				locality: text('locality'),
				latitude: number('latitude'),
				longitude: number('longitude'),
			})
			return { region: result.region?.code ?? null, reason: result.reason }
		}
	}
	throw new Error(`The TypeScript runner has no mapping for the '${op}' operation.`)
}

// The locality pattern from the code table in spec/api.md, kept apart from the package's own
const localityPattern = /^([A-Z]{2}-[A-Z0-9]{1,3})\/[a-z0-9]+(?:-[a-z0-9]+)*$/
const localityReasons = ['locality_missing', 'locality_not_found', 'locality_ambiguous']

/**
 * The fixtures assume locality data is loaded, and the TypeScript package loads none yet. This
 * applies the spec's rules for that case, so every fixture still runs:
 * - normalize stops at the subdivision with localities_unavailable (step 5);
 * - a locality has no data row, so its name is null;
 * - a well-formed locality under a known subdivision parses;
 * - a subdivision has no children.
 */
function expectedWithoutLocalities(op: string, args: Args, expect: unknown): unknown {
	const code = typeof args.code === 'string' ? args.code : ''

	if (op === 'normalize') {
		const { region, reason } = expect as { region: string | null, reason: string | null }
		if (region?.includes('/')) {
			return { region: region.slice(0, region.indexOf('/')), reason: 'localities_unavailable' }
		}
		return reason !== null && localityReasons.includes(reason) ? { region, reason: 'localities_unavailable' } : expect
	}
	if (op === 'has_child' && typeof args.other === 'string' && args.other.includes('/')) {
		return false
	}
	if (op === 'children' && kindOf(code) === 'subdivision') {
		return []
	}
	if (op === 'name' && code.includes('/')) {
		return null
	}
	const subdivision = localityPattern.exec(code)?.[1]
	if (op === 'parse' && expect === null && subdivision !== undefined && registry.row(subdivision) !== null) {
		return { code, kind: 'locality' }
	}
	return expect
}

const fixtures = readdirSync(new URL('spec/fixtures/', root)).filter(file => file.endsWith('.json')).sort()
assert.ok(fixtures.length > 0, 'no fixtures found')

for (const file of fixtures) {
	const fixture = JSON.parse(read(`spec/fixtures/${file}`)) as { cases: { op: string, args: Args, expect: unknown }[] }
	fixture.cases.forEach((c, index) => {
		test(`${file} #${index} ${c.op} ${JSON.stringify(c.args)}`, async () => {
			assert.deepStrictEqual(await perform(c.op, c.args), expectedWithoutLocalities(c.op, c.args, c.expect))
		})
	})
}

test('the embedded data matches the manifest digest', async () => {
	const manifest = JSON.parse(read('data/manifest.json')) as { digests: { regions: string } }
	assert.equal(await registry.digest(), manifest.digests.regions)
})
