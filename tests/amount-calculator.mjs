import assert from 'node:assert/strict'
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { evaluateAmountExpression, hasAmountOperator, insertAmountOperator } from '../src/utils/amountExpression.js'
import { parseAmount } from '../src/utils/formatMoney.js'

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const addEntryModal = fs.readFileSync(path.join(root, 'src/components/AddEntryModal.vue'), 'utf8')

// Expression detection ignores leading minus signs and whitespace
assert.equal(hasAmountOperator(''), false)
assert.equal(hasAmountOperator('12,50'), false)
assert.equal(hasAmountOperator('-12,50'), false)
assert.equal(hasAmountOperator('12,50 + 3'), true)
assert.equal(hasAmountOperator('12*2'), true)

// Expression evaluation supports basic arithmetic, precedence, and mixed decimal separators
assert.equal(evaluateAmountExpression('12,50+7.50', parseAmount), 20)
assert.equal(evaluateAmountExpression('10+2*3', parseAmount), 16)
assert.equal(evaluateAmountExpression('20-4,50/2', parseAmount), 17.75)
assert.equal(evaluateAmountExpression('0+12,50', parseAmount), 12.5)
assert.equal(evaluateAmountExpression('5-12', parseAmount), -7)

// Strict vs allowTrailingOperators and malformed expression guards
assert.equal(evaluateAmountExpression('12,50+', parseAmount), null)
assert.equal(evaluateAmountExpression('12,50+', parseAmount, { allowTrailingOperators: true }), 12.5)
assert.equal(evaluateAmountExpression('10/0', parseAmount), null)
assert.equal(evaluateAmountExpression('12++5', parseAmount), null)
assert.equal(evaluateAmountExpression('12*', parseAmount), null)
assert.equal(evaluateAmountExpression('', parseAmount), null)

// Operator insertion handles end append, replacement, mid-string, full selection, and empty values
assert.deepEqual(insertAmountOperator('12,50', '+', 5, 5), { value: '12,50+', cursor: 6 })
assert.deepEqual(insertAmountOperator('12,50+', '-', 6, 6), { value: '12,50-', cursor: 6 })
assert.deepEqual(insertAmountOperator('12,50+4', '*', 5, 5), { value: '12,50*4', cursor: 6 })
assert.deepEqual(insertAmountOperator('12,50', '+', 0, 5), { value: '12,50+', cursor: 6 })
assert.deepEqual(insertAmountOperator('', '+', 0, 0), { value: '', cursor: 0 })
assert.deepEqual(insertAmountOperator('12,50', '%', 5, 5), { value: '12,50', cursor: 5 })

// Component integration checks: mobile/touch-only toggle, native input preserved, full-width operator bar
assert.ok(
	addEntryModal.includes("window.matchMedia('(max-width: 768px), (hover: none) and (pointer: coarse)')"),
	'Calculator toggle is restricted to mobile and coarse-pointer touch viewports'
)
assert.ok(
	addEntryModal.includes('class="amount-calculator-toggle"'),
	'Amount field renders the calculator toggle button'
)
assert.ok(
	addEntryModal.includes('@pointerdown.prevent\n\t\t\t\t\t\t\t\t\t\t@click.stop="toggleAmountCalculatorBar"'),
	'Calculator toggle preserves input focus via @pointerdown.prevent'
)
assert.ok(
	addEntryModal.includes('inputmode="decimal"'),
	'Native decimal keyboard remains intact on the amount field'
)
assert.ok(
	addEntryModal.includes('class="amount-calculator-bar"')
		&& addEntryModal.includes('grid-column: 1 / -1;')
		&& addEntryModal.includes('justify-content: end;'),
	'Operator bar spans the full row and right-aligns square operator keys below date and amount'
)
for (const icon of ['CloseIcon', 'DivisionIcon', 'PlusIcon', 'MinusIcon', 'EqualIcon']) {
	assert.ok(
		addEntryModal.includes(`icon: '${icon}'`),
		`Calculator operator bar uses centered SVG icon ${icon}`
	)
}
assert.ok(
	addEntryModal.includes('<svg class="amount-calculator-icon"') && addEntryModal.includes('<ChevronDownIcon :size="16" class="amount-calculator-chevron"'),
	'Calculator toggle uses the thin-stroke outline SVG calculator icon with disclosure chevron'
)
assert.ok(
	addEntryModal.includes('flashCalculatorKey(operator)') && addEntryModal.includes('.amount-calculator-key.is-pressed'),
	'Operator keys briefly show bold focus-ring feedback when tapped'
)
const orderMatches = [...addEntryModal.matchAll(/symbol:\s*'([×÷+−=])'/g)].map(match => match[1])
assert.deepEqual(orderMatches, ['×', '÷', '+', '−', '='], 'Operator bar puts + and − directly left of =')

console.log('Amount calculator tests passed: expression parsing, operator insertion, and mobile-only UI integration.')
