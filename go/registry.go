package regions

import (
	"crypto/sha256"
	"embed"
	"encoding/csv"
	"encoding/hex"
	"fmt"
	"io"
	"os"
	"sort"
	"strings"
	"sync"
)

const (
	StatusActive     = "active"
	StatusDeprecated = "deprecated"
)

//go:embed data/regions.csv data/aliases.csv
var embedded embed.FS

// Row is one region in the ledger.
type Row struct {
	Code, Kind, Name, Slug, GeonameID, Population, Latitude, Longitude, Status, ReplacedBy string
}

// Alias names a region within a parent ("" for the top level).
type Alias struct {
	ParentCode, Alias, Code string
}

type keyIndex map[string]map[string]map[string]struct{}

func (index keyIndex) add(parent, key, code string) {
	if key == "" {
		return
	}
	if index[parent] == nil {
		index[parent] = map[string]map[string]struct{}{}
	}
	if index[parent][key] == nil {
		index[parent][key] = map[string]struct{}{}
	}
	index[parent][key][code] = struct{}{}
}

func (index keyIndex) codes(parent, key string) []string {
	set := index[parent][key]
	codes := make([]string, 0, len(set))
	for code := range set {
		codes = append(codes, code)
	}
	sort.Strings(codes)
	return codes
}

// Registry holds region data loaded from the ledger. Countries, subdivisions and their
// aliases are embedded; localities are large, so they load only on request.
type Registry struct {
	Regions         map[string]Row
	Localities      map[string]Row
	Aliases         []Alias
	LocalityAliases []Alias

	regionKeys        keyIndex
	aliasKeys         keyIndex
	localityKeys      keyIndex
	localityAliasKeys keyIndex
	localityRegions   map[string]bool
}

var (
	defaultRegistry *Registry
	defaultOnce     sync.Once
	defaultMutex    sync.RWMutex
)

// Default returns the shared registry, loading the embedded data the first time.
func Default() *Registry {
	defaultOnce.Do(func() {
		if defaultRegistry == nil {
			defaultRegistry = Embedded()
		}
	})
	defaultMutex.RLock()
	defer defaultMutex.RUnlock()
	return defaultRegistry
}

// SetDefault replaces the shared registry, such as with one that has localities loaded.
func SetDefault(registry *Registry) {
	defaultOnce.Do(func() {})
	defaultMutex.Lock()
	defer defaultMutex.Unlock()
	defaultRegistry = registry
}

// NewRegistry returns an empty registry.
func NewRegistry() *Registry {
	return &Registry{
		Regions:           map[string]Row{},
		Localities:        map[string]Row{},
		regionKeys:        keyIndex{},
		aliasKeys:         keyIndex{},
		localityKeys:      keyIndex{},
		localityAliasKeys: keyIndex{},
		localityRegions:   map[string]bool{},
	}
}

// Embedded returns a registry with the embedded countries, subdivisions and aliases.
func Embedded() *Registry {
	registry := NewRegistry()
	regions, _ := embedded.Open("data/regions.csv")
	aliases, _ := embedded.Open("data/aliases.csv")
	if err := registry.Load(regions, aliases); err != nil {
		panic(err)
	}
	return registry
}

func readCsv(reader io.Reader) ([]map[string]string, error) {
	records, err := csv.NewReader(reader).ReadAll()
	if err != nil {
		return nil, err
	}
	if len(records) == 0 {
		return nil, nil
	}
	rows := make([]map[string]string, 0, len(records)-1)
	for _, record := range records[1:] {
		row := make(map[string]string, len(record))
		for i, column := range records[0] {
			row[column] = record[i]
		}
		rows = append(rows, row)
	}
	return rows, nil
}

func toRow(row map[string]string) Row {
	return Row{row["code"], row["kind"], row["name"], row["slug"], row["geoname_id"], row["population"],
		row["latitude"], row["longitude"], row["status"], row["replaced_by"]}
}

// Load reads regions.csv and aliases.csv.
func (r *Registry) Load(regions, aliases io.Reader) error {
	rows, err := readCsv(regions)
	if err != nil {
		return err
	}
	for _, values := range rows {
		row := toRow(values)
		r.Regions[row.Code] = row
		if row.Status != StatusActive {
			continue
		}
		parent := ""
		own := row.Code
		if row.Kind == string(KindSubdivision) {
			parent, own = row.Code[:2], row.Code[3:]
		}
		for _, key := range []string{own, row.Slug, row.Name} {
			r.regionKeys.add(parent, Slugify(key), row.Code)
		}
	}

	aliasRows, err := readCsv(aliases)
	if err != nil {
		return err
	}
	for _, values := range aliasRows {
		alias := Alias{values["parent_code"], values["alias"], values["code"]}
		r.Aliases = append(r.Aliases, alias)
		r.aliasKeys.add(alias.ParentCode, alias.Alias, alias.Code)
	}
	return nil
}

