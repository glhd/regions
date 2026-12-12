//! Stable codes and slugs for the world's countries, subdivisions and localities.
//!
//! The behavior is specified in `spec/api.md` in the repository and checked against the
//! same fixtures as the PHP and Go packages.

mod normalizer;
mod region;
mod registry;
mod slug;

pub use normalizer::{distance_km, locality_keys, FallbackReason, Input, Normalized};
pub use region::{parent_code, Kind, Region, WORLD};
pub use registry::{
    default_registry, set_default_registry, Alias, Registry, Row, STATUS_ACTIVE, STATUS_DEPRECATED,
};
pub use slug::slugify;

/// Normalize raw address parts with the shared registry.
pub fn normalize(input: &Input) -> Normalized {
    default_registry().normalize(input)
}
