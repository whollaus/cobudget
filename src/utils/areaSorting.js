import { getAppLanguage } from './formatDate'

function compareAreasByName(a, b, collator) {
	return collator.compare(String(a?.name || ''), String(b?.name || '')) || Number(a?.id) - Number(b?.id)
}

function areaUsageCount(area) {
	const count = Number(area?.recent_usage_count)
	return Number.isFinite(count) && count > 0 ? count : 0
}

// Keep navigation and every area picker in the same natural name order.
export function sortAreasByName(areas, language = getAppLanguage()) {
	const collator = new Intl.Collator(language, { numeric: true, sensitivity: 'base', ignorePunctuation: true })
	return [...(Array.isArray(areas) ? areas : [])].sort((a, b) => compareAreasByName(a, b, collator))
}

// Order area choices in the payment editor by recent personal usage, falling back to natural name order.
export function sortAreasByUsage(areas, language = getAppLanguage()) {
	const collator = new Intl.Collator(language, { numeric: true, sensitivity: 'base', ignorePunctuation: true })
	return [...(Array.isArray(areas) ? areas : [])].sort((a, b) =>
		areaUsageCount(b) - areaUsageCount(a) || compareAreasByName(a, b, collator))
}
