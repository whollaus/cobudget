<template>
	<div class="amount-wrapper">
		<span v-if="hasMetadata" class="amount-metadata">
			<TableTooltip
				v-if="$enableReminders && entry.reminder_date"
				:text="reminderTooltip">
				<span class="shared-icon reminder-icon">
					<BellRingIcon :size="16" />
				</span>
			</TableTooltip>
			<TableTooltip v-if="attachmentTooltip" :text="attachmentTooltip">
				<span class="shared-icon attachment-icon">
					<PaperclipIcon :size="16" />
				</span>
			</TableTooltip>

			<TableTooltip v-if="showSettledIcon" :text="$texts.entry.settled()">
				<span class="shared-icon settled-icon">
					<CheckCircleOutlineIcon :size="16" />
				</span>
			</TableTooltip>
		</span>
		<div class="amount-main">
			<TableTooltip v-if="sharedProjectTooltip" :text="sharedProjectTooltip">
				<span class="shared-icon" :class="{ 'settled-icon': areaSettled }">
					<AccountMultipleCheckIcon v-if="areaSettled" :size="16" />
					<AccountMultipleIcon v-else :size="16" />
				</span>
			</TableTooltip>
			<span v-if="entry.recurrence_interval || recurrenceHistoryTooltip" class="amount-recurrence">
				<TableTooltip
					v-if="entry.recurrence_interval"
					:text="$texts.entry.nextRecurrenceTooltip(formatDateTime(entry.recurrence_due_date ?? entry.recurrence_next_date))">
					<span class="shared-icon recurring-icon">
						<SyncIcon :size="16" />
					</span>
				</TableTooltip>
				<TableTooltip
					v-else-if="recurrenceHistoryTooltip"
					:text="recurrenceHistoryTooltip">
					<span class="shared-icon recurrence-history-icon">
						<SyncIcon :size="16" />
					</span>
				</TableTooltip>
			</span>
			<span class="amount-value" :class="{ 'amount-value--expense': entry.type === 'expense', 'amount-value--income': entry.type === 'income', 'amount-value--transfer': entry.type === 'transfer' }">
				<TableTooltip v-if="amountTooltip" :text="amountTooltip">
					<span class="amount-text">{{ signedAmount }}</span>
				</TableTooltip>
				<span v-else class="amount-text">{{ signedAmount }}</span>
			</span>
		</div>
	</div>
</template>

<script>
import AccountMultipleCheckIcon from 'vue-material-design-icons/AccountMultipleCheck.vue'
import AccountMultipleIcon from 'vue-material-design-icons/AccountMultiple.vue'
import BellRingIcon from 'vue-material-design-icons/BellRing.vue'
import CheckCircleOutlineIcon from 'vue-material-design-icons/CheckCircleOutline.vue'
import PaperclipIcon from 'vue-material-design-icons/Paperclip.vue'
import SyncIcon from 'vue-material-design-icons/Sync.vue'
import TableTooltip from './TableTooltip.vue'
import { getAppLocale, formatMoney } from '../utils/formatMoney'

export default {
	name: 'EntryAmountCell',
	components: {
		AccountMultipleCheckIcon,
		AccountMultipleIcon,
		BellRingIcon,
		CheckCircleOutlineIcon,
		PaperclipIcon,
		SyncIcon,
		TableTooltip
	},
	props: {
		entry: {
			type: Object,
			required: true
		},
		amount: {
			type: [Number, String],
			required: true
		},
		currency: {
			type: String,
			default: ''
		},
		amountTooltip: {
			type: String,
			default: ''
		},
		areaSettled: {
			type: Boolean,
			default: false
		},
		sharedProjectTooltip: {
			type: String,
			default: ''
		},
		showSettledIcon: {
			type: Boolean,
			default: false
		}
	},
	computed: {
		hasMetadata() {
			return Boolean((this.$enableReminders !== false && this.entry.reminder_date) || this.attachmentTooltip
				|| this.showSettledIcon)
		},
		signedAmount() {
			const amount = Math.abs(parseFloat(this.amount || 0))
			if (this.entry.type === 'transfer') {
				return formatMoney(amount, this.currency)
			}
			const signedAmount = this.entry.type === 'expense' ? -amount : amount
			return formatMoney(signedAmount, this.currency, { signDisplay: 'always' })
		},
		recurrenceHistoryTooltip() {
			if (!this.entry.recurrence_series_id || this.entry.recurrence_interval) {
				return ''
			}

			return this.entry.recurrence_parent_id
				? this.$texts.entry.createdFromRecurrence()
				: this.$texts.entry.recurrenceSeriesStart()
		},
		reminderTooltip() {
			const text = this.$texts.entry.reminderAt(this.formatDate(this.entry.reminder_date))
			return this.entry.reminder_text ? `${text} - ${this.entry.reminder_text}` : text
		},
		attachmentCount() {
			return Number(this.entry.attachments_count || 0)
		},
		attachmentTooltip() {
			if (!this.$enableReceipts || this.attachmentCount <= 0) {
				return ''
			}
			return this.$texts.entry.linkedReceipts(this.attachmentCount)
		}
	},
	methods: {
		formatDateTime(timestamp) {
			if (!timestamp) {
				return '-'
			}
			return new Date(timestamp * 1000).toLocaleString(getAppLocale(), {
				day: 'numeric',
				month: 'numeric',
				year: 'numeric',
				hour: '2-digit',
				minute: '2-digit',
			})
		},
		formatDate(timestamp) {
			if (!timestamp) {
				return '-'
			}
			return new Date(timestamp * 1000).toLocaleDateString(getAppLocale())
		},
	}
}
</script>

<style scoped>
.amount-wrapper {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: flex-end;
	gap: 2px 6px;
}

.amount-main { display: inline-flex; align-items: center; flex: 0 0 auto; column-gap: 6px; }
.amount-recurrence { display: inline-flex; align-items: center; }

.amount-metadata {
	display: inline-flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: flex-end;
	gap: 2px 6px;
	min-width: 0;
}

.shared-icon {
	display: inline-flex;
	align-items: center;
	color: var(--cobudget-text-muted, var(--color-text-maxcontrast, #888));
}

/* Compact status icons share a size. */
.shared-icon :deep(.material-design-icon),
.shared-icon :deep(.material-design-icon__svg) {
	width: var(--cobudget-icon-inline);
	height: var(--cobudget-icon-inline);
}

.settled-icon {
	color: var(--cobudget-text-muted, var(--color-text-maxcontrast, #888));
}

.recurrence-history-icon {
	opacity: 0.55;
}

.attachment-icon {
	color: var(--cobudget-text-muted, var(--color-text-maxcontrast, #888));
}

.amount-value {
	display: inline-flex;
	align-items: center;
	flex: 0 0 auto;
	padding-inline-end: var(--payment-amount-inset, 10px);
	color: var(--cobudget-text);
	white-space: nowrap;
}
.amount-value--expense { color: var(--cobudget-error); }
.amount-value--income { color: var(--cobudget-success); }
.amount-value--transfer { color: var(--cobudget-text-muted, var(--color-text-maxcontrast)); }
.amount-text {
	display: inline-block;
	padding-block: 4px;
	font-weight: inherit;
	color: inherit;
}
@media (max-width: 768px) {
	.amount-wrapper {
		flex-direction: column;
		align-items: flex-end;
		gap: 2px;
	}
	.amount-main { order: 0; }
	.amount-value { padding-inline-end: 0; font-size: var(--cobudget-font-caption, 12px); }
	.amount-metadata { order: 1; max-width: 5em; }
}
</style>
