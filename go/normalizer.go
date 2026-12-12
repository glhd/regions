package regions

import (
	"math"
	"regexp"
	"sort"
	"strconv"
	"strings"
)

// Reasons the normalizer stopped above the locality level (spec/api.md).
const (
	CountryMissing        = "country_missing"
	CountryNotFound       = "country_not_found"
	SubdivisionMissing    = "subdivision_missing"
	SubdivisionNotFound   = "subdivision_not_found"
	SubdivisionAmbiguous  = "subdivision_ambiguous"
	LocalitiesUnavailable = "localities_unavailable"
	LocalityMissing       = "locality_missing"
	LocalityNotFound      = "locality_not_found"
	LocalityAmbiguous     = "locality_ambiguous"
)

const (
	nearestKm                = 50.0
	dominantPopulationFactor = 10
	earthRadiusKm            = 6371.0088
)

var (
	localityPrefixes = [][2]string{
		{"st-", "saint-"}, {"ste-", "sainte-"}, {"mt-", "mount-"}, {"ft-", "fort-"},
		{"n-", "north-"}, {"s-", "south-"}, {"e-", "east-"}, {"w-", "west-"},
	}
	localitySuffixes = []string{"-township", "-twp"}
	parenthetical    = regexp.MustCompile(`\([^)]*\)?`)
	firstParenthesis = regexp.MustCompile(`\(([^)]*)\)`)
	digits           = regexp.MustCompile(`\d+`)
)

// Normalized is the result of normalizing raw address parts. Code is "" when no region
// was found, and Reason is "" when the result reached the most specific level.
type Normalized struct {
	Code   string
	Reason string
}

// Input is a set of raw address parts. Coordinates are used only when both are set.
type Input struct {
	Country, AdministrativeArea, Locality string
	Latitude, Longitude                   *float64
}

// Normalize returns the most specific region the address parts name.
func (r *Registry) Normalize(input Input) Normalized {
	country := strings.TrimSpace(input.Country)
	area := strings.TrimSpace(input.AdministrativeArea)
	locality := strings.TrimSpace(input.Locality)

	var coordinates *[2]float64
	if input.Latitude != nil && input.Longitude != nil && !(*input.Latitude == 0 && *input.Longitude == 0) {
		coordinates = &[2]float64{*input.Latitude, *input.Longitude}
	}

	if country == "" {
		return Normalized{"", CountryMissing}
	}

	top := r.lookupVariants("", country)
	if len(top) != 1 || top[0] == World {
		return Normalized{"", CountryNotFound}
	}

	region := top[0]
	var subdivision, hint string

	if KindOf(region) == KindCountry {
		if area == "" {
			return Normalized{region, SubdivisionMissing}
		}
		candidates := r.lookupVariants(region, area)
		if len(candidates) == 0 {
			return Normalized{region, SubdivisionNotFound}
		}
		if len(candidates) > 1 {
			return Normalized{region, SubdivisionAmbiguous}
		}
		// An alias can name a country: military mail resolves to US, Palau typed as a state to PW
		if KindOf(candidates[0]) != KindSubdivision {
			return Normalized{candidates[0], ""}
		}
		subdivision = candidates[0]
	} else {
		subdivision = region
		if area != "" && !r.namesSubdivision(subdivision, area) {
			hint = area
		}
	}

	if !r.HasLocalities(subdivision[:2]) {
		return Normalized{subdivision, LocalitiesUnavailable}
	}
	if locality == "" && hint == "" {
		return Normalized{subdivision, LocalityMissing}
	}

	code, reason := r.matchLocality(subdivision, locality, coordinates)
	if reason == LocalityNotFound && hint != "" {
		code, reason = r.matchLocality(subdivision, hint, coordinates)
	}
	if code == "" {
		return Normalized{subdivision, reason}
	}
	return Normalized{code, ""}
}

// Normalize uses the default registry.
func Normalize(input Input) Normalized {
	return Default().Normalize(input)
}

func (r *Registry) lookupVariants(parent, text string) []string {
	for _, variant := range textVariants(text) {
		if codes := r.Lookup(parent, variant); len(codes) > 0 {
			return codes
		}
	}
	return nil
}

