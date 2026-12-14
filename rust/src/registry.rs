use std::collections::{BTreeSet, HashMap, HashSet};
use std::fs::File;
use std::io::Read;
use std::path::Path;
use std::sync::{Arc, OnceLock, RwLock};

use sha2::{Digest, Sha256};

use crate::region::{parent_code, Kind};
use crate::slug::slugify;

pub const STATUS_ACTIVE: &str = "active";
pub const STATUS_DEPRECATED: &str = "deprecated";

const EMBEDDED_REGIONS: &str = include_str!("../data/regions.csv");
const EMBEDDED_ALIASES: &str = include_str!("../data/aliases.csv");

/// One region in the ledger.
#[derive(Clone, Debug, Default, PartialEq, Eq)]
pub struct Row {
    pub code: String,
    pub kind: String,
    pub name: String,
    pub slug: String,
    pub geoname_id: String,
    pub population: String,
    pub latitude: String,
    pub longitude: String,
    pub status: String,
    pub replaced_by: String,
}

/// Names a region within a parent ("" for the top level).
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Alias {
    pub parent_code: String,
    pub alias: String,
    pub code: String,
}

#[derive(Default)]
struct KeyIndex(HashMap<String, HashMap<String, BTreeSet<String>>>);

impl KeyIndex {
    fn add(&mut self, parent: &str, key: String, code: &str) {
        if key.is_empty() {
            return;
        }
        self.0
            .entry(parent.to_string())
            .or_default()
            .entry(key)
            .or_default()
            .insert(code.to_string());
    }

    fn codes(&self, parent: &str, key: &str) -> Vec<String> {
        self.0
            .get(parent)
            .and_then(|keys| keys.get(key))
            .map(|codes| codes.iter().cloned().collect())
            .unwrap_or_default()
    }
}

/// Region data loaded from the ledger. Countries, subdivisions and their aliases are
/// embedded; localities are large, so they load only on request.
#[derive(Default)]
pub struct Registry {
    pub regions: HashMap<String, Row>,
    pub localities: HashMap<String, Row>,
    pub aliases: Vec<Alias>,
    pub locality_aliases: Vec<Alias>,
    region_keys: KeyIndex,
    alias_keys: KeyIndex,
    locality_keys: KeyIndex,
    locality_alias_keys: KeyIndex,
    locality_regions: HashSet<String>,
}

fn default_slot() -> &'static RwLock<Option<Arc<Registry>>> {
    static SLOT: OnceLock<RwLock<Option<Arc<Registry>>>> = OnceLock::new();
    SLOT.get_or_init(|| RwLock::new(None))
}

/// The shared registry, loading the embedded data the first time.
pub fn default_registry() -> Arc<Registry> {
    if let Some(registry) = default_slot().read().unwrap().as_ref() {
        return registry.clone();
    }
    let mut slot = default_slot().write().unwrap();
    slot.get_or_insert_with(|| Arc::new(Registry::embedded()))
        .clone()
}

/// Replace the shared registry, such as with one that has localities loaded.
pub fn set_default_registry(registry: Arc<Registry>) {
    *default_slot().write().unwrap() = Some(registry);
}

fn read_csv<R: Read>(reader: R) -> Result<Vec<HashMap<String, String>>, csv::Error> {
    let mut reader = csv::Reader::from_reader(reader);
    let headers = reader.headers()?.clone();
    reader
        .records()
        .map(|record| {
            let record = record?;
            Ok(headers
                .iter()
                .map(String::from)
                .zip(record.iter().map(String::from))
                .collect())
        })
        .collect()
}

fn to_row(mut values: HashMap<String, String>) -> Row {
    let mut take = |key: &str| values.remove(key).unwrap_or_default();
    Row {
        code: take("code"),
        kind: take("kind"),
        name: take("name"),
        slug: take("slug"),
        geoname_id: take("geoname_id"),
        population: take("population"),
        latitude: take("latitude"),
        longitude: take("longitude"),
        status: take("status"),
        replaced_by: take("replaced_by"),
    }
}

fn to_alias(mut values: HashMap<String, String>) -> Alias {
    Alias {
        parent_code: values.remove("parent_code").unwrap_or_default(),
        alias: values.remove("alias").unwrap_or_default(),
        code: values.remove("code").unwrap_or_default(),
    }
}

impl Registry {
    /// A registry with the embedded countries, subdivisions and aliases.
    pub fn embedded() -> Self {
        let mut registry = Registry::default();
        registry
            .load(EMBEDDED_REGIONS.as_bytes(), EMBEDDED_ALIASES.as_bytes())
            .expect("embedded region data is valid");
        registry
    }

