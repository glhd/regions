use std::sync::OnceLock;

use regex::Regex;

use crate::region::{Kind, WORLD};
use crate::registry::Registry;
use crate::slug::slugify;

const NEAREST_KM: f64 = 50.0;
const DOMINANT_POPULATION_FACTOR: i64 = 10;
const EARTH_RADIUS_KM: f64 = 6371.0088;

const LOCALITY_PREFIXES: &[(&str, &str)] = &[
    ("st-", "saint-"),
    ("ste-", "sainte-"),
    ("mt-", "mount-"),
    ("ft-", "fort-"),
    ("n-", "north-"),
    ("s-", "south-"),
    ("e-", "east-"),
    ("w-", "west-"),
];
const LOCALITY_SUFFIXES: &[&str] = &["-township", "-twp"];

/// Why the normalizer stopped above the locality level (spec/api.md).
#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash)]
pub enum FallbackReason {
    CountryMissing,
    CountryNotFound,
    SubdivisionMissing,
    SubdivisionNotFound,
    SubdivisionAmbiguous,
    LocalitiesUnavailable,
    LocalityMissing,
    LocalityNotFound,
    LocalityAmbiguous,
}

impl FallbackReason {
    pub fn as_str(&self) -> &'static str {
        match self {
            FallbackReason::CountryMissing => "country_missing",
            FallbackReason::CountryNotFound => "country_not_found",
            FallbackReason::SubdivisionMissing => "subdivision_missing",
            FallbackReason::SubdivisionNotFound => "subdivision_not_found",
            FallbackReason::SubdivisionAmbiguous => "subdivision_ambiguous",
            FallbackReason::LocalitiesUnavailable => "localities_unavailable",
            FallbackReason::LocalityMissing => "locality_missing",
            FallbackReason::LocalityNotFound => "locality_not_found",
            FallbackReason::LocalityAmbiguous => "locality_ambiguous",
        }
    }
}

/// Raw address parts. Coordinates are used only when both are set and not both zero.
#[derive(Clone, Debug, Default)]
pub struct Input<'a> {
    pub country: &'a str,
    pub administrative_area: &'a str,
    pub locality: &'a str,
    pub latitude: Option<f64>,
    pub longitude: Option<f64>,
}

/// The most specific region found, and why it stopped short of a locality.
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct Normalized {
    pub region: Option<String>,
    pub reason: Option<FallbackReason>,
}

impl Normalized {
    fn new(region: Option<&str>, reason: Option<FallbackReason>) -> Normalized {
        Normalized {
            region: region.map(String::from),
            reason,
        }
    }
}

fn regexes() -> &'static (Regex, Regex, Regex) {
    static REGEXES: OnceLock<(Regex, Regex, Regex)> = OnceLock::new();
    REGEXES.get_or_init(|| {
        (
            Regex::new(r"\([^)]*\)?").unwrap(),
            Regex::new(r"\(([^)]*)\)").unwrap(),
            Regex::new(r"\d+").unwrap(),
        )
    })
}

fn remove_parentheticals(text: &str) -> String {
    regexes().0.replace_all(text, " ").trim().to_string()
}

fn unique(values: Vec<String>) -> Vec<String> {
    let mut out: Vec<String> = Vec::new();
    for value in values {
        if !value.is_empty() && !out.contains(&value) {
            out.push(value);
        }
    }
    out
}

fn text_variants(text: &str) -> Vec<String> {
    let mut variants = vec![
        text.to_string(),
        regexes()
            .2
            .replace_all(&remove_parentheticals(text), "")
            .trim()
            .to_string(),
    ];
    if let Some(captures) = regexes().1.captures(text) {
        variants.push(captures[1].trim().to_string());
    }
    unique(variants)
}

fn expand_prefix(key: &str) -> String {
    for (prefix, expanded) in LOCALITY_PREFIXES {
        if let Some(rest) = key.strip_prefix(prefix) {
            return format!("{expanded}{rest}");
        }
    }
    key.to_string()
}

/// The locality keys to try for a piece of text, in order.
pub fn locality_keys(text: &str) -> Vec<String> {
    let text = remove_parentheticals(text.split(',').next().unwrap_or(""));
    let key = slugify(&text);
    let mut stripped = key.clone();
    for suffix in LOCALITY_SUFFIXES {
        if stripped.ends_with(suffix) && stripped.len() > suffix.len() {
            stripped.truncate(stripped.len() - suffix.len());
            break;
        }
    }
    unique(vec![
        key.clone(),
        expand_prefix(&key),
        stripped.clone(),
        expand_prefix(&stripped),
    ])
}

/// Haversine distance between two points.
pub fn distance_km(latitude1: f64, longitude1: f64, latitude2: f64, longitude2: f64) -> f64 {
    let d_latitude = (latitude2 - latitude1).to_radians();
    let d_longitude = (longitude2 - longitude1).to_radians();
    let a = (d_latitude / 2.0).sin().powi(2)
        + latitude1.to_radians().cos()
            * latitude2.to_radians().cos()
            * (d_longitude / 2.0).sin().powi(2);
    2.0 * EARTH_RADIUS_KM * a.sqrt().min(1.0).asin()
}