// LoadLocalities reads localities.csv and, when the path isn't empty, locality-aliases.csv.
func (r *Registry) LoadLocalities(localitiesPath, aliasesPath string) error {
	file, err := os.Open(localitiesPath)
	if err != nil {
		return err
	}
	defer file.Close()
	rows, err := readCsv(file)
	if err != nil {
		return err
	}
	for _, values := range rows {
		row := toRow(values)
		r.Localities[row.Code] = row
		if row.Status != StatusActive {
			continue
		}
		subdivision := row.Code[:strings.Index(row.Code, "/")]
		r.localityRegions[row.Code[:2]] = true
		r.localityRegions[subdivision] = true
		r.localityKeys.add(subdivision, Slugify(row.Name), row.Code)
	}

	if aliasesPath == "" {
		return nil
	}
	aliasFile, err := os.Open(aliasesPath)
	if err != nil {
		return err
	}
	defer aliasFile.Close()
	aliasRows, err := readCsv(aliasFile)
	if err != nil {
		return err
	}
	for _, values := range aliasRows {
		alias := Alias{values["parent_code"], values["alias"], values["code"]}
		r.LocalityAliases = append(r.LocalityAliases, alias)
		r.localityAliasKeys.add(alias.ParentCode, alias.Alias, alias.Code)
	}
	return nil
}

// Row returns the ledger row for a code.
func (r *Registry) Row(code string) (Row, bool) {
	if row, ok := r.Regions[code]; ok {
		return row, true
	}
	row, ok := r.Localities[code]
	return row, ok
}

// ChildCodes returns the codes of the active regions directly below a code, sorted: countries
// under the world, subdivisions under a country, and loaded localities under a subdivision.
func (r *Registry) ChildCodes(code string) []string {
	rows, prefix := r.Regions, code+"-"
	switch KindOf(code) {
	case KindWorld:
		prefix = ""
	case KindSubdivision:
		rows, prefix = r.Localities, code+"/"
	case KindLocality:
		return []string{}
	}

	codes := []string{}
	for child, row := range rows {
		isChild := strings.HasPrefix(child, prefix)
		if prefix == "" {
			isChild = row.Kind == string(KindCountry)
		}
		if isChild && row.Status == StatusActive {
			codes = append(codes, child)
		}
	}
	sort.Strings(codes)
	return codes
}

// HasLocalities reports whether locality data is loaded for a country or a subdivision.
func (r *Registry) HasLocalities(code string) bool {
	return r.localityRegions[code]
}

// Lookup returns the codes a piece of text names directly under a parent ("" for the
// top level): a code, slug or name first, then an alias.
func (r *Registry) Lookup(parent, text string) []string {
	key := Slugify(text)
	if codes := r.regionKeys.codes(parent, key); len(codes) > 0 {
		return codes
	}
	return r.aliasKeys.codes(parent, key)
}

// LookupLocality returns localities in a subdivision whose name, or alias, has the key.
func (r *Registry) LookupLocality(subdivision, key string, aliases bool) []string {
	if aliases {
		return r.localityAliasKeys.codes(subdivision, key)
	}
	return r.localityKeys.codes(subdivision, key)
}

// Digest is the canonical hash of the loaded "regions" or "localities" set.
func (r *Registry) Digest(set string) string {
	rows, aliases, prefix := r.Regions, r.Aliases, "R"
	if set == "localities" {
		rows, aliases, prefix = r.Localities, r.LocalityAliases, "L"
	}

	codes := make([]string, 0, len(rows))
	for code := range rows {
		codes = append(codes, code)
	}
	sort.Strings(codes)

	hash := sha256.New()
	for _, code := range codes {
		row := rows[code]
		fmt.Fprintf(hash, "%s\t%s\t%s\t%s\t%s\t%s\t%s\n", prefix, row.Code, row.Kind, row.Name, row.Slug, row.GeonameID, row.Status)
	}

	lines := make([]string, 0, len(aliases))
	for _, alias := range aliases {
		lines = append(lines, fmt.Sprintf("A\t%s\t%s\t%s\n", alias.ParentCode, alias.Alias, alias.Code))
	}
	sort.Strings(lines)
	for _, line := range lines {
		io.WriteString(hash, line)
	}

	return hex.EncodeToString(hash.Sum(nil))
}
