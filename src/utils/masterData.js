const normalized = value => String(value || '').trim().replace(/\s+/gu, ' ').toLowerCase()
export const recordFlag = value => value === true || value === 1 || value === '1'

/** Group identities for display only; retain the real record of every scope. */
export function groupMasterData(scopes, kind) {
	const groups = new Map()
	const parentField = kind === 'categories' ? 'parent_category_id' : 'parent_payment_partner_id'
	for (const scope of scopes) {
		const records = scope[kind] || []
		const parentKeys = new Map()
		// Compute each root's actual grouping key first. Legacy duplicate names
		// in a scope receive distinct keys, so their children stay with the right ID.
		const roots = records.filter(record => !Number(record[parentField]))
		const children = records.filter(record => Number(record[parentField]) > 0)
		for (const record of [...roots, ...children]) {
			const parentId = Number(record[parentField])
			const parentKey = parentId ? parentKeys.get(parentId) ?? JSON.stringify(['missing', parentId]) : ''
			const base = JSON.stringify([record.type, parentKey, normalized(record.name)])
			let key = base
			let duplicate = 1
			while (groups.get(key)?.records[scope.key]) key = `${base}:${++duplicate}`
			if (!parentKey) parentKeys.set(Number(record.id), key)
			if (!groups.has(key)) groups.set(key, {
				key, name: record.name, type: record.type, icon: record.icon || 'Shape',
				parentKey, depth: parentKey ? 1 : 0, records: {},
			})
			groups.get(key).records[scope.key] = record
		}
	}
	const sorted = [...groups.values()].sort((a, b) => a.name.localeCompare(b.name))
	const result = []
	const visit = row => {
		result.push(row)
		for (const child of sorted.filter(item => item.parentKey === row.key)) visit(child)
	}
	for (const row of sorted.filter(item => !item.parentKey || !groups.has(item.parentKey))) visit(row)
	return result
}