func (r *Registry) namesSubdivision(subdivision, text string) bool {
	matches := func(codes []string) bool { return len(codes) == 1 && codes[0] == subdivision }
	return matches(r.lookupVariants(subdivision[:2], text)) || matches(r.lookupVariants("", text))
}

func (r *Registry) matchLocality(subdivision, text string, coordinates *[2]float64) (string, string) {
	candidates := r.localityCandidates(subdivision, text)
	switch len(candidates) {
	case 0:
		return "", LocalityNotFound
	case 1:
		return candidates[0], ""
	}
	if code := r.pick(candidates, coordinates); code != "" {
		return code, ""
	}
	return "", LocalityAmbiguous
}

func (r *Registry) localityCandidates(subdivision, text string) []string {
	keys := LocalityKeys(text)
	for _, aliases := range []bool{false, true} {
		for _, key := range keys {
			if codes := r.LookupLocality(subdivision, key, aliases); len(codes) > 0 {
				return codes
			}
		}
	}
	return nil
}

func (r *Registry) pick(candidates []string, coordinates *[2]float64) string {
	rows := make([]Row, len(candidates))
	for i, code := range candidates {
		rows[i], _ = r.Row(code)
	}

	if coordinates != nil {
		nearest, nearestDistance := "", math.Inf(1)
		for _, row := range rows {
			latitude, _ := strconv.ParseFloat(row.Latitude, 64)
			longitude, _ := strconv.ParseFloat(row.Longitude, 64)
			if distance := DistanceKm(coordinates[0], coordinates[1], latitude, longitude); distance < nearestDistance {
				nearest, nearestDistance = row.Code, distance
			}
		}
		if nearestDistance <= nearestKm {
			return nearest
		}
	}

	population := func(row Row) int {
		value, _ := strconv.Atoi(row.Population)
		return value
	}
	sort.SliceStable(rows, func(i, j int) bool { return population(rows[i]) > population(rows[j]) })

	top, runnerUp := population(rows[0]), population(rows[1])
	if top > 0 && top >= dominantPopulationFactor*runnerUp {
		return rows[0].Code
	}
	return ""
}

// LocalityKeys returns the locality keys to try for a piece of text, in order.
func LocalityKeys(text string) []string {
	text = removeParentheticals(strings.SplitN(text, ",", 2)[0])
	key := Slugify(text)
	stripped := key
	for _, suffix := range localitySuffixes {
		if strings.HasSuffix(stripped, suffix) && len(stripped) > len(suffix) {
			stripped = stripped[:len(stripped)-len(suffix)]
			break
		}
	}
	return unique([]string{key, expandPrefix(key), stripped, expandPrefix(stripped)})
}

func textVariants(text string) []string {
	variants := []string{text, strings.TrimSpace(digits.ReplaceAllString(removeParentheticals(text), ""))}
	if match := firstParenthesis.FindStringSubmatch(text); match != nil {
		variants = append(variants, strings.TrimSpace(match[1]))
	}
	return unique(variants)
}

// DistanceKm is the haversine distance between two points.
func DistanceKm(latitude1, longitude1, latitude2, longitude2 float64) float64 {
	radians := math.Pi / 180
	dLatitude := (latitude2 - latitude1) * radians
	dLongitude := (longitude2 - longitude1) * radians
	a := math.Pow(math.Sin(dLatitude/2), 2) +
		math.Cos(latitude1*radians)*math.Cos(latitude2*radians)*math.Pow(math.Sin(dLongitude/2), 2)
	return 2 * earthRadiusKm * math.Asin(math.Min(1, math.Sqrt(a)))
}

func expandPrefix(key string) string {
	for _, prefix := range localityPrefixes {
		if strings.HasPrefix(key, prefix[0]) {
			return prefix[1] + key[len(prefix[0]):]
		}
	}
	return key
}

func removeParentheticals(text string) string {
	return strings.TrimSpace(parenthetical.ReplaceAllString(text, " "))
}

func unique(values []string) []string {
	seen := map[string]bool{}
	out := []string{}
	for _, value := range values {
		if value != "" && !seen[value] {
			seen[value] = true
			out = append(out, value)
		}
	}
	return out
}