    /// Load regions.csv and aliases.csv.
    pub fn load<R: Read, A: Read>(&mut self, regions: R, aliases: A) -> Result<(), csv::Error> {
        for values in read_csv(regions)? {
            let row = to_row(values);
            if row.status == STATUS_ACTIVE {
                let (parent, own) = if row.kind == Kind::Subdivision.as_str() {
                    (&row.code[..2], &row.code[3..])
                } else {
                    ("", row.code.as_str())
                };
                for key in [own, row.slug.as_str(), row.name.as_str()] {
                    self.region_keys.add(parent, slugify(key), &row.code);
                }
            }
            self.regions.insert(row.code.clone(), row);
        }

        for values in read_csv(aliases)? {
            let alias = to_alias(values);
            self.alias_keys
                .add(&alias.parent_code, alias.alias.clone(), &alias.code);
            self.aliases.push(alias);
        }
        Ok(())
    }

    /// Load localities.csv and, optionally, locality-aliases.csv.
    pub fn load_localities<P: AsRef<Path>>(
        &mut self,
        localities: P,
        aliases: Option<P>,
    ) -> Result<(), csv::Error> {
        for values in read_csv(File::open(localities)?)? {
            let row = to_row(values);
            if row.status == STATUS_ACTIVE {
                let subdivision = parent_code(&row.code).unwrap_or_default();
                self.locality_regions.insert(row.code[..2].to_string());
                self.locality_regions.insert(subdivision.to_string());
                self.locality_keys
                    .add(subdivision, slugify(&row.name), &row.code);
            }
            self.localities.insert(row.code.clone(), row);
        }

        if let Some(aliases) = aliases {
            for values in read_csv(File::open(aliases)?)? {
                let alias = to_alias(values);
                self.locality_alias_keys
                    .add(&alias.parent_code, alias.alias.clone(), &alias.code);
                self.locality_aliases.push(alias);
            }
        }
        Ok(())
    }

    /// The ledger row for a code.
    pub fn row(&self, code: &str) -> Option<&Row> {
        self.regions.get(code).or_else(|| self.localities.get(code))
    }

    /// The codes of the active regions directly below a code, sorted: countries under the
    /// world, subdivisions under a country, and loaded localities under a subdivision.
    pub fn child_codes(&self, code: &str) -> Vec<String> {
        let (rows, prefix) = match Kind::of(code) {
            Kind::World => (&self.regions, None),
            Kind::Country => (&self.regions, Some(format!("{code}-"))),
            Kind::Subdivision => (&self.localities, Some(format!("{code}/"))),
            Kind::Locality => return Vec::new(),
        };
        let mut codes: Vec<String> = rows
            .values()
            .filter(|row| row.status == STATUS_ACTIVE)
            .filter(|row| match &prefix {
                Some(prefix) => row.code.starts_with(prefix.as_str()),
                None => row.kind == Kind::Country.as_str(),
            })
            .map(|row| row.code.clone())
            .collect();
        codes.sort();
        codes
    }

    /// Whether locality data is loaded for a country or a subdivision.
    pub fn has_localities(&self, code: &str) -> bool {
        self.locality_regions.contains(code)
    }

    /// Codes a piece of text names directly under a parent (None for the top level):
    /// a code, slug or name first, then an alias.
    pub fn lookup(&self, parent: Option<&str>, text: &str) -> Vec<String> {
        let parent = parent.unwrap_or("");
        let key = slugify(text);
        let codes = self.region_keys.codes(parent, &key);
        if codes.is_empty() {
            self.alias_keys.codes(parent, &key)
        } else {
            codes
        }
    }

    /// Localities in a subdivision whose name, or alias, has the key.
    pub fn lookup_locality(&self, subdivision: &str, key: &str, aliases: bool) -> Vec<String> {
        if aliases {
            self.locality_alias_keys.codes(subdivision, key)
        } else {
            self.locality_keys.codes(subdivision, key)
        }
    }

    /// The canonical hash of the loaded "regions" or "localities" set.
    pub fn digest(&self, set: &str) -> String {
        let (rows, aliases, prefix) = if set == "localities" {
            (&self.localities, &self.locality_aliases, "L")
        } else {
            (&self.regions, &self.aliases, "R")
        };

        let mut codes: Vec<&String> = rows.keys().collect();
        codes.sort();

        let mut hash = Sha256::new();
        for code in codes {
            let row = &rows[code];
            hash.update(format!(
                "{}\t{}\t{}\t{}\t{}\t{}\t{}\n",
                prefix, row.code, row.kind, row.name, row.slug, row.geoname_id, row.status
            ));
        }

        let mut lines: Vec<String> = aliases
            .iter()
            .map(|alias| {
                format!(
                    "A\t{}\t{}\t{}\n",
                    alias.parent_code, alias.alias, alias.code
                )
            })
            .collect();
        lines.sort();
        for line in lines {
            hash.update(line);
        }

        hash.finalize()
            .iter()
            .map(|byte| format!("{byte:02x}"))
            .collect()
    }
}
