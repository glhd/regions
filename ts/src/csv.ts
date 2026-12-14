/** Reads CSV text with a header row into one record per row (RFC 4180 quoting). */
export function readCsv(text: string): Record<string, string>[] {
	const records: string[][] = []
	let record: string[] = []
	let field = ''
	let quoted = false

	for (let i = 0; i < text.length; i++) {
		const char = text[i]
		if (quoted) {
			if (char !== '"') {
				field += char
			} else if (text[i + 1] === '"') {
				field += '"'
				i++
			} else {
				quoted = false
			}
		} else if (char === '"') {
			quoted = true
		} else if (char === ',') {
			record.push(field)
			field = ''
		} else if (char === '\n' || char === '\r') {
			if (char === '\r' && text[i + 1] === '\n') {
				i++
			}
			record.push(field)
			records.push(record)
			record = []
			field = ''
		} else {
			field += char
		}
	}
	if (field !== '' || record.length > 0) {
		record.push(field)
		records.push(record)
	}

	const [header, ...rows] = records
	if (!header) {
		return []
	}
	return rows.map(values => Object.fromEntries(header.map((column, i) => [column, values[i] ?? ''])))
}
