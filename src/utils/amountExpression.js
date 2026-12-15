const VALID_OPERATORS = new Set(['+', '-', '*', '/'])

export function hasAmountOperator(raw) {
	const normalized = String(raw || '').replace(/\s+/g, '').replace(/^-+/, '')
	return /[+\-*/]/.test(normalized)
}

export function evaluateAmountExpression(raw, parseAmount, { allowTrailingOperators = false } = {}) {
	let str = String(raw || '').replace(/\s+/g, '')
	if (allowTrailingOperators) {
		str = str.replace(/[+\-*/]+$/, '')
	}
	if (!str || !/^[0-9.,+\-*/]+$/.test(str) || /^[+\-*/]|[+\-*/]$/.test(str)) {
		return null
	}

	const normalized = str.replace(/[.,]?[0-9][0-9.,]*/g, token => String(parseAmount(token)))
	const tokens = normalized.match(/([0-9.]+)|([-+*/])/g)
	if (!tokens || tokens.length % 2 === 0) {
		return null
	}

	for (let i = 0; i < tokens.length; i++) {
		if (i % 2 === 0) {
			if (VALID_OPERATORS.has(tokens[i]) || !Number.isFinite(Number(tokens[i]))) {
				return null
			}
		} else if (!VALID_OPERATORS.has(tokens[i])) {
			return null
		}
	}

	const next = []
	for (let i = 0; i < tokens.length; i++) {
		if (tokens[i] === '*' || tokens[i] === '/') {
			const prev = Number.parseFloat(next.pop())
			const op = tokens[i]
			const val = Number.parseFloat(tokens[++i])
			if (op === '/' && val === 0) {
				return null
			}
			const combined = op === '*' ? prev * val : prev / val
			if (!Number.isFinite(combined)) {
				return null
			}
			next.push(combined)
		} else {
			next.push(tokens[i])
		}
	}

	let result = Number.parseFloat(next[0])
	for (let i = 1; i < next.length; i += 2) {
		const op = next[i]
		const val = Number.parseFloat(next[i + 1])
		if (op === '+') {
			result += val
		} else if (op === '-') {
			result -= val
		}
	}

	return Number.isFinite(result) ? result : null
}

export function insertAmountOperator(raw, operator, selectionStart = null, selectionEnd = null) {
	const text = String(raw || '')
	if (!VALID_OPERATORS.has(operator)) {
		const fallbackCursor = selectionStart == null ? text.length : Math.max(0, Math.min(selectionStart, text.length))
		return { value: text, cursor: fallbackCursor }
	}

	let start = selectionStart == null ? text.length : Math.max(0, Math.min(selectionStart, text.length))
	let end = selectionEnd == null ? start : Math.max(start, Math.min(selectionEnd, text.length))

	if (start === 0 && end === text.length && text.length > 0) {
		start = text.length
		end = text.length
	}

	const before = text.slice(0, start)
	const after = text.slice(end)
	if (before.trim() === '') {
		return { value: text, cursor: start }
	}

	let nextBefore = before
	let nextAfter = after
	if (/[+\-*/]$/.test(before)) {
		nextBefore = before.replace(/[+\-*/]+$/, operator)
	} else if (/^[+\-*/]/.test(after)) {
		nextBefore = `${before}${operator}`
		nextAfter = after.replace(/^[+\-*/]+/, '')
	} else {
		nextBefore = `${before}${operator}`
	}

	return {
		value: `${nextBefore}${nextAfter}`,
		cursor: nextBefore.length,
	}
}
