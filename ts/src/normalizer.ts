import { loadLocalities } from './localities.ts'
import { kindOf, Region, World } from './region.ts'
import { defaultRegistryInstance, type Registry } from './registry.ts'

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

/**
 * Raw address parts. The locality and coordinates pick a locality, so they have no effect
 * until locality data loads (see localities.ts).
 */
export interface AddressInput {
	country?: string | null
	administrativeArea?: string | null
	locality?: string | null
	latitude?: number | null
	longitude?: number | null
}

/** Turns what a person typed into the most specific region it names. */
export class Normalizer {
	protected registry: Registry

	constructor(registry: Registry = defaultRegistryInstance()) {
		this.registry = registry
	}

	/** Async so locality data can load one subdivision at a time without changing this API. */
	async normalize(input: AddressInput): Promise<NormalizedRegion> {
		const country = (input.country ?? '').trim()
		const area = (input.administrativeArea ?? '').trim()

		if (country === '') {
			return result(null, FallbackReason.CountryMissing)
		}

		const top = this.lookupVariants(null, country)
		if (top.length !== 1 || top[0] === World) {
			return result(null, FallbackReason.CountryNotFound)
		}

		const region = top[0] as string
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
			// An alias can name a country (military mail resolves to US, Palau typed as a state to
			// PW), which is as specific as the result gets
			const named = candidates[0] as string
			return kindOf(named) === 'subdivision' ? this.locality(named) : result(named, null)
		}

		// A territory typed as a country, such as PR, is already a subdivision
		return this.locality(region)
	}

	/** Step 5 of the spec. Steps 6 and 7 come with locality data, when the loader returns some. */
	protected async locality(subdivision: string): Promise<NormalizedRegion> {
		await loadLocalities(subdivision)
		return result(subdivision, FallbackReason.LocalitiesUnavailable)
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
}

/** Normalizes with the shared registry. */
export function normalize(input: AddressInput): Promise<NormalizedRegion> {
	return new Normalizer().normalize(input)
}

function result(code: string | null, reason: FallbackReason | null): NormalizedRegion {
	return { region: code === null ? null : Region.unchecked(code), reason }
}

function textVariants(text: string): string[] {
	const variants = [text, removeParentheticals(text).replace(/\d+/g, '').trim()]
	const match = /\(([^)]*)\)/.exec(text)
	if (match) {
		variants.push((match[1] ?? '').trim())
	}
	return [...new Set(variants.filter(variant => variant !== ''))]
}

function removeParentheticals(text: string): string {
	return text.replace(/\([^)]*\)?/g, ' ').trim()
}
