import { kindOf, Region, World } from './region.ts'
import { defaultRegistryInstance, type Registry, type Row } from './registry.ts'
import { slugify } from './slug.ts'

/** Why the normalizer stopped above the locality level (spec/api.md). */
export const FallbackReason = {
	CountryMissing: 'country_missing',
	CountryNotFound: 'country_not_found',
	SubdivisionMissing: 'subdivision_missing',
	SubdivisionNotFound: 'subdivision_not_found',
	SubdivisionAmbiguous: 'subdivision_ambiguous',
	LocalitiesUnavailable: 'localities_unavailable',
	LocalityMissing: 'locality_missing',
	LocalityNotFound: 'locality_not_found',
	LocalityAmbiguous: 'locality_ambiguous',
} as const

export type FallbackReason = typeof FallbackReason[keyof typeof FallbackReason]

/** The result of normalizing raw address parts. `region` is null when no region was found. */
export interface NormalizedRegion {
	region: Region | null
	reason: FallbackReason | null
}

/** Raw address parts. Coordinates are used only when both are set and not both zero. */
export interface AddressInput {
	country?: string | null
	administrativeArea?: string | null
	locality?: string | null
	latitude?: number | null
	longitude?: number | null
}

const nearestKm = 50
const dominantPopulationFactor = 10
const earthRadiusKm = 6371.0088

const localityPrefixes: [string, string][] = [
	['st-', 'saint-'], ['ste-', 'sainte-'], ['mt-', 'mount-'], ['ft-', 'fort-'],
	['n-', 'north-'], ['s-', 'south-'], ['e-', 'east-'], ['w-', 'west-'],
]
const localitySuffixes = ['-township', '-twp']

/** Turns what a person typed into the most specific region it names. */
export class Normalizer {
	protected registry: Registry

	constructor(registry: Registry = defaultRegistryInstance()) {
		this.registry = registry
	}

	normalize(input: AddressInput): NormalizedRegion {
		const country = (input.country ?? '').trim()
		const area = (input.administrativeArea ?? '').trim()
		const locality = (input.locality ?? '').trim()
		const { latitude, longitude } = input
		const coordinates = typeof latitude === 'number' && typeof longitude === 'number' && !(latitude === 0 && longitude === 0)
			? [latitude, longitude] as const
			: null

		if (country === '') {
			return result(null, FallbackReason.CountryMissing)
		}

		const top = this.lookupVariants(null, country)
		if (top.length !== 1 || top[0] === World) {
			return result(null, FallbackReason.CountryNotFound)
		}

		const region = top[0] as string
		let subdivision = region
		let hint = ''

		if (kindOf(region) === 'country') {
			if (area === '') {
				return result(region, FallbackReason.SubdivisionMissing)
			}
			const candidates = this.lookupVariants(region, area)
			if (candidates.length === 0) {
				return result(region, FallbackReason.SubdivisionNotFound)
			}
			if (candidates.length > 1) {
				return result(region, FallbackReason.SubdivisionAmbiguous)
			}
			subdivision = candidates[0] as string
			// An alias can name a country: military mail resolves to US, Palau typed as a state to PW
			if (kindOf(subdivision) !== 'subdivision') {
				return result(subdivision, null)
			}
		} else if (area !== '' && !this.namesSubdivision(subdivision, area)) {
			hint = area
		}

		if (!this.registry.hasLocalities(subdivision.slice(0, 2))) {
			return result(subdivision, FallbackReason.LocalitiesUnavailable)
		}
		if (locality === '' && hint === '') {
			return result(subdivision, FallbackReason.LocalityMissing)
		}

		let [code, reason] = this.matchLocality(subdivision, locality, coordinates)
		if (reason === FallbackReason.LocalityNotFound && hint !== '') {
			[code, reason] = this.matchLocality(subdivision, hint, coordinates)
		}
		return code === null ? result(subdivision, reason) : result(code, null)
	}

	protected lookupVariants(parent: string | null, text: string): string[] {
		for (const variant of textVariants(text)) {
			const codes = this.registry.lookup(parent, variant)
			if (codes.length > 0) {
				return codes
			}
		}
		return []
	}

