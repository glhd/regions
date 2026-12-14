use std::fmt;
use std::sync::OnceLock;

use regex::Regex;

use crate::registry::default_registry;

/// The code for the whole world.
pub const WORLD: &str = "001";

fn pattern() -> &'static Regex {
    static PATTERN: OnceLock<Regex> = OnceLock::new();
    PATTERN.get_or_init(|| {
        Regex::new(r"^(?:001|[A-Z]{2}(?:-[A-Z0-9]{1,3}(?:/[a-z0-9]+(?:-[a-z0-9]+)*)?)?)$").unwrap()
    })
}

/// A region's level.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash)]
pub enum Kind {
    World,
    Country,
    Subdivision,
    Locality,
}

impl Kind {
    /// A code's kind, from its shape.
    pub fn of(code: &str) -> Kind {
        if code == WORLD {
            Kind::World
        } else if code.contains('/') {
            Kind::Locality
        } else if code.contains('-') {
            Kind::Subdivision
        } else {
            Kind::Country
        }
    }

    pub fn as_str(&self) -> &'static str {
        match self {
            Kind::World => "world",
            Kind::Country => "country",
            Kind::Subdivision => "subdivision",
            Kind::Locality => "locality",
        }
    }
}

/// The code of a code's parent, or None for the world.
pub fn parent_code(code: &str) -> Option<&str> {
    match Kind::of(code) {
        Kind::World => None,
        Kind::Country => Some(WORLD),
        Kind::Subdivision => Some(&code[..2]),
        Kind::Locality => code.split_once('/').map(|(subdivision, _)| subdivision),
    }
}

/// A region identified by its code: 001, US, US-PA or US-PA/philadelphia.
#[derive(Clone, Debug, PartialEq, Eq, Hash, PartialOrd, Ord)]
pub struct Region {
    pub code: String,
}

impl Region {
    /// The region for a known code.
    pub fn try_from(code: &str) -> Option<Region> {
        if !pattern().is_match(code) {
            return None;
        }
        let registry = default_registry();
        if Kind::of(code) != Kind::Locality {
            return registry.row(code).map(|_| Region::unchecked(code));
        }
        // Without locality data loaded, a well-formed locality under a known subdivision is accepted
        registry.row(parent_code(code)?)?;
        if registry.has_localities(&code[..2]) {
            registry.row(code)?;
        }
        Some(Region::unchecked(code))
    }

    pub fn world() -> Region {
        Region::unchecked(WORLD)
    }

    fn unchecked(code: &str) -> Region {
        Region {
            code: code.to_string(),
        }
    }

    pub fn kind(&self) -> Kind {
        Kind::of(&self.code)
    }

    pub fn parent(&self) -> Option<Region> {
        parent_code(&self.code).map(Region::unchecked)
    }

    /// Ancestors, nearest first, ending with the world.
    pub fn ancestors(&self) -> Vec<Region> {
        let mut ancestors = Vec::new();
        let mut current = self.parent();
        while let Some(region) = current {
            current = region.parent();
            ancestors.push(region);
        }
        ancestors
    }

    /// This code and every ancestor's, for "what applies here" queries.
    pub fn self_and_ancestor_codes(&self) -> Vec<String> {
        std::iter::once(self.code.clone())
            .chain(self.ancestors().into_iter().map(|region| region.code))
            .collect()
    }

    /// A region contains itself and everything below it.
    pub fn contains(&self, other: &str) -> bool {
        let mut code = Some(other);
        while let Some(current) = code {
            if current == self.code {
                return true;
            }
            code = parent_code(current);
        }
        false
    }

    /// The LIKE pattern for strict descendants, used alongside an equality check.
    pub fn descendant_pattern(&self) -> Option<String> {
        match self.kind() {
            Kind::Country => Some(format!("{}-%", self.code)),
            Kind::Subdivision => Some(format!("{}/%", self.code)),
            Kind::World | Kind::Locality => None,
        }
    }

    pub fn country(&self) -> Option<Region> {
        match self.kind() {
            Kind::World => None,
            _ => Some(Region::unchecked(&self.code[..2])),
        }
    }

    /// The known regions directly below this one, sorted by code.
    pub fn children(&self) -> Vec<Region> {
        default_registry()
            .child_codes(&self.code)
            .iter()
            .map(|code| Region::unchecked(code))
            .collect()
    }

    pub fn name(&self) -> Option<String> {
        default_registry()
            .row(&self.code)
            .map(|row| row.name.clone())
    }

    pub fn slug(&self) -> Option<String> {
        match self.code.split_once('/') {
            Some((_, key)) => Some(key.to_string()),
            None => default_registry()
                .row(&self.code)
                .map(|row| row.slug.clone()),
        }
    }
}

impl fmt::Display for Region {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str(&self.code)
    }
}
