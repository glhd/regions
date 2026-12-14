import { defaultRegistryInstance } from './registry.ts'

export const World = '001'

/** Room for the longest locality key plus a county and geoname id suffix. */
export const MaxLength = 128

const pattern = /^(?:001|[A-Z]{2}(?:-[A-Z0-9]{1,3}(?:\/[a-z0-9]+(?:-[a-z0-9]+)*)?)?)$/

export type Kind = 'world' | 'country' | 'subdivision' | 'locality'

/** A code's kind, from its shape. */
export function kindOf(code: string): Kind {
	if (code === World) {
		return 'world'
	}
	if (code.includes('/')) {
		return 'locality'
	}
	return code.includes('-') ? 'subdivision' : 'country'
}

/** The code of a code's parent, or null for the world. */
export function parentCode(code: string): string | null {
	switch (kindOf(code)) {
		case 'world':
			return null
		case 'country':
			return World
		case 'subdivision':
			return code.slice(0, 2)
		case 'locality':
			return code.slice(0, code.indexOf('/'))
	}
}

export class InvalidRegionCode extends Error {
	code: string

	constructor(code: string) {
		super(`'${code}' is not a known region code`)
		this.code = code
	}
}

/**
 * A region identified by its code: `001`, `US`, `US-PA` or `US-PA/philadelphia`.
 * The parent chain comes from the code itself, so a stored code needs no path.
 */
export class Region {
	readonly code: string

	protected constructor(code: string) {
		this.code = code
	}

	static from(code: Region | string): Region {
		const region = Region.tryFrom(code)
		if (region === null) {
			throw new InvalidRegionCode(String(code))
		}
		return region
	}

	static tryFrom(code: Region | string | null | undefined): Region | null {
		if (code instanceof Region) {
			return code
		}
		if (typeof code !== 'string' || !pattern.test(code)) {
			return null
		}

		const registry = defaultRegistryInstance()
		if (kindOf(code) !== 'locality') {
			return registry.row(code) === null ? null : new Region(code)
		}

		// No locality data is loaded, so a well-formed locality under a known subdivision is accepted
		return registry.row(parentCode(code) as string) === null ? null : new Region(code)
	}

	static world(): Region {
		return new Region(World)
	}

	/** A region for a code without checking it against the data, for codes already known to be valid. */
	static unchecked(code: string): Region {
		return new Region(code)
	}

	kind(): Kind {
		return kindOf(this.code)
	}

	parent(): Region | null {
		const parent = parentCode(this.code)
		return parent === null ? null : new Region(parent)
	}

	/** Nearest first, ending with the world. */
	ancestors(): Region[] {
		const ancestors: Region[] = []
		for (let region = this.parent(); region !== null; region = region.parent()) {
			ancestors.push(region)
		}
		return ancestors
	}

	/** This code and every ancestor's, for "what applies here" queries. */
	selfAndAncestorCodes(): string[] {
		return [this.code, ...this.ancestors().map(region => region.code)]
	}

	/** A region contains itself and everything below it. */
	contains(other: Region | string): boolean {
		for (let code: string | null = String(other); code !== null; code = parentCode(code)) {
			if (code === this.code) {
				return true
			}
		}
		return false
	}

	/**
	 * The LIKE pattern for strict descendants, used alongside an equality check.
	 * The separator is part of the pattern so `US-PA` never matches `US-PAX`.
	 */
	descendantPattern(): string | null {
		switch (this.kind()) {
			case 'country':
				return `${this.code}-%`
			case 'subdivision':
				return `${this.code}/%`
			default:
				return null
		}
	}

	country(): Region | null {
		return this.kind() === 'world' ? null : new Region(this.code.slice(0, 2))
	}

	/** The known regions directly below this one, sorted by code. */
	children(): Region[] {
		return defaultRegistryInstance().childCodes(this.code).map(code => new Region(code))
	}

	name(): string | null {
		return defaultRegistryInstance().row(this.code)?.name ?? null
	}

	slug(): string | null {
		if (this.kind() === 'locality') {
			return this.code.slice(this.code.indexOf('/') + 1)
		}
		return defaultRegistryInstance().row(this.code)?.slug ?? null
	}

	is(other: Region | string | null | undefined): boolean {
		return other !== null && other !== undefined && String(other) === this.code
	}

	toString(): string {
		return this.code
	}

	toJSON(): string {
		return this.code
	}
}
