// Letters that NFKD doesn't decompose into ASCII (spec/api.md, slugify step 1)
const transliterations: Record<string, string> = {
	'ß': 'ss', 'ẞ': 'SS', 'æ': 'ae', 'Æ': 'AE', 'ø': 'o', 'Ø': 'O', 'œ': 'oe', 'Œ': 'OE',
	'đ': 'd', 'Đ': 'D', 'ł': 'l', 'Ł': 'L', 'þ': 'th', 'Þ': 'TH', 'ð': 'd', 'Ð': 'D',
	'ı': 'i', 'ħ': 'h', 'Ħ': 'H',
}

const untransliterated = new RegExp(`[${Object.keys(transliterations).join('')}]`, 'gu')

/**
 * The slug function every implementation shares. Region slugs, locality keys and
 * lookup keys all go through it.
 */
export function slugify(value: string): string {
	return value
		.replace(untransliterated, letter => transliterations[letter] ?? letter)
		.normalize('NFKD')
		.replace(/\p{Mn}/gu, '')
		.replace(/[A-Z]+/g, letters => letters.toLowerCase())
		// Apostrophes and periods join their neighbors: "St. John's" is "st-johns"
		.replace(/['’‘ʻ`.]/gu, '')
		.replace(/[^a-z0-9]+/g, '-')
		.replace(/^-+|-+$/g, '')
}