impl Registry {
    /// The most specific region the address parts name.
    pub fn normalize(&self, input: &Input) -> Normalized {
        let country = input.country.trim();
        let area = input.administrative_area.trim();
        let locality = input.locality.trim();
        let coordinates = match (input.latitude, input.longitude) {
            (Some(latitude), Some(longitude)) if !(latitude == 0.0 && longitude == 0.0) => {
                Some((latitude, longitude))
            }
            _ => None,
        };

        if country.is_empty() {
            return Normalized::new(None, Some(FallbackReason::CountryMissing));
        }

        let top = self.lookup_variants(None, country);
        if top.len() != 1 || top[0] == WORLD {
            return Normalized::new(None, Some(FallbackReason::CountryNotFound));
        }

        let region = top[0].clone();
        let mut hint = String::new();

        let subdivision = if Kind::of(&region) == Kind::Country {
            if area.is_empty() {
                return Normalized::new(Some(&region), Some(FallbackReason::SubdivisionMissing));
            }
            let candidates = self.lookup_variants(Some(&region), area);
            match candidates.len() {
                0 => {
                    return Normalized::new(
                        Some(&region),
                        Some(FallbackReason::SubdivisionNotFound),
                    )
                }
                1 => {}
                _ => {
                    return Normalized::new(
                        Some(&region),
                        Some(FallbackReason::SubdivisionAmbiguous),
                    )
                }
            }
            // An alias can name a country: military mail resolves to US, Palau typed as a state to PW
            if Kind::of(&candidates[0]) != Kind::Subdivision {
                return Normalized::new(Some(&candidates[0]), None);
            }
            candidates[0].clone()
        } else {
            if !area.is_empty() && !self.names_subdivision(&region, area) {
                hint = area.to_string();
            }
            region
        };

        if !self.has_localities(&subdivision[..2]) {
            return Normalized::new(
                Some(&subdivision),
                Some(FallbackReason::LocalitiesUnavailable),
            );
        }
        if locality.is_empty() && hint.is_empty() {
            return Normalized::new(Some(&subdivision), Some(FallbackReason::LocalityMissing));
        }

        let mut result = self.match_locality(&subdivision, locality, coordinates);
        if result == Err(FallbackReason::LocalityNotFound) && !hint.is_empty() {
            result = self.match_locality(&subdivision, &hint, coordinates);
        }

        match result {
            Ok(code) => Normalized::new(Some(&code), None),
            Err(reason) => Normalized::new(Some(&subdivision), Some(reason)),
        }
    }

    fn lookup_variants(&self, parent: Option<&str>, text: &str) -> Vec<String> {
        for variant in text_variants(text) {
            let codes = self.lookup(parent, &variant);
            if !codes.is_empty() {
                return codes;
            }
        }
        Vec::new()
    }

    fn names_subdivision(&self, subdivision: &str, text: &str) -> bool {
        let matches = |codes: Vec<String>| codes.len() == 1 && codes[0] == subdivision;
        matches(self.lookup_variants(Some(&subdivision[..2]), text))
            || matches(self.lookup_variants(None, text))
    }

    fn match_locality(
        &self,
        subdivision: &str,
        text: &str,
        coordinates: Option<(f64, f64)>,
    ) -> Result<String, FallbackReason> {
        let candidates = self.locality_candidates(subdivision, text);
        match candidates.len() {
            0 => Err(FallbackReason::LocalityNotFound),
            1 => Ok(candidates[0].clone()),
            _ => self
                .pick(&candidates, coordinates)
                .ok_or(FallbackReason::LocalityAmbiguous),
        }
    }

    fn locality_candidates(&self, subdivision: &str, text: &str) -> Vec<String> {
        let keys = locality_keys(text);
        for aliases in [false, true] {
            for key in &keys {
                let codes = self.lookup_locality(subdivision, key, aliases);
                if !codes.is_empty() {
                    return codes;
                }
            }
        }
        Vec::new()
    }

    fn pick(&self, candidates: &[String], coordinates: Option<(f64, f64)>) -> Option<String> {
        let mut rows: Vec<_> = candidates
            .iter()
            .filter_map(|code| self.row(code))
            .collect();

        if let Some((latitude, longitude)) = coordinates {
            let mut nearest: Option<(&str, f64)> = None;
            for row in &rows {
                let distance = distance_km(
                    latitude,
                    longitude,
                    row.latitude.parse().unwrap_or(0.0),
                    row.longitude.parse().unwrap_or(0.0),
                );
                if nearest.map_or(true, |(_, best)| distance < best) {
                    nearest = Some((&row.code, distance));
                }
            }
            if let Some((code, distance)) = nearest {
                if distance <= NEAREST_KM {
                    return Some(code.to_string());
                }
            }
        }

        let population = |row: &&crate::registry::Row| row.population.parse::<i64>().unwrap_or(0);
        // A stable sort keeps code order among equal populations
        rows.sort_by_key(|row| std::cmp::Reverse(population(row)));

        let (top, runner_up) = (population(&rows[0]), population(&rows[1]));
        (top > 0 && top >= DOMINANT_POPULATION_FACTOR * runner_up).then(|| rows[0].code.clone())
    }
}
