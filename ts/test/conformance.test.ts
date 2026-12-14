// Runs the shared fixtures in spec/fixtures, which the PHP, Go and Rust packages also run.
import assert from 'node:assert/strict'
import { readdirSync, readFileSync } from 'node:fs'
import { test } from 'node:test'

import { Normalizer, Region, Registry, setDefaultRegistry, slugify } from '../src/index.ts'

const root = new URL('../../', import.meta.url)
const read = (path: string) => readFileSync(new URL(path, root), 'utf8')

const registry = Registry.embedded().loadLocalities(read('data/localities.csv'), read('data/locality-aliases.csv'))
setDefaultRegistry(registry)

type Args = Record<string, string | number | null | undefined>

function perform(op: string, args: Args): unknown {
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
		case 'resolve':
			return registry.lookup(typeof args.parent === 'string' ? args.parent : null, text('input'))
		case 'normalize': {
			const result = new Normalizer(registry).normalize({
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

const fixtures = readdirSync(new URL('spec/fixtures/', root)).filter(file => file.endsWith('.json')).sort()
assert.ok(fixtures.length > 0, 'no fixtures found')

for (const file of fixtures) {
	const fixture = JSON.parse(read(`spec/fixtures/${file}`)) as { cases: { op: string, args: Args, expect: unknown }[] }
	fixture.cases.forEach((c, index) => {
		test(`${file} #${index} ${c.op} ${JSON.stringify(c.args)}`, () => {
			assert.deepStrictEqual(perform(c.op, c.args), c.expect)
		})
	})
}

test('loaded data matches the manifest digests', async () => {
	const manifest = JSON.parse(read('data/manifest.json')) as { digests: Record<'regions' | 'localities', string> }
	assert.equal(await registry.digest('regions'), manifest.digests.regions)
	assert.equal(await registry.digest('localities'), manifest.digests.localities)
})

// Localities may arrive in parts, such as one file per subdivision fetched on demand
test('locality data loaded in parts matches the manifest', async () => {
	const manifest = JSON.parse(read('data/manifest.json')) as { digests: Record<'localities', string> }
	const [header, ...lines] = read('data/localities.csv').trimEnd().split('\n')
	const [aliasHeader, ...aliasLines] = read('data/locality-aliases.csv').trimEnd().split('\n')
	const isCanada = (line: string) => line.startsWith('CA-')
	const part = (head: string | undefined, rows: string[]) => `${head}\n${rows.join('\n')}\n`

	const parts = Registry.embedded()
		.loadLocalities(part(header, lines.filter(isCanada)), part(aliasHeader, aliasLines.filter(isCanada)))
		.loadLocalities(part(header, lines.filter(line => !isCanada(line))), part(aliasHeader, aliasLines.filter(line => !isCanada(line))))
	assert.equal(await parts.digest('localities'), manifest.digests.localities)
})

test('the embedded data matches the manifest without localities', async () => {
	const manifest = JSON.parse(read('data/manifest.json')) as { digests: Record<'regions', string> }
	assert.equal(await Registry.embedded().digest('regions'), manifest.digests.regions)
})
