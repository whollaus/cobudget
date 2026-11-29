import { createApp } from 'vue'
import App from './App.vue'
import { installReactiveSettings } from './services/settingsState'
import { createRouter, createWebHashHistory } from 'vue-router'
import axios from './services/http'
import { generateUrl } from '@nextcloud/router'
import { normalizeEntryPageSize } from './services/pagination'
import { applyThemeMode, normalizeThemeMode } from './services/themeMode'
import { applyNextcloudHeaderVisibility } from './services/nextcloudHeader'
import { clearWorkspaceId, readWorkspaceId, writeWorkspaceId } from './services/workspaceStorage'
import { formatInputAmount, formatMoney, formatMoneyFromCents, formatSignedMoney, parseAmount } from './utils/formatMoney'
import { installTexts } from './l10n/texts'
import { legacyAnalyticsLocation } from './services/reportNavigation'
import './styles/tokens.css'
import './styles/surfaces.css'
import './styles/status.css'
import './styles/controls.css'
import './styles/dialogs.css'

const TransactionsView = () => import(/* webpackChunkName: "cobudget-view-transactions" */ './views/TransactionsView.vue')
const ProjectList = () => import(/* webpackChunkName: "cobudget-view-project-list" */ './views/ProjectList.vue')
const ProjectCreateView = () => import(/* webpackChunkName: "cobudget-view-project-create" */ './views/ProjectCreateView.vue')
const ProjectDetail = () => import(/* webpackChunkName: "cobudget-view-project-detail" */ './views/ProjectDetail.vue')
const ProjectSettingsView = () => import(/* webpackChunkName: "cobudget-view-project-settings" */ './views/ProjectSettingsView.vue')
const ProjectSettlementsView = () => import(/* webpackChunkName: "cobudget-view-project-settlements" */ './views/ProjectSettlementsView.vue')
const BudgetGoalsView = () => import(/* webpackChunkName: "cobudget-view-budgets" */ './views/BudgetGoalsView.vue')
const BudgetGoalFormView = () => import(/* webpackChunkName: "cobudget-view-budget-form" */ './views/BudgetGoalFormView.vue')
const AnnualOverviewView = () => import(/* webpackChunkName: "cobudget-view-annual-overview" */ './views/AnnualOverviewView.vue')
const SettingsView = () => import(/* webpackChunkName: "cobudget-view-settings" */ './views/SettingsView.vue')

const RemindersView = () => import(/* webpackChunkName: "cobudget-view-reminders" */ './views/RemindersView.vue')
const BulkImportView = () => import(/* webpackChunkName: "cobudget-view-bulk-import" */ './views/BulkImportView.vue')

const routes = [
	{ path: '/subscriptions', redirect: { name: 'payments', query: { filter: 'subscription' } } },
	{ path: '/reminders', name: 'reminders', component: RemindersView },
	{ path: '/', name: 'personal', component: TransactionsView },
	{ path: '/payments', name: 'payments', component: TransactionsView },
	{ path: '/import', name: 'import', component: BulkImportView },
	{ path: '/projects', name: 'projects', component: ProjectList },
	{ path: '/projects/new', name: 'project-new', component: ProjectCreateView },
	{ path: '/projects/:id/payments', name: 'project-payments', component: ProjectDetail, props: true },
	{ path: '/projects/:id/settings', name: 'project-settings', component: ProjectSettingsView, props: true },
	{ path: '/projects/:id/settlements', name: 'project-settlements', component: ProjectSettlementsView, props: true },
	{ path: '/projects/:id', name: 'project-detail', component: ProjectDetail, props: true },
	{ path: '/budgets', name: 'budgets', component: BudgetGoalsView },
	{ path: '/budgets/new', name: 'budget-new', component: BudgetGoalFormView },
	{ path: '/budgets/:id', name: 'budget-edit', component: BudgetGoalFormView, props: true },
	{ path: '/annual-overview', name: 'annual-overview', component: AnnualOverviewView },
	{ path: '/analytics', name: 'analytics', redirect: legacyAnalyticsLocation },
	{ path: '/settings', name: 'settings', component: SettingsView },
	{ path: '/workspaces', redirect: to => ({ name: 'settings', query: { ...to.query, section: 'workspaces' } }) }
]

const router = createRouter({
  history: createWebHashHistory(),
  routes
})

const projectStartPagePattern = /^project:(\d+)$/
const projectRouteNames = ['projects', 'project-new', 'project-detail', 'project-payments', 'project-settings', 'project-settlements']
const budgetRouteNames = ['budgets', 'budget-new', 'budget-edit']

const isRootHash = hash => hash === '' || hash === '#/'

