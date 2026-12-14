package regions

import (
	"encoding/json"
	"os"
	"path/filepath"
	"reflect"
	"slices"
	"sync"
	"testing"
)

// Runs the shared fixtures in spec/fixtures, which the PHP and Rust packages also run.

var (
	loadOnce sync.Once
	loaded   *Registry
)

func registry(t *testing.T) *Registry {
	loadOnce.Do(func() {
		loaded = Embedded()
		if err := loaded.LoadLocalities("../data/localities.csv", "../data/locality-aliases.csv"); err != nil {
			t.Fatal(err)
		}
		SetDefault(loaded)
	})
	return loaded
}

type fixtureCase struct {
	Op     string          `json:"op"`
	Args   json.RawMessage `json:"args"`
	Expect json.RawMessage `json:"expect"`
}

func TestFixtures(t *testing.T) {
	r := registry(t)
	paths, _ := filepath.Glob("../spec/fixtures/*.json")
	if len(paths) == 0 {
		t.Fatal("no fixtures found")
	}

	for _, path := range paths {
		contents, err := os.ReadFile(path)
		if err != nil {
			t.Fatal(err)
		}
		var fixture struct{ Cases []fixtureCase }
		if err := json.Unmarshal(contents, &fixture); err != nil {
			t.Fatal(err)
		}

		for i, c := range fixture.Cases {
			var args map[string]any
			json.Unmarshal(c.Args, &args)
			var expect any
			json.Unmarshal(c.Expect, &expect)

			got, ok := perform(r, c.Op, args)
			if !ok {
				t.Errorf("%s #%d: the Go runner has no mapping for the '%s' operation", filepath.Base(path), i, c.Op)
				continue
			}
			// Round-trip through JSON so results compare the way the fixtures are written
			encoded, _ := json.Marshal(got)
			var actual any
			json.Unmarshal(encoded, &actual)
			if !reflect.DeepEqual(actual, expect) {
				t.Errorf("%s #%d %s %s: got %s, want %s", filepath.Base(path), i, c.Op, c.Args, encoded, c.Expect)
			}
		}
	}
}

func TestDigestsMatchManifest(t *testing.T) {
	r := registry(t)
	contents, _ := os.ReadFile("../data/manifest.json")
	var manifest struct{ Digests map[string]string }
	json.Unmarshal(contents, &manifest)

	for _, set := range []string{"regions", "localities"} {
		if got := r.Digest(set); got != manifest.Digests[set] {
			t.Errorf("%s digest: got %s, want %s", set, got, manifest.Digests[set])
		}
	}
}

func optional(value string, ok bool) any {
	if !ok || value == "" {
		return nil
	}
	return value
}

func perform(r *Registry, op string, args map[string]any) (any, bool) {
	text := func(key string) string {
		value, _ := args[key].(string)
		return value
	}
	region := Region{text("code")}

	switch op {
	case "slugify":
		return Slugify(text("input")), true
	case "parse":
		parsed, ok := TryFrom(text("code"))
		if !ok {
			return nil, true
		}
		return map[string]string{"code": parsed.Code, "kind": string(parsed.Kind())}, true
	case "parent":
		parent, ok := region.Parent()
		return optional(parent.Code, ok), true
	case "ancestors":
		codes := []string{}
		for _, ancestor := range region.Ancestors() {
			codes = append(codes, ancestor.Code)
		}
		return codes, true
	case "self_and_ancestors":
		return region.SelfAndAncestorCodes(), true
	case "contains":
		return region.Contains(text("other")), true
	case "country":
		country, ok := region.Country()
		return optional(country.Code, ok), true
	case "descendant_pattern":
		return optional(region.DescendantPattern(), true), true
	case "name":
		return optional(region.Name()), true
	case "slug":
		return optional(region.Slug()), true
	case "children":
		codes := []string{}
		for _, child := range region.Children() {
			codes = append(codes, child.Code)
		}
		return codes, true
	case "has_child":
		return slices.ContainsFunc(region.Children(), func(child Region) bool { return child.Code == text("other") }), true
	case "resolve":
		codes := r.Lookup(text("parent"), text("input"))
		if codes == nil {
			codes = []string{}
		}
		return codes, true
	case "normalize":
		input := Input{Country: text("country"), AdministrativeArea: text("administrative_area"), Locality: text("locality")}
		if latitude, ok := args["latitude"].(float64); ok {
			input.Latitude = &latitude
		}
		if longitude, ok := args["longitude"].(float64); ok {
			input.Longitude = &longitude
		}
		result := r.Normalize(input)
		return map[string]any{"region": optional(result.Code, true), "reason": optional(result.Reason, true)}, true
	}
	return nil, false
}
