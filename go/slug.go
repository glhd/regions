package regions

import (
	"strings"
	"unicode"

	"golang.org/x/text/unicode/norm"
)

// Letters that NFKD doesn't decompose into ASCII (spec/api.md, slugify step 1).
var transliterations = strings.NewReplacer(
	"ß", "ss", "ẞ", "SS", "æ", "ae", "Æ", "AE", "ø", "o", "Ø", "O", "œ", "oe", "Œ", "OE",
	"đ", "d", "Đ", "D", "ł", "l", "Ł", "L", "þ", "th", "Þ", "TH", "ð", "d", "Ð", "D",
	"ı", "i", "ħ", "h", "Ħ", "H",
)

// Slugify is the slug function every implementation shares. Region slugs, locality
// keys and lookup keys all go through it.
func Slugify(value string) string {
	value = norm.NFKD.String(transliterations.Replace(value))

	var out strings.Builder
	pendingDash := false

	for _, r := range value {
		switch {
		case unicode.Is(unicode.Mn, r):
			continue
		case r == '\'' || r == '’' || r == '‘' || r == 'ʻ' || r == '`' || r == '.':
			// Apostrophes and periods join their neighbors: "St. John's" is "st-johns"
			continue
		case r >= 'A' && r <= 'Z':
			r += 'a' - 'A'
		}

		if (r >= 'a' && r <= 'z') || (r >= '0' && r <= '9') {
			if pendingDash && out.Len() > 0 {
				out.WriteByte('-')
			}
			pendingDash = false
			out.WriteRune(r)
		} else {
			pendingDash = true
		}
	}

	return out.String()
}