const isArchivedProject = project => project?.is_archived === true || project?.is_archived === 1 || project?.is_archived === '1'

async function resolveProjectStartRoute(defaultStartPage) {
	const match = projectStartPagePattern.exec(defaultStartPage || '')
	if (!match) {
		return null
	}

	try {
		const response = await axios.get(generateUrl('/apps/cobudget/api/projects'))
		const projects = Array.isArray(response.data) ? response.data : []
		const project = projects.find(item => Number(item.id) === Number(match[1]) && !isArchivedProject(item))

		return project ? { name: 'project-detail', params: { id: String(project.id) } } : null
	} catch (e) {
		return null
	}
}

async function resolveDefaultStartRoute(defaultStartPage, enableProjects = true) {
	if (!enableProjects && (defaultStartPage === 'projects' || projectStartPagePattern.test(defaultStartPage || ''))) {
		return null
	}

	if (defaultStartPage === 'projects') {
		return { name: 'projects' }
	}

	return resolveProjectStartRoute(defaultStartPage)
}

function normalizeWorkspace(workspace) {
	if (!workspace || typeof workspace !== 'object' || workspace.error || workspace.id === undefined || workspace.id === null) {
		return null
	}

	const workspaceId = parseInt(workspace.id, 10)
	if (!Number.isFinite(workspaceId) || workspaceId <= 0) {
		return null
	}

	return {
		...workspace,
		id: workspaceId,
		is_default: workspace.is_default === true || workspace.is_default === 1 || workspace.is_default === '1'
	}
}

function normalizeWorkspaces(payload) {
	if (Array.isArray(payload)) {
		return payload.map(normalizeWorkspace).filter(Boolean)
	}
	if (payload && typeof payload === 'object' && Array.isArray(payload.workspaces)) {
		return payload.workspaces.map(normalizeWorkspace).filter(Boolean)
	}
	if (payload && typeof payload === 'object') {
		return Object.values(payload).map(normalizeWorkspace).filter(Boolean)
	}
	return []
}

async function prepareWorkspaceContext(enableWorkspaces) {
	if (!enableWorkspaces) {
		clearWorkspaceId()
		return
	}

	try {
		const response = await axios.get(generateUrl('/apps/cobudget/api/workspaces'), {
			headers: { Accept: 'application/json' },
			params: { _t: Date.now() },
			skipWorkspaceHeader: true
		})
		const workspaces = normalizeWorkspaces(response.data)
		if (workspaces.length === 0) {
			clearWorkspaceId()
			return
		}

		const storedWorkspaceId = readWorkspaceId()
		const validStoredWorkspace = storedWorkspaceId && workspaces.some(workspace => workspace.id === storedWorkspaceId)
		if (validStoredWorkspace) {
			writeWorkspaceId(storedWorkspaceId)
			return
		}

		const defaultWorkspace = workspaces.find(workspace => workspace.is_default) || workspaces[0]
		writeWorkspaceId(defaultWorkspace.id)
	} catch (e) {
		clearWorkspaceId()
	}
}

