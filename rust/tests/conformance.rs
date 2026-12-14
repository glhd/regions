//! Runs the shared fixtures in spec/fixtures, which the PHP and Go packages also run.

use std::fs;
use std::path::PathBuf;
use std::sync::{Arc, OnceLock};

use glhd_regions::{set_default_registry, slugify, Input, Region, Registry};
use serde_json::{json, Value};

fn root() -> PathBuf {
    PathBuf::from(env!("CARGO_MANIFEST_DIR")).join("..")
}

fn registry() -> Arc<Registry> {
    static REGISTRY: OnceLock<Arc<Registry>> = OnceLock::new();
    REGISTRY
        .get_or_init(|| {
            let mut registry = Registry::embedded();
            registry
                .load_localities(
                    root().join("data/localities.csv"),
                    Some(root().join("data/locality-aliases.csv")),
                )
                .expect("locality data loads");
            let registry = Arc::new(registry);
            set_default_registry(registry.clone());
            registry
        })
        .clone()
}

fn perform(registry: &Registry, op: &str, args: &Value) -> Option<Value> {
    let text = |key: &str| {
        args.get(key)
            .and_then(Value::as_str)
            .unwrap_or("")
            .to_string()
    };
    let region = || Region { code: text("code") };
    let codes = |regions: Vec<Region>| {
        json!(regions
            .into_iter()
            .map(|region| region.code)
            .collect::<Vec<_>>())
    };

    Some(match op {
        "slugify" => json!(slugify(&text("input"))),
        "parse" => match Region::try_from(&text("code")) {
            Some(parsed) => json!({"code": parsed.code, "kind": parsed.kind().as_str()}),
            None => Value::Null,
        },
        "parent" => json!(region().parent().map(|parent| parent.code)),
        "ancestors" => codes(region().ancestors()),
        "self_and_ancestors" => json!(region().self_and_ancestor_codes()),
        "contains" => json!(region().contains(&text("other"))),
        "country" => json!(region().country().map(|country| country.code)),
        "descendant_pattern" => json!(region().descendant_pattern()),
        "children" => codes(region().children()),
        "has_child" => json!(region()
            .children()
            .iter()
            .any(|child| child.code == text("other"))),
        "name" => json!(region().name()),
        "slug" => json!(region().slug()),
        "resolve" => {
            json!(registry.lookup(args.get("parent").and_then(Value::as_str), &text("input")))
        }
        "normalize" => {
            let (country, area, locality) = (
                text("country"),
                text("administrative_area"),
                text("locality"),
            );
            let result = registry.normalize(&Input {
                country: &country,
                administrative_area: &area,
                locality: &locality,
                latitude: args.get("latitude").and_then(Value::as_f64),
                longitude: args.get("longitude").and_then(Value::as_f64),
            });
            json!({"region": result.region, "reason": result.reason.map(|reason| reason.as_str())})
        }
        _ => return None,
    })
}

#[test]
fn fixtures() {
    let registry = registry();
    let mut paths: Vec<_> = fs::read_dir(root().join("spec/fixtures"))
        .unwrap()
        .map(|entry| entry.unwrap().path())
        .filter(|path| {
            path.extension()
                .is_some_and(|extension| extension == "json")
        })
        .collect();
    paths.sort();
    assert!(!paths.is_empty(), "no fixtures found");

    let mut failures = Vec::new();
    for path in paths {
        let fixture: Value = serde_json::from_str(&fs::read_to_string(&path).unwrap()).unwrap();
        let name = path.file_name().unwrap().to_string_lossy().to_string();

        for (index, case) in fixture["cases"].as_array().unwrap().iter().enumerate() {
            let op = case["op"].as_str().unwrap();
            match perform(&registry, op, &case["args"]) {
                None => failures.push(format!(
                    "{name} #{index}: the Rust runner has no mapping for the '{op}' operation"
                )),
                Some(actual) if actual != case["expect"] => failures.push(format!(
                    "{name} #{index} {op} {}: got {actual}, want {}",
                    case["args"], case["expect"]
                )),
                _ => {}
            }
        }
    }

    assert!(
        failures.is_empty(),
        "{} fixture failures:\n{}",
        failures.len(),
        failures.join("\n")
    );
}

#[test]
fn digests_match_manifest() {
    let registry = registry();
    let manifest: Value =
        serde_json::from_str(&fs::read_to_string(root().join("data/manifest.json")).unwrap())
            .unwrap();

    for set in ["regions", "localities"] {
        assert_eq!(
            registry.digest(set),
            manifest["digests"][set].as_str().unwrap(),
            "{set} digest"
        );
    }
}
