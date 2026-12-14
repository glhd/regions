package regions

import (
	"fmt"
	"regexp"
	"strings"
)

// World is the code for the whole world.
const World = "001"

var pattern = regexp.MustCompile(`^(?:001|[A-Z]{2}(?:-[A-Z0-9]{1,3}(?:/[a-z0-9]+(?:-[a-z0-9]+)*)?)?)$`)

// Kind is a region's level.
type Kind string

const (
	KindWorld       Kind = "world"
	KindCountry     Kind = "country"
	KindSubdivision Kind = "subdivision"
	KindLocality    Kind = "locality"
)

// KindOf returns a code's kind from its shape.
func KindOf(code string) Kind {
	switch {
	case code == World:
		return KindWorld
	case strings.Contains(code, "/"):
		return KindLocality
	case strings.Contains(code, "-"):
		return KindSubdivision
	default:
		return KindCountry
	}
}

// ParentCode returns the code of a code's parent, or "" for the world.
func ParentCode(code string) string {
	switch KindOf(code) {
	case KindWorld:
		return ""
	case KindCountry:
		return World
	case KindSubdivision:
		return code[:2]
	default:
		return code[:strings.Index(code, "/")]
	}
}

// Region is a region identified by its code: 001, US, US-PA or US-PA/philadelphia.
type Region struct {
	Code string
}

// TryFrom returns the region for a known code.
func TryFrom(code string) (Region, bool) {
	if !pattern.MatchString(code) {
		return Region{}, false
	}
	registry := Default()
	if KindOf(code) != KindLocality {
		_, ok := registry.Row(code)
		return Region{code}, ok
	}
	// Without locality data loaded, a well-formed locality under a known subdivision is accepted
	if _, ok := registry.Row(ParentCode(code)); !ok {
		return Region{}, false
	}
	if registry.HasLocalities(code[:2]) {
		if _, ok := registry.Row(code); !ok {
			return Region{}, false
		}
	}
	return Region{code}, true
}

// From returns the region for a known code, or an error.
func From(code string) (Region, error) {
	if region, ok := TryFrom(code); ok {
		return region, nil
	}
	return Region{}, fmt.Errorf("'%s' is not a known region code", code)
}

func (r Region) String() string { return r.Code }

// Kind returns the region's level.
func (r Region) Kind() Kind { return KindOf(r.Code) }

// Parent returns the region's parent; ok is false for the world.
func (r Region) Parent() (Region, bool) {
	parent := ParentCode(r.Code)
	return Region{parent}, parent != ""
}

// Ancestors returns the region's ancestors, nearest first, ending with the world.
func (r Region) Ancestors() []Region {
	ancestors := []Region{}
	for parent, ok := r.Parent(); ok; parent, ok = parent.Parent() {
		ancestors = append(ancestors, parent)
	}
	return ancestors
}

// SelfAndAncestorCodes returns this code and every ancestor's.
func (r Region) SelfAndAncestorCodes() []string {
	codes := []string{r.Code}
	for _, ancestor := range r.Ancestors() {
		codes = append(codes, ancestor.Code)
	}
	return codes
}

// Contains reports whether other is this region or below it.
func (r Region) Contains(other string) bool {
	for code := other; code != ""; code = ParentCode(code) {
		if code == r.Code {
			return true
		}
	}
	return false
}

// DescendantPattern is the LIKE pattern for strict descendants, or "" when there are none.
func (r Region) DescendantPattern() string {
	switch r.Kind() {
	case KindCountry:
		return r.Code + "-%"
	case KindSubdivision:
		return r.Code + "/%"
	default:
		return ""
	}
}

// Country returns the region's country; ok is false for the world.
func (r Region) Country() (Region, bool) {
	if r.Kind() == KindWorld {
		return Region{}, false
	}
	return Region{r.Code[:2]}, true
}

// Children returns the known regions directly below this one, sorted by code.
func (r Region) Children() []Region {
	children := []Region{}
	for _, code := range Default().ChildCodes(r.Code) {
		children = append(children, Region{code})
	}
	return children
}

// Name returns the region's display name from the loaded data.
func (r Region) Name() (string, bool) {
	row, ok := Default().Row(r.Code)
	return row.Name, ok
}

// Slug returns the region's pinned URL slug.
func (r Region) Slug() (string, bool) {
	if r.Kind() == KindLocality {
		return r.Code[strings.Index(r.Code, "/")+1:], true
	}
	row, ok := Default().Row(r.Code)
	return row.Slug, ok
}
