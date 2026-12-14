export { slugify } from './slug.ts'
export { InvalidRegionCode, kindOf, MaxLength, parentCode, Region, World, type Kind } from './region.ts'
export {
	compare,
	defaultRegistryInstance as defaultRegistry,
	Registry,
	setDefaultRegistry,
	StatusActive,
	StatusDeprecated,
	type Alias,
	type Row,
} from './registry.ts'
export {
	distanceKm,
	FallbackReason,
	localityKeys,
	normalize,
	Normalizer,
	type AddressInput,
	type NormalizedRegion,
} from './normalizer.ts'