	protected namesSubdivision(subdivision: string, text: string): boolean {
		const matches = (codes: string[]) => codes.length === 1 && codes[0] === subdivision
		return matches(this.lookupVariants(subdivision.slice(0, 2), text)) || matches(this.lookupVariants(null, text))
	}

	protected matchLocality(
		subdivision: string,
		text: string,
		coordinates: readonly [number, number] | null,
	): [string | null, FallbackReason | null] {
		const candidates = this.localityCandidates(subdivision, text)
		if (candidates.length === 0) {
			return [null, FallbackReason.LocalityNotFound]
		}
		if (candidates.length === 1) {
			return [candidates[0] as string, null]
		}
		const picked = this.pick(candidates, coordinates)
		return picked === null ? [null, FallbackReason.LocalityAmbiguous] : [picked, null]
	}

	protected localityCandidates(subdivision: string, text: string): string[] {
		const keys = localityKeys(text)
		for (const aliases of [false, true]) {
			for (const key of keys) {
				const codes = this.registry.lookupLocality(subdivision, key, aliases)
				if (codes.length > 0) {
					return codes
				}
			}
		}
		return []
	}

	protected pick(candidates: string[], coordinates: readonly [number, number] | null): string | null {
		const rows = candidates.map(code => this.registry.row(code) as Row)

		if (coordinates !== null) {
			let nearest: string | null = null
			let nearestDistance = Infinity
			for (const row of rows) {
				const distance = distanceKm(coordinates[0], coordinates[1], Number(row.latitude), Number(row.longitude))
				if (distance < nearestDistance) {
					nearest = row.code
					nearestDistance = distance
				}
			}
			if (nearestDistance <= nearestKm) {
				return nearest
			}
		}

		const population = (row: Row) => Number.parseInt(row.population, 10) || 0
		// Array.prototype.sort is stable, so equal populations keep code order
		const [top, runnerUp] = [...rows].sort((a, b) => population(b) - population(a)) as [Row, Row]
		return population(top) > 0 && population(top) >= dominantPopulationFactor * population(runnerUp) ? top.code : null
	}
}

/** Normalizes with the shared registry. */
export function normalize(input: AddressInput): NormalizedRegion {
	return new Normalizer().normalize(input)
}

function result(code: string | null, reason: FallbackReason | null): NormalizedRegion {
	return { region: code === null ? null : Region.unchecked(code), reason }
}

/** The locality keys to try for a piece of text, in order. */
export function localityKeys(text: string): string[] {
	const key = slugify(removeParentheticals(text.split(',')[0] ?? ''))
	let stripped = key
	for (const suffix of localitySuffixes) {
		if (stripped.endsWith(suffix) && stripped.length > suffix.length) {
			stripped = stripped.slice(0, -suffix.length)
			break
		}
	}
	return unique([key, expandPrefix(key), stripped, expandPrefix(stripped)])
}

/** The haversine distance between two points. */
export function distanceKm(latitude1: number, longitude1: number, latitude2: number, longitude2: number): number {
	const radians = Math.PI / 180
	const dLatitude = (latitude2 - latitude1) * radians
	const dLongitude = (longitude2 - longitude1) * radians
	const a = Math.sin(dLatitude / 2) ** 2
		+ Math.cos(latitude1 * radians) * Math.cos(latitude2 * radians) * Math.sin(dLongitude / 2) ** 2
	return 2 * earthRadiusKm * Math.asin(Math.min(1, Math.sqrt(a)))
}

function textVariants(text: string): string[] {
	const variants = [text, removeParentheticals(text).replace(/\d+/g, '').trim()]
	const match = /\(([^)]*)\)/.exec(text)
	if (match) {
		variants.push((match[1] ?? '').trim())
	}
	return unique(variants)
}

function expandPrefix(key: string): string {
	const prefix = localityPrefixes.find(([short]) => key.startsWith(short))
	return prefix ? prefix[1] + key.slice(prefix[0].length) : key
}

function removeParentheticals(text: string): string {
	return text.replace(/\([^)]*\)?/g, ' ').trim()
}

function unique(values: string[]): string[] {
	return [...new Set(values.filter(value => value !== ''))]
}
