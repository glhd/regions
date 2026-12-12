use unicode_general_category::{get_general_category, GeneralCategory};
use unicode_normalization::UnicodeNormalization;

/// Letters that NFKD doesn't decompose into ASCII (spec/api.md, slugify step 1).
const TRANSLITERATIONS: &[(char, &str)] = &[
    ('ß', "ss"),
    ('ẞ', "SS"),
    ('æ', "ae"),
    ('Æ', "AE"),
    ('ø', "o"),
    ('Ø', "O"),
    ('œ', "oe"),
    ('Œ', "OE"),
    ('đ', "d"),
    ('Đ', "D"),
    ('ł', "l"),
    ('Ł', "L"),
    ('þ', "th"),
    ('Þ', "TH"),
    ('ð', "d"),
    ('Ð', "D"),
    ('ı', "i"),
    ('ħ', "h"),
    ('Ħ', "H"),
];

/// The slug function every implementation shares. Region slugs, locality keys and
/// lookup keys all go through it.
pub fn slugify(value: &str) -> String {
    let mut transliterated = String::with_capacity(value.len());
    for c in value.chars() {
        match TRANSLITERATIONS.iter().find(|(from, _)| *from == c) {
            Some((_, to)) => transliterated.push_str(to),
            None => transliterated.push(c),
        }
    }

    let mut out = String::with_capacity(transliterated.len());
    let mut pending_dash = false;

    for c in transliterated.nfkd() {
        if get_general_category(c) == GeneralCategory::NonspacingMark {
            continue;
        }
        // Apostrophes and periods join their neighbors: "St. John's" is "st-johns"
        if matches!(c, '\'' | '’' | '‘' | 'ʻ' | '`' | '.') {
            continue;
        }
        let c = c.to_ascii_lowercase();
        if c.is_ascii_lowercase() || c.is_ascii_digit() {
            if pending_dash && !out.is_empty() {
                out.push('-');
            }
            pending_dash = false;
            out.push(c);
        } else {
            pending_dash = true;
        }
    }

    out
}