async function init() {
	const app = createApp(App)
	installReactiveSettings(app)
	app.use(router)
	installTexts(app)
	app.config.globalProperties.$formatMoney = function(amount, currency = null, options = {}) {
		return formatMoney(amount, currency ?? this.$currency, options)
	}
	app.config.globalProperties.$formatSignedMoney = function(amount, currency = null, options = {}) {
		return formatSignedMoney(amount, currency ?? this.$currency, options)
	}
	app.config.globalProperties.$formatMoneyFromCents = function(cents, currency = null, options = {}) {
		return formatMoneyFromCents(cents, currency ?? this.$currency, options)
	}
	app.config.globalProperties.$formatInputAmount = formatInputAmount
	app.config.globalProperties.$parseAmount = parseAmount

	try {
		const res = await axios.get(generateUrl('/apps/cobudget/api/settings'), { skipWorkspaceHeader: true })
		app.config.globalProperties.$currency = res.data.currency || ''
		app.config.globalProperties.$enableSubscriptions = res.data.enable_subscriptions ?? true
		app.config.globalProperties.$enableFixedCosts = res.data.enable_fixed_costs ?? true
		app.config.globalProperties.$enableChildRelated = res.data.enable_child_related ?? true
		app.config.globalProperties.$enableImportantPayments = res.data.enable_important_payments ?? true
		app.config.globalProperties.$enableReviewPayments = res.data.enable_review_payments ?? true
		app.config.globalProperties.$enableTaxRelevant = res.data.enable_tax_relevant ?? true
		app.config.globalProperties.$enableInsurance = res.data.enable_insurance ?? true
		app.config.globalProperties.$enableFuturePayments = res.data.enable_future_payments ?? true
		app.config.globalProperties.$enableReminders = res.data.enable_reminders ?? true
		app.config.globalProperties.$enableBudgetGoals = res.data.enable_budget_goals ?? true
		app.config.globalProperties.$enableAdvancedMasterData = res.data.enable_advanced_master_data ?? false
		app.config.globalProperties.$enablePaymentImports = res.data.enable_payment_imports === true
		app.config.globalProperties.$enableApiAccess = res.data.enable_api_access === true
		app.config.globalProperties.$enableIncomes = res.data.enable_incomes ?? true
		app.config.globalProperties.$enableProjects = res.data.enable_projects ?? true
		app.config.globalProperties.$enableSharedProjects = res.data.enable_shared_projects ?? true
		app.config.globalProperties.$enableWorkspaces = res.data.enable_workspaces ?? false
		app.config.globalProperties.$showWorkspaceSwitcher = res.data.show_workspace_switcher ?? true
		app.config.globalProperties.$enableReceipts = res.data.enable_receipts ?? true
		app.config.globalProperties.$defaultStartPage = res.data.default_start_page || 'personal'
		app.config.globalProperties.$entriesPerPage = normalizeEntryPageSize(res.data.entries_per_page)
		app.config.globalProperties.$themeMode = applyThemeMode(res.data.theme_mode)
		const headerVisibility = applyNextcloudHeaderVisibility({
			showDesktop: res.data.show_nextcloud_header_desktop,
			showMobile: res.data.show_nextcloud_header_mobile,
		})
		app.config.globalProperties.$showNextcloudHeaderDesktop = headerVisibility.showDesktop
		app.config.globalProperties.$showNextcloudHeaderMobile = headerVisibility.showMobile
		await prepareWorkspaceContext(app.config.globalProperties.$enableWorkspaces)

		router.beforeEach(to => {
			if (!app.config.globalProperties.$enableReminders && to.name === 'reminders') {
				return { name: 'personal' }
			}
			if (!app.config.globalProperties.$enableProjects && projectRouteNames.includes(to.name)) {
				return { name: 'personal' }
			}
			if (!app.config.globalProperties.$enableBudgetGoals && budgetRouteNames.includes(to.name)) {
				return { name: 'personal' }
			}
		})

		const hash = window.location.hash;
		if (isRootHash(hash)) {
			const defaultRoute = await resolveDefaultStartRoute(app.config.globalProperties.$defaultStartPage, app.config.globalProperties.$enableProjects)
			if (defaultRoute) {
				router.replace(defaultRoute)
			}
		}
	} catch (e) {
		app.config.globalProperties.$currency = ''
		app.config.globalProperties.$enableSubscriptions = true
		app.config.globalProperties.$enableFixedCosts = true
		app.config.globalProperties.$enableChildRelated = true
		app.config.globalProperties.$enableImportantPayments = true
		app.config.globalProperties.$enableReviewPayments = true
		app.config.globalProperties.$enableTaxRelevant = true
		app.config.globalProperties.$enableInsurance = true
		app.config.globalProperties.$enableFuturePayments = true
		app.config.globalProperties.$enableReminders = true
		app.config.globalProperties.$enableBudgetGoals = true
		app.config.globalProperties.$enableAdvancedMasterData = false
		app.config.globalProperties.$enablePaymentImports = false
		app.config.globalProperties.$enableApiAccess = false
		app.config.globalProperties.$enableIncomes = true
		app.config.globalProperties.$enableProjects = true
		app.config.globalProperties.$enableSharedProjects = true
		app.config.globalProperties.$enableWorkspaces = false
		app.config.globalProperties.$showWorkspaceSwitcher = true
		app.config.globalProperties.$enableReceipts = true
		app.config.globalProperties.$defaultStartPage = 'personal'
		app.config.globalProperties.$entriesPerPage = 25
		app.config.globalProperties.$themeMode = applyThemeMode(normalizeThemeMode())
		const headerVisibility = applyNextcloudHeaderVisibility()
		app.config.globalProperties.$showNextcloudHeaderDesktop = headerVisibility.showDesktop
		app.config.globalProperties.$showNextcloudHeaderMobile = headerVisibility.showMobile
	}

	router.beforeEach(to => {
		if (to.name === 'import' && !app.config.globalProperties.$enablePaymentImports) return { name: 'personal' }
	})

	// Initial hash navigation may finish before the settings request.
	await router.isReady()
	if ((!app.config.globalProperties.$enablePaymentImports && router.currentRoute.value.name === 'import')
		|| (app.config.globalProperties.$enableReminders === false && router.currentRoute.value.name === 'reminders')) {
		await router.replace({ name: 'personal' })
	}
	app.mount('#cobudget-app')
}

init()
