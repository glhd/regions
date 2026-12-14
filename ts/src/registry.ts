import { readCsv } from './csv.ts'
import { aliasesCsv, regionsCsv } from './embedded.ts'
import { slugify } from './slug.ts'

export const StatusActive = 'active'
export const StatusDeprecated = 'deprecated'

/** One region in the ledger. */
export interface Row {
	code: string
	kind: string
	name: string
	slug: string
	geoname_id: string
	population: string
	latitude: string
	longitude: string
	status: string
	replaced_by: string
}

/** Names a region within a parent ('' for the top level). */
export interface Alias {
	parent_code: string
	alias: string
	code: string
}

class KeyIndex {
	protected entries = new Map<string, Set<string>>()

	add(parent: string, key: string, code: string): void {
		if (key === '') {
			return
		}
		const id = `${parent}\u0000${key}`
		const codes = this.entries.get(id) ?? new Set<string>()
		codes.add(code)
		this.entries.set(id, codes)
	}

	codes(parent: string, key: string): string[] {
		return [...(this.entries.get(`${parent}\u0000${key}`) ?? [])].sort(compare)
	}
}

/** Byte-order comparison, which every language's digest and sort uses. */
export function compare(a: string, b: string): number {
	return a < b ? -1 : a > b ? 1 : 0
}

function toRow(values: Record<string, string>): Row {
	return {
		code: values.code ?? '',
		kind: values.kind ?? '',
		name: values.name ?? '',
		slug: values.slug ?? '',
		geoname_id: values.geoname_id ?? '',
		population: values.population ?? '',
		latitude: values.latitude ?? '',
		longitude: values.longitude ?? '',
		status: values.status ?? '',
		replaced_by: values.replaced_by ?? '',
	}
}

function toAlias(values: Record<string, string>): Alias {
	return { parent_code: values.parent_code ?? '', alias: values.alias ?? '', code: values.code ?? '' }
}

/**
 * Countries, subdivisions and their aliases, loaded from the embedded ledger. The TypeScript
 * package doesn't load localities yet (see localities.ts).
 */
export class Registry {
	regions = new Map<string, Row>()
	aliases: Alias[] = []

	protected regionKeys = new KeyIndex()
	protected aliasKeys = new KeyIndex()

	/** A registry with the embedded countries, subdivisions and aliases. */
	static embedded(): Registry {
		return new Registry().load(regionsCsv, aliasesCsv)
	}

	/** Reads regions.csv and aliases.csv text. */
	load(regions: string, aliases: string): this {
		for (const values of readCsv(regions)) {
			const row = toRow(values)
			this.regions.set(row.code, row)
			if (row.status !== StatusActive) {
				continue
			}
			const [parent, own] = row.kind === 'subdivision' ? [row.code.slice(0, 2), row.code.slice(3)] : ['', row.code]
			for (const key of [own, row.slug, row.name]) {
				this.regionKeys.add(parent, slugify(key), row.code)
			}
		}

		for (const values of readCsv(aliases)) {
			const alias = toAlias(values)
			this.aliases.push(alias)
			this.aliasKeys.add(alias.parent_code, alias.alias, alias.code)
		}
		return this
	}

	/** The ledger row for a world, country or subdivision code. */
	row(code: string): Row | null {
		return this.regions.get(code) ?? null
	}

	/**
	 * The codes of the active regions directly below a code, sorted: countries under the world
	 * and subdivisions under a country. Localities aren't loaded yet, so a subdivision has none.
	 */
	childCodes(code: string): string[] {
		const world = code === '001'
		if (!world && code.includes('-')) {
			return []
		}
		return [...this.regions.values()]
			.filter(row => row.status === StatusActive)
			.filter(row => world ? row.kind === 'country' : row.code.startsWith(`${code}-`))
			.map(row => row.code)
			.sort(compare)
	}

	/**
	 * The codes a piece of text names directly under a parent (null for the top level):
	 * a code, slug or name first, then an alias.
	 */
	lookup(parent: string | null, text: string): string[] {
		const key = slugify(text)
		const codes = this.regionKeys.codes(parent ?? '', key)
		return codes.length > 0 ? codes : this.aliasKeys.codes(parent ?? '', key)
	}

	/**
	 * The canonical hash of the loaded regions and aliases (the manifest's "regions" digest).
	 * Async because the browser's SHA-256 (Web Crypto) is.
	 */
	async digest(): Promise<string> {
		const rowLines = [...this.regions.keys()].sort(compare).map(code => {
			const row = this.regions.get(code) as Row
			return `R\t${row.code}\t${row.kind}\t${row.name}\t${row.slug}\t${row.geoname_id}\t${row.status}\n`
		})
		const aliasLines = this.aliases
			.map(alias => `A\t${alias.parent_code}\t${alias.alias}\t${alias.code}\n`)
			.sort(compare)

		const bytes = new TextEncoder().encode(rowLines.join('') + aliasLines.join(''))
		const hash = new Uint8Array(await crypto.subtle.digest('SHA-256', bytes))
		return Array.from(hash, byte => byte.toString(16).padStart(2, '0')).join('')
	}
}

let defaultRegistry: Registry | null = null

/** The shared registry, loading the embedded data the first time. */
export function defaultRegistryInstance(): Registry {
	return defaultRegistry ??= Registry.embedded()
}

/** Replaces the shared registry, such as with one that has localities loaded. */
export function setDefaultRegistry(registry: Registry | null): void {
	defaultRegistry = registry
}
