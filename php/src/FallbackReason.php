<?php

namespace Glhd\Regions;

/**
 * Why the normalizer stopped above the locality level. The value names the level
 * that failed and how, so it doubles as a dry-run bucket.
 */
enum FallbackReason: string
{
	case CountryMissing = 'country_missing';
	
	case CountryNotFound = 'country_not_found';
	
	case SubdivisionMissing = 'subdivision_missing';
	
	case SubdivisionNotFound = 'subdivision_not_found';
	
	case SubdivisionAmbiguous = 'subdivision_ambiguous';
	
	case LocalitiesUnavailable = 'localities_unavailable';
	
	case LocalityMissing = 'locality_missing';
	
	case LocalityNotFound = 'locality_not_found';
	
	case LocalityAmbiguous = 'locality_ambiguous';
}
