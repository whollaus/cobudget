<?php
namespace OCA\CoBudget\Controller;

use OCA\CoBudget\Service\CsvCellSanitizer;
use OCA\CoBudget\Service\AnnualOverviewService;
use OCA\CoBudget\Service\ReportLookupService;
use OCA\CoBudget\Service\ReportComparisonService;
use OCA\CoBudget\Service\ReportBreakdownService;
use OCA\CoBudget\Service\ReportScopeService;
use OCA\CoBudget\Service\ReportForecastService;
use OCA\CoBudget\Service\AreaOverviewService;
use OCA\CoBudget\Service\HashtagService;
use OCA\CoBudget\Service\EntryShareService;
use OCA\CoBudget\Service\EntryProjectionService;
use OCA\CoBudget\Service\EntryAttachmentProjectionService;
use OCA\CoBudget\Service\DataChangeService;
use OCA\CoBudget\Service\ProjectNotificationService;
use OCA\CoBudget\Service\ParticipantService;
use OCA\CoBudget\Service\PaymentImportJson;
use OCA\CoBudget\Service\RecurringPaymentService;
use OCA\CoBudget\Service\ReminderService;
use OCA\CoBudget\Service\ReceiptFile;
use OCP\IRequest;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\StreamResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\IDBConnection;
use OCP\IUserSession;
use OCP\AppFramework\Http;
use OCP\IConfig;
use OCP\IL10N;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\DB\QueryBuilder\IQueryBuilder;

class EntryController extends Controller {
	use WorkspaceAwareTrait;

	private const EXPORT_LIMIT = 50000;
	private const CLIPBOARD_EXPORT_LIMIT = 1000;
	private const MAX_BULK_IMPORT_ENTRIES = 5000;
	private const MAX_IMPORT_PACKET_ROWS = 50;
	// cobudget_entries.date is a signed SQL INTEGER on PostgreSQL and MariaDB.
	private const MAX_ENTRY_TIMESTAMP = 2_147_483_647;
	private const MAX_IMPORT_PACKET_BYTES = 196608;
	private const MAX_BULK_IMPORT_ERRORS = 50;
	private const BULK_IMPORT_ALLOWED_FIELDS = [
		'date',
		'amount',
		'category',
		'payment_partner',
		'description',
		'important',
		'review',
		'fixed_cost',
		'children',
		'subscription',
		'tax_relevant',
		'insurance',
	];
	private const BULK_IMPORT_LABEL_MAP = [
		'important' => 'is_important',
		'review' => 'needs_review',
		'fixed_cost' => 'is_fixed_cost',
		'children' => 'is_child_related',
		'subscription' => 'is_subscription',
		'tax_relevant' => 'is_tax_relevant',
		'insurance' => 'is_insurance',
	];
	private int $reportLookupWorkspaceId;
	private const MAX_PAGE_SIZE = 250;
	private const MAX_PAGE_OFFSET = 1000000;
	private const EXPORT_ATTACHMENT_CHUNK_SIZE = 500;
	private const ENTRY_HISTORY_CHUNK_SIZE = 500;
	private const DEFAULT_ATTACHMENT_MAX_SIZE_BYTES = 10485760;
	private const ATTACHMENT_MAX_SIZE_CONFIG_KEY = 'cobudget.attachment_max_size_bytes';
	private const ATTACHMENT_ALLOWED_TYPES_CONFIG_KEY = 'cobudget.attachment_allowed_types';
	private const ATTACHMENT_ALLOWED_MIME_TYPES_CONFIG_KEY = 'cobudget.attachment_allowed_mime_types';
	private const ATTACHMENT_ALLOWED_EXTENSIONS_CONFIG_KEY = 'cobudget.attachment_allowed_extensions';
	private const HTTP_PAYLOAD_TOO_LARGE = 413;
	private const HTTP_UNSUPPORTED_MEDIA_TYPE = 415;
	private const DEFAULT_ATTACHMENT_MIME_TYPES = [
		'application/pdf' => ['pdf'],
		'image/jpeg' => ['jpg', 'jpeg'],
		'image/png' => ['png'],
		'image/webp' => ['webp'],
		'image/gif' => ['gif'],
		'image/heic' => ['heic'],
		'image/heif' => ['heif'],
	];
	private const BLOCKED_ATTACHMENT_MIME_TYPES = [
		'application/javascript',
		'application/xhtml+xml',
		'application/xml',
		'image/svg+xml',
		'text/html',
		'text/javascript',
		'text/xml',
	];
	private const ENTRY_HISTORY_FIELDS = [
		'type',
		'amount_cents',
		'currency',
		'date',
		'category_id',
		'payment_partner_id',
		'description',
		'project_id',
		'user_id',
		'split_mode',
		'split_user_id',
		'recurrence_interval',
		'recurrence_multiplier',
		'recurrence_next_date',
		'recurrence_end_date',
		'is_subscription',
		'is_fixed_cost',
		'is_child_related',
		'is_important',
		'needs_review',
		'is_tax_relevant',
		'is_insurance',
		'reminder_date',
		'reminder_text',
	];
	private const ENTRY_HISTORY_BOOLEAN_FIELDS = [
		'is_subscription',
		'is_fixed_cost',
		'is_child_related',
		'is_important',
		'needs_review',
		'is_tax_relevant',
		'is_insurance',
	];
	private const ENTRY_HISTORY_INTEGER_FIELDS = [
		'amount_cents',
		'date',
		'category_id',
		'payment_partner_id',
		'project_id',
		'recurrence_multiplier',
		'recurrence_next_date',
		'recurrence_end_date',
		'reminder_date',
	];
	private const ANNUAL_LABELS = [
		'important' => ['column' => 'is_important', 'setting' => 'enable_important_payments', 'label' => 'Important'],
		'review' => ['column' => 'needs_review', 'setting' => 'enable_review_payments', 'label' => 'Review'],
		'fixedCost' => ['column' => 'is_fixed_cost', 'setting' => 'enable_fixed_costs', 'label' => 'Fixed costs'],
		'childRelated' => ['column' => 'is_child_related', 'setting' => 'enable_child_related', 'label' => 'Children'],
		'subscription' => ['column' => 'is_subscription', 'setting' => 'enable_subscriptions', 'label' => 'Subscription'],
		'taxRelevant' => ['column' => 'is_tax_relevant', 'setting' => 'enable_tax_relevant', 'label' => 'Tax-relevant'],
		'insurance' => ['column' => 'is_insurance', 'setting' => 'enable_insurance', 'label' => 'Insurance'],
	];
	private const ENTRY_HISTORY_STRING_FIELDS = [
		'type',
		'currency',
		'description',
		'user_id',
		'split_mode',
		'split_user_id',
		'recurrence_interval',
		'reminder_text',
	];

	private IDBConnection $db;
	private ?string $userId;
	private IConfig $config;
	private HashtagService $hashtagService;
	private EntryShareService $entryShareService;
	private EntryProjectionService $entryProjectionService;
	private EntryAttachmentProjectionService $attachmentProjectionService;
	private DataChangeService $dataChangeService;
	private ProjectNotificationService $projectNotificationService;
	private ParticipantService $participantService;
	private IRootFolder $rootFolder;
	private IL10N $l10n;
	private string $entryScope = 'personal';
	private ?int $exportSettlementId = null;
	private bool $exportSettledSharedProject = false;
	private bool $includeFuturePayments = false;
	private bool $includeSubcategories = false;
	/** @var list<int> */
	private array $paymentProjectIds = [];
	private bool $includeAssignedPaymentAreas = false;
	private array $excludedPaymentProjectIds = [];
	private array $paymentCalendarRanges = [];
	/** @var list<int> Additional OR area predicates, intersecting the authorized report scope. */
	private array $reportProjectIds = [];
	private bool $reportLabeledOnly = false;
	private bool $reportWithoutArea = false;
	/** @var list<int>|null Shared areas authorized in the active personal workspace. */
	private ?array $reportAreaTotals = null;
	private bool $excludeTransfersInQueries = false;
	private ?\DateTimeZone $calendarTimezone = null;
	/** @var array{categoryIds: list<int>, partnerIds: list<int>, labelKeys: list<string>, labelsRequested: bool, hashtagIds: list<int>, amountMin: ?int, amountMax: ?int} */
	private array $paymentNarrowing = [
		'categoryIds' => [],
		'partnerIds' => [],
		'labelKeys' => [],
		'labelsRequested' => false,
		'hashtagIds' => [],
		'amountMin' => null,
		'amountMax' => null,
	];

	public function __construct(string $appName, IRequest $request, IDBConnection $db, IUserSession $userSession, IConfig $config, HashtagService $hashtagService, EntryShareService $entryShareService, EntryProjectionService $entryProjectionService, EntryAttachmentProjectionService $attachmentProjectionService, DataChangeService $dataChangeService, ProjectNotificationService $projectNotificationService, ParticipantService $participantService, IRootFolder $rootFolder, IL10N $l10n, private ReminderService $reminderService) {
		parent::__construct($appName, $request);
		$this->db = $db;
		$user = $userSession->getUser();
		$this->userId = $user ? $user->getUID() : null;
		$this->config = $config;
		$this->hashtagService = $hashtagService;
		$this->entryShareService = $entryShareService;
		$this->entryProjectionService = $entryProjectionService;
		$this->attachmentProjectionService = $attachmentProjectionService;
		$this->dataChangeService = $dataChangeService;
		$this->projectNotificationService = $projectNotificationService;
		$this->participantService = $participantService;
		$this->rootFolder = $rootFolder;
		$this->l10n = $l10n;
		$this->initWorkspace();
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 60)]
	public function index(
		int $limit = 50,
		int $offset = 0,
		string $search = '',
		?int $paymentPartnerId = null,
		?int $categoryId = null,
		?int $dateFrom = null,
		?int $dateTo = null,
		string $type = 'all',
		string $sortBy = 'date',
		string $sortDir = 'desc',
		?int $projectId = null,
		?bool $isSettled = null,
		?bool $isRecurring = null,
		?bool $isSubscription = null,
		?bool $isFixedCost = null,
		?bool $isChildRelated = null,
		?bool $isImportant = null,
		?bool $needsReview = null,
		?bool $isTaxRelevant = null,
		?bool $hasReminder = null,
		?bool $hasAttachment = null,
		?int $hashtagId = null,
		$isFuturePayments = false,
		string $entryScope = 'personal',
		bool $includeFuturePayments = false,
		bool $includeSubcategories = false,
		?bool $isInsurance = null,
		string $categories = '',
		string $partners = '',
		string $labels = '',
		string $hashtags = '',
		string $amountMin = '',
		string $amountMax = '',
		string $reportGrouping = '',
		bool $withoutArea = false,
		string $reportFilters = '',
		string $projects = '',
		string $periodYears = '',
		string $periodMonths = ''
	): DataResponse {
		$this->reportWithoutArea = $withoutArea;
		$this->includeFuturePayments = $includeFuturePayments;
		$this->includeSubcategories = $includeSubcategories;
		$this->paymentProjectIds = $this->parseAnnualIdList($projects, true);
		$this->includeAssignedPaymentAreas = in_array('assigned', explode(',', $projects), true);
		$this->excludedPaymentProjectIds = $this->parseExcludedPaymentProjectIds($projects);
		$this->reportLabeledOnly = $reportGrouping === 'labelsAndTags';
		$this->excludeTransfersInQueries = ($reportFilters !== '' || $reportGrouping !== '');
		$isFuture = ($isFuturePayments === true || $isFuturePayments === 'true');
		try {
			if ($error = $this->authErrorResponse()) {
				return $error;
			}
			$this->paymentCalendarRanges = $this->paymentCalendarRanges($periodYears, $periodMonths);
			$this->paymentNarrowing = $this->parseAnnualPaymentNarrowing($categories, $partners, $labels, $hashtags, $amountMin, $amountMax, $reportFilters);
			[$limit, $offset] = $this->normalizePagination($limit, $offset);

			$this->entryScope = $this->normalizeEntryScope($entryScope, $projectId);
			$workspaceId = $this->entryScope === 'shared' ? $this->workspaceIdForEntryScope($projectId) : $this->getWorkspaceId();
			if ($workspaceId === null) {
				return $this->errorResponse('Area not found or not in the active workspace', Http::STATUS_FORBIDDEN);
			}
			$payload = $this->fetchEntryListPayload($workspaceId, $limit, $offset, $search, $paymentPartnerId, $categoryId, $dateFrom, $dateTo, $type, $sortBy, $sortDir, $projectId, $isSettled, $isRecurring, $isSubscription, $isFixedCost, $isChildRelated, $isImportant, $needsReview, $isTaxRelevant, $hasReminder, $hasAttachment, $hashtagId, $isFuture, null, true, $isInsurance);
			unset($payload['_aggregate']);
			if ($projectId !== null) {
				$payload['years'] = $this->annualOverviewYears($workspaceId, $projectId, $this->calendarDate()->getTimezone());
			}

			return new DataResponse($payload);
		} catch (\InvalidArgumentException $error) {
			return $this->errorResponse($error->getMessage(), Http::STATUS_BAD_REQUEST);
		} catch (\Throwable $e) {
			return $this->loggedErrorResponse($e);
		} finally {
			$this->excludeTransfersInQueries = false;
		}
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 60)]
	public function annualOverview(int $year = 0, string $grouping = 'categories', ?int $projectId = null, bool $includeFuturePayments = false, string $comparison = 'none', string $categories = '', string $partners = '', string $labels = '', string $hashtags = '', string $amountMin = '', string $amountMax = '', string $period = 'year', int $month = 0, int $quarter = 0, string $dateFrom = '', string $dateTo = '', string $entryScope = 'personal', string $detailType = '', string $detailId = 'total', bool $detailDirect = false, string $detailAverageUnit = '', bool $withoutArea = false, string $reportFilters = '', string $search = '', bool $allTime = false, string $projects = '', string $periodYears = '', string $periodMonths = ''): DataResponse {
		$this->reportProjectIds = $this->parseAnnualIdList($projects, true);
		$this->reportLabeledOnly = false;
		$this->reportWithoutArea = $withoutArea;
		$this->excludeTransfersInQueries = true;
		try {
			if ($error = $this->authErrorResponse()) {
				return $error;
			}
			$now = $this->calendarDate();
			$year = $year === 0 ? (int)$now->format('Y') : $year;
			if ($year < 1970 || $year > 9999 || !in_array($grouping, ['categories', 'paymentPartners', 'labelsAndTags'], true) || !in_array($comparison, ['none', 'month', 'year', 'detail'], true) || !in_array($period, ['year', 'month', 'quarter', 'week', 'day'], true) || ($period === 'month' && ($month < 1 || $month > 12)) || ($period === 'day' && ($month < 0 || $month > 12))) {
				return $this->errorResponse('Invalid annual overview selection', Http::STATUS_BAD_REQUEST);
			}
			if ($comparison === 'detail' && (!in_array($detailType, ['income', 'expense', 'all'], true) || ($detailType === 'all' && $detailId !== 'total') || (!preg_match('/^(total|[0-9]+|label:[a-zA-Z]+|tag:[1-9][0-9]*)$/D', $detailId) && !ReportLookupService::isKey($detailId)) || !in_array($detailAverageUnit, ['', 'day', 'week', 'month', 'quarter'], true))) {
				return $this->errorResponse('Invalid report comparison subject', Http::STATUS_BAD_REQUEST);
			}
			if ($period !== 'month' && !($period === 'day' && $month >= 1 && $month <= 12)) {
				$month = 0;
			}
			// The quarterly overview is the whole year in four columns. A leftover quarter query is ignored.
			$quarter = 0;
			$byQuarter = $period === 'quarter';
			$byWeek = $period === 'week';
			$byDay = $period === 'day' && $month === 0;
			$monthSpan = $period === 'month' || ($period === 'day' && $month >= 1);
			$service = new AnnualOverviewService();
			if ($projectId !== null && ($projectId <= 0 || $this->projectVisibleForCurrentUser($projectId) === null)) {
				return $this->errorResponse('Area not found', Http::STATUS_FORBIDDEN);
			}
			$this->entryScope = $this->normalizeEntryScope($entryScope, $projectId);
			$workspaceId = $this->entryScope === 'shared' ? $this->workspaceIdForEntryScope($projectId) : $this->getWorkspaceId();
			if ($workspaceId === null) {
				return $this->errorResponse('Workspace not found', Http::STATUS_FORBIDDEN);
			}
			$availableYears = $this->annualOverviewYears($workspaceId, $projectId, $now->getTimezone());
			if ($allTime) {
				$rangeYears = array_merge($availableYears, [(int)$now->format('Y')]);
				$dateFrom = min($rangeYears) . '-01-01';
				$dateTo = max($rangeYears) . '-12-31';
			}
			$selectedPeriods = [];
			if ($dateFrom !== '' || $dateTo !== '' || $periodYears !== '' || $periodMonths !== '') {
				try {
					$selectedPeriods = $service->periods($dateFrom, $dateTo, $now->getTimezone(), $period, $periodYears, $periodMonths);
				} catch (\InvalidArgumentException $error) {
					return $this->errorResponse($error->getMessage(), Http::STATUS_BAD_REQUEST);
				}
				$start = $now->setTimestamp($selectedPeriods[0]['dateFrom']);
				$end = $selectedPeriods[count($selectedPeriods) - 1]['dateTo'];
				$dateFrom = $start->format('Y-m-d');
				$dateTo = $now->setTimestamp($end)->format('Y-m-d');
			} elseif ($monthSpan) {
				$start = $now->setDate($year, $month, 1)->setTime(0, 0);
				$end = $start->modify('+1 month')->getTimestamp() - 1;
			} elseif ($period === 'week') {
				$start = $now->setISODate($year, 1, 1)->setTime(0, 0);
				$end = $start->modify('+' . $service->isoWeekCount($year, $now->getTimezone()) . ' weeks')->getTimestamp() - 1;
			} else {
				$start = $now->setDate($year, 1, 1)->setTime(0, 0);
				$end = $start->modify('+1 year')->getTimestamp() - 1;
			}
			$cutoff = $includeFuturePayments ? $end : min($end, $now->getTimestamp());
			$rangeStart = $comparison === 'none' ? $start->getTimestamp() : $start->setDate(1970, 1, 1)->getTimestamp();
			$narrowing = $this->annualNarrowingForGrouping(
				$this->parseAnnualPaymentNarrowing($categories, $partners, $labels, $hashtags, $amountMin, $amountMax, $reportFilters, $search),
				$grouping
			);
			// Planned occurrences stay out of "payments up to today". They follow the series head and are not saved yet.
			$projected = $includeFuturePayments
				? $this->annualProjectedRecurrenceRows($workspaceId, $projectId, $now->getTimestamp(), $end, $narrowing)
				: ['categories' => [], 'partners' => [], 'entries' => [], 'hashtags' => [], 'totals' => []];
			if ($grouping === 'labelsAndTags') {
				$rows = $this->annualLabelAndTagRows($workspaceId, $rangeStart, $cutoff, $projectId, $narrowing, $projected);
				$payload = $service->build($rows, $year, $now->getTimezone(), $grouping, $month, $byQuarter, $byWeek, $byDay, $selectedPeriods);
				if (in_array($comparison, ['month', 'year'], true)) {
					$payload = $selectedPeriods
						? $service->comparePeriods($payload, $rows, $selectedPeriods, $now, $grouping, $comparison, $period)
							: $service->compare($payload, $rows, $year, $now, $grouping, $comparison, $month, $byQuarter, $byWeek, $byDay);
				}
			} else {
				$qb = $this->buildVisibleEntriesQuery($workspaceId);
				$categoryGrouping = $grouping === 'categories';
				$alias = $categoryGrouping ? 'c' : 'p';
				$qb->select('e.date', 'e.type', $alias . '.id AS group_id', $alias . '.name AS group_name', 'e.project_id', 'lookup_area.name AS project_name')
					->leftJoin('e', 'cobudget_projects', 'lookup_area', $qb->expr()->eq('e.project_id', 'lookup_area.id'))
					->selectAlias($qb->createFunction('SUM(e.amount_cents)'), 'amount_cents')
					->selectAlias($qb->createFunction('COUNT(e.id)'), 'payment_count')
					->andWhere($qb->expr()->gte('e.date', $qb->createNamedParameter($rangeStart, IQueryBuilder::PARAM_INT)))
					->andWhere($qb->expr()->lte('e.date', $qb->createNamedParameter($cutoff, IQueryBuilder::PARAM_INT)))
					->groupBy('e.date', 'e.type', $alias . '.id', $alias . '.name', 'e.project_id', 'lookup_area.name');
				$parentTable = $categoryGrouping ? 'cobudget_categories' : 'cobudget_payment_partners';
				$parentColumn = $categoryGrouping ? 'c.parent_category_id' : 'p.parent_payment_partner_id';
				$qb->leftJoin($alias, $parentTable, 'lookup_parent', $qb->expr()->eq($parentColumn, 'lookup_parent.id'))
					->addSelect('lookup_parent.id AS parent_id', 'lookup_parent.name AS parent_name')
					->addGroupBy('lookup_parent.id', 'lookup_parent.name');
				if ($categoryGrouping) {
					$qb->addSelect('c.icon AS group_icon', 'lookup_parent.icon AS parent_icon')
						->addGroupBy('c.icon', 'lookup_parent.icon');
				}
				if ($projectId !== null) {
					$qb->andWhere($qb->expr()->eq('e.project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)));
				}
				$this->applyAnnualPaymentNarrowing($qb, $narrowing);
				$result = $qb->executeQuery();
				try {
					$extra = $grouping === 'categories' ? $projected['categories'] : $projected['partners'];
					$rows = (static function() use ($result, $extra): \Generator {
						while ($row = $result->fetch()) {
							yield $row;
						}
						foreach ($extra as $row) {
							yield $row;
						}
					})();
					if ($comparison === 'none') {
						$payload = $service->build($rows, $year, $now->getTimezone(), $grouping, $month, $byQuarter, $byWeek, $byDay, $selectedPeriods);
					} else {
						$rows = iterator_to_array($rows);
						$payload = $service->build($rows, $year, $now->getTimezone(), $grouping, $month, $byQuarter, $byWeek, $byDay, $selectedPeriods);
						if ($comparison !== 'detail') $payload = $selectedPeriods
							? $service->comparePeriods($payload, $rows, $selectedPeriods, $now, $grouping, $comparison, $period)
							: $service->compare($payload, $rows, $year, $now, $grouping, $comparison, $month, $byQuarter, $byWeek, $byDay);
					}
				} finally {
					$result->closeCursor();
				}
			}
			$periods = $selectedPeriods;
			if (!$selectedPeriods) {
				if ($monthSpan) {
					$days = (int)$start->format('t');
					for ($day = 0; $day < $days; $day++) {
						$dayStart = $start->modify('+' . $day . ' days');
						$periods[] = ['dateFrom' => $dayStart->getTimestamp(), 'dateTo' => $dayStart->modify('+1 day')->getTimestamp() - 1];
					}
				} elseif ($period === 'quarter') {
					for ($quarterIndex = 0; $quarterIndex < 4; $quarterIndex++) {
						$quarterStart = $start->modify('+' . ($quarterIndex * 3) . ' months');
						$periods[] = ['dateFrom' => $quarterStart->getTimestamp(), 'dateTo' => $quarterStart->modify('+3 months')->getTimestamp() - 1];
					}
				} elseif ($period === 'week') {
					$weeks = $service->isoWeekCount($year, $now->getTimezone());
					for ($weekIndex = 0; $weekIndex < $weeks; $weekIndex++) {
						$weekStart = $start->modify('+' . $weekIndex . ' weeks');
						$periods[] = ['dateFrom' => $weekStart->getTimestamp(), 'dateTo' => $weekStart->modify('+1 week')->getTimestamp() - 1];
					}
				} elseif ($period === 'day') {
					$days = $service->calendarDayCount($year, $now->getTimezone());
					for ($day = 0; $day < $days; $day++) {
						$dayStart = $start->modify('+' . $day . ' days');
						$periods[] = ['dateFrom' => $dayStart->getTimestamp(), 'dateTo' => $dayStart->modify('+1 day')->getTimestamp() - 1];
					}
				} else {
					for ($monthIndex = 0; $monthIndex < 12; $monthIndex++) {
						$monthStart = $start->modify('+' . $monthIndex . ' months');
						$periods[] = ['dateFrom' => $monthStart->getTimestamp(), 'dateTo' => $monthStart->modify('+1 month')->getTimestamp() - 1];
					}
				}
			}
			if ($comparison === 'detail') {
				$payload['detailComparisons'] = (new ReportComparisonService())->build($rows, $periods, $now, $cutoff, $grouping, $detailType, $detailId, $detailDirect, $this->annualHistoryStart($workspaceId, $projectId), $period, $detailAverageUnit);
			}
			$periods[] = ['dateFrom' => $start->getTimestamp(), 'dateTo' => $end];
			return new DataResponse($payload + [
				'year' => $year,
				'entryScope' => $this->entryScope,
				'range' => $selectedPeriods ? ['dateFrom' => $dateFrom, 'dateTo' => $dateTo] : null,
				'cutoff' => $cutoff,
				'periods' => $periods,
				'years' => $availableYears,
				'hashtags' => $this->annualHashtagChoices($workspaceId, $projectId, $start->getTimestamp(), $end),
				'filterChoices' => $this->annualFilterChoices($workspaceId, $projectId, $start->getTimestamp(), $end),
			]);
		} catch (\InvalidArgumentException $error) {
			return $this->errorResponse($error->getMessage(), Http::STATUS_BAD_REQUEST);
		} catch (\Throwable $e) {
			return $this->loggedErrorResponse($e);
		} finally {
			$this->excludeTransfersInQueries = false;
		}
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 60)]
	public function reportBreakdown(string $dateFrom = '', string $dateTo = '', string $grouping = 'categories', string $detailType = 'expense', string $detailId = 'total', bool $detailDirect = false, ?int $projectId = null, string $entryScope = 'personal', bool $includeFuturePayments = false, string $categories = '', string $partners = '', string $labels = '', string $hashtags = '', string $amountMin = '', string $amountMax = '', bool $withoutArea = false, string $reportFilters = '', string $search = '', string $projects = '', string $periodYears = '', string $periodMonths = ''): DataResponse {
		$this->reportProjectIds = $this->parseAnnualIdList($projects, true);
		$this->reportLabeledOnly = false;
		$this->reportWithoutArea = $withoutArea;
		$this->excludeTransfersInQueries = true;
		try {
			if ($error = $this->authErrorResponse()) return $error;
			if (!in_array($grouping, ['categories', 'paymentPartners', 'labelsAndTags'], true)
				|| !in_array($detailType, ['income', 'expense', 'all'], true)
				|| ($detailType === 'all' && $detailId !== 'total')
				|| ($detailId !== 'total' && !ReportLookupService::isKey($detailId) && !preg_match($grouping === 'labelsAndTags' ? '/^(label:[a-zA-Z]+|tag:[1-9][0-9]*)$/D' : '/^[0-9]+$/D', $detailId))) {
				return $this->errorResponse('Invalid report breakdown subject', Http::STATUS_BAD_REQUEST);
			}
			$now = $this->calendarDate();
			try {
				$periods = (new AnnualOverviewService())->periods($dateFrom, $dateTo, $now->getTimezone(), 'year', $periodYears, $periodMonths);
			} catch (\InvalidArgumentException $error) {
				return $this->errorResponse($error->getMessage(), Http::STATUS_BAD_REQUEST);
			}
			if ($projectId !== null && ($projectId <= 0 || $this->projectVisibleForCurrentUser($projectId) === null)) return $this->errorResponse('Area not found', Http::STATUS_FORBIDDEN);
			$this->entryScope = $this->normalizeEntryScope($entryScope, $projectId);
			$workspaceId = $this->entryScope === 'shared' ? $this->workspaceIdForEntryScope($projectId) : $this->getWorkspaceId();
			if ($workspaceId === null) return $this->errorResponse('Workspace not found', Http::STATUS_FORBIDDEN);
			$from = $periods[0]['dateFrom'];
			$to = $periods[count($periods) - 1]['dateTo'];
			$cutoff = $includeFuturePayments ? $to : min($to, $now->getTimestamp());
			$narrowing = $this->annualNarrowingForGrouping($this->parseAnnualPaymentNarrowing($categories, $partners, $labels, $hashtags, $amountMin, $amountMax, $reportFilters, $search), $grouping);
			$qb = $this->buildVisibleEntriesQuery($workspaceId);
			$qb->select('e.id', 'e.date', 'e.type', 'e.amount_cents', 'c.id AS category_id', 'c.name AS category_name', 'c.icon AS category_icon', 'parent_category.id AS parent_id', 'parent_category.name AS parent_name', 'p.id AS partner_id', 'p.name AS partner_name', 'e.project_id', 'report_project.name AS project_name', 'report_hashtag.id AS hashtag_id', 'report_hashtag.display_name AS hashtag_name')
				->leftJoin('c', 'cobudget_categories', 'parent_category', $qb->expr()->eq('c.parent_category_id', 'parent_category.id'))
				->leftJoin('p', 'cobudget_payment_partners', 'partner_parent', $qb->expr()->eq('p.parent_payment_partner_id', 'partner_parent.id'))
				->addSelect('partner_parent.id AS partner_parent_id', 'partner_parent.name AS partner_parent_name')
				->leftJoin('e', 'cobudget_projects', 'report_project', $qb->expr()->eq('e.project_id', 'report_project.id'))
				->leftJoin('e', 'cobudget_entry_hashtags', 'report_entry_tag', $qb->expr()->andX($qb->expr()->eq('report_entry_tag.entry_id', 'e.id'), $qb->expr()->eq('report_entry_tag.workspace_id', 'e.workspace_id')))
				->leftJoin('report_entry_tag', 'cobudget_hashtags', 'report_hashtag', $qb->expr()->andX($qb->expr()->eq('report_hashtag.id', 'report_entry_tag.hashtag_id'), $qb->expr()->eq('report_hashtag.workspace_id', 'e.workspace_id')))
				->andWhere($qb->expr()->gte('e.date', $qb->createNamedParameter($from, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->lte('e.date', $qb->createNamedParameter($cutoff, IQueryBuilder::PARAM_INT)));
			foreach (self::ANNUAL_LABELS as $label) $qb->addSelect('e.' . $label['column']);
			if ($projectId !== null) $qb->andWhere($qb->expr()->eq('e.project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)));
			$this->applyAnnualPaymentNarrowing($qb, $narrowing);
			$projected = $includeFuturePayments ? $this->annualProjectedRecurrenceRows($workspaceId, $projectId, $now->getTimestamp(), $to, $narrowing, true)['payments'] : [];
			$result = $qb->executeQuery();
			try {
				$rows = (static function() use ($result, $projected): \Generator {
					while ($row = $result->fetch()) yield $row;
					yield from $projected;
				})();
				return new DataResponse((new ReportBreakdownService())->build($rows, $from, $cutoff, $grouping, $detailType, $detailId, $detailDirect, $this->enabledAnnualLabels(), $periods));
			} finally { $result->closeCursor(); }
		} catch (\InvalidArgumentException $error) {
			return $this->errorResponse($error->getMessage(), Http::STATUS_BAD_REQUEST);
		} catch (\Throwable $error) {
			return $this->loggedErrorResponse($error);
		} finally {
			$this->excludeTransfersInQueries = false;
		}
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 60)]
	public function reportForecast(string $dateFrom = '', string $dateTo = '', string $grouping = 'categories', string $detailType = 'all', string $detailId = 'total', bool $detailDirect = false, ?int $projectId = null, string $entryScope = 'personal', string $categories = '', string $partners = '', string $labels = '', string $hashtags = '', string $amountMin = '', string $amountMax = '', bool $withoutArea = false, string $period = 'year', string $reportFilters = '', string $search = '', string $projects = '', string $periodYears = '', string $periodMonths = ''): DataResponse {
		$this->reportProjectIds = $this->parseAnnualIdList($projects, true);
		$this->reportLabeledOnly = false;
		$this->reportWithoutArea = $withoutArea;
		$this->excludeTransfersInQueries = true;
		try {
			if ($error = $this->authErrorResponse()) return $error;
			if (!in_array($period, ['year', 'quarter', 'week', 'day'], true) || !in_array($grouping, ['categories', 'paymentPartners', 'labelsAndTags'], true)
				|| !in_array($detailType, ['income', 'expense', 'all'], true)
				|| ($detailType === 'all' && $detailId !== 'total')
				|| ($detailId !== 'total' && !ReportLookupService::isKey($detailId) && !preg_match($grouping === 'labelsAndTags' ? '/^(label:[a-zA-Z]+|tag:[1-9][0-9]*)$/D' : '/^[0-9]+$/D', $detailId))) {
				return $this->errorResponse('Invalid report forecast subject', Http::STATUS_BAD_REQUEST);
			}
			$now = $this->calendarDate();
			try {
				$periods = (new AnnualOverviewService())->periods($dateFrom, $dateTo, $now->getTimezone(), $period, $periodYears, $periodMonths);
			} catch (\InvalidArgumentException $error) {
				return $this->errorResponse($error->getMessage(), Http::STATUS_BAD_REQUEST);
			}
			if ($projectId !== null && ($projectId <= 0 || $this->projectVisibleForCurrentUser($projectId) === null)) return $this->errorResponse('Area not found', Http::STATUS_FORBIDDEN);
			$this->entryScope = $this->normalizeEntryScope($entryScope, $projectId);
			$workspaceId = $this->entryScope === 'shared' ? $this->workspaceIdForEntryScope($projectId) : $this->getWorkspaceId();
			if ($workspaceId === null) return $this->errorResponse('Workspace not found', Http::STATUS_FORBIDDEN);
			$from = $periods[0]['dateFrom'];
			$to = $periods[count($periods) - 1]['dateTo'];
			if ($to < $now->getTimestamp()) return new DataResponse(['status' => 'past']);
			$narrowing = $this->annualNarrowingForGrouping($this->parseAnnualPaymentNarrowing($categories, $partners, $labels, $hashtags, $amountMin, $amountMax, $reportFilters, $search), $grouping);
			$qb = $this->buildVisibleEntriesQuery($workspaceId);
			$qb->select('e.id', 'e.date', 'e.type', 'e.amount_cents', 'e.project_id', 'e.description', 'e.recurrence_interval', 'e.recurrence_series_id', 'e.recurrence_parent_id', 'c.id AS category_id', 'c.name AS category_name', 'parent_category.id AS parent_id', 'parent_category.name AS parent_name', 'p.id AS partner_id', 'p.name AS partner_name', 'report_hashtag.id AS hashtag_id', 'report_hashtag.display_name AS hashtag_name')
				->leftJoin('c', 'cobudget_categories', 'parent_category', $qb->expr()->eq('c.parent_category_id', 'parent_category.id'))
				->leftJoin('p', 'cobudget_payment_partners', 'partner_parent', $qb->expr()->eq('p.parent_payment_partner_id', 'partner_parent.id'))
				->addSelect('partner_parent.id AS partner_parent_id', 'partner_parent.name AS partner_parent_name')
				->leftJoin('e', 'cobudget_entries', 'forecast_source', $qb->expr()->andX($qb->expr()->eq('forecast_source.id', 'e.source_entry_id'), $qb->expr()->eq('forecast_source.project_id', 'e.project_id')))
				->addSelect('forecast_source.recurrence_interval AS source_recurrence_interval', 'forecast_source.recurrence_series_id AS source_recurrence_series_id', 'forecast_source.recurrence_parent_id AS source_recurrence_parent_id')
				->leftJoin('e', 'cobudget_entry_hashtags', 'report_entry_tag', $qb->expr()->andX($qb->expr()->eq('report_entry_tag.entry_id', 'e.id'), $qb->expr()->eq('report_entry_tag.workspace_id', 'e.workspace_id')))
				->leftJoin('report_entry_tag', 'cobudget_hashtags', 'report_hashtag', $qb->expr()->andX($qb->expr()->eq('report_hashtag.id', 'report_entry_tag.hashtag_id'), $qb->expr()->eq('report_hashtag.workspace_id', 'e.workspace_id')))
				->andWhere($qb->expr()->orX(
					$qb->expr()->andX($qb->expr()->gte('e.date', $qb->createNamedParameter($from, IQueryBuilder::PARAM_INT)), $qb->expr()->lte('e.date', $qb->createNamedParameter($to, IQueryBuilder::PARAM_INT))),
					$qb->expr()->andX($qb->expr()->eq('e.type', $qb->createNamedParameter('income')), $qb->expr()->gte('e.date', $qb->createNamedParameter($now->modify('-5 years')->getTimestamp(), IQueryBuilder::PARAM_INT)), $qb->expr()->lte('e.date', $qb->createNamedParameter($now->getTimestamp(), IQueryBuilder::PARAM_INT)))
				));
			foreach (self::ANNUAL_LABELS as $label) $qb->addSelect('e.' . $label['column']);
			if ($projectId !== null) $qb->andWhere($qb->expr()->eq('e.project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)));
			$this->applyAnnualPaymentNarrowing($qb, $narrowing);
			// Forecasts always include known future payments, independently of the
			// overview cutoff. Reuse the read-only, exact-allocation recurrence path.
			$projected = $this->annualProjectedRecurrenceRows($workspaceId, $projectId, $now->getTimestamp(), $to, $narrowing, true)['payments'];
			$result = $qb->executeQuery();
			try {
				$rows = (static function() use ($result, $projected): \Generator {
					while ($row = $result->fetch()) yield $row;
					yield from $projected;
				})();
				return new DataResponse((new ReportForecastService())->build($rows, $from, $to, $now, $grouping, $detailType, $detailId, $detailDirect, $this->enabledAnnualLabels(), $periods));
			} finally { $result->closeCursor(); }
		} catch (\InvalidArgumentException $error) {
			return $this->errorResponse($error->getMessage(), Http::STATUS_BAD_REQUEST);
		} catch (\Throwable $error) {
			return $this->loggedErrorResponse($error);
		} finally {
			$this->excludeTransfersInQueries = false;
		}
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 60)]
	public function areaOverview(string $dateFrom = '', string $dateTo = '', string $period = 'year', string $amountView = 'personal', string $grouping = 'categories', bool $includeFuturePayments = false, string $categories = '', string $partners = '', string $labels = '', string $hashtags = '', string $amountMin = '', string $amountMax = '', string $search = '', string $projects = '', string $periodYears = '', string $periodMonths = ''): DataResponse {
		$this->reportProjectIds = $this->parseAnnualIdList($projects, true);
		$this->reportWithoutArea = false;
		$this->reportLabeledOnly = $grouping === 'labelsAndTags';
		$this->excludeTransfersInQueries = true;
		try {
			if ($error = $this->authErrorResponse()) return $error;
			if (!in_array($amountView, ['personal', 'area'], true) || !in_array($period, ['year', 'quarter', 'week', 'day'], true) || !in_array($grouping, ['categories', 'paymentPartners', 'labelsAndTags'], true)) return $this->errorResponse('Invalid area overview selection', Http::STATUS_BAD_REQUEST);
			$now = $this->calendarDate();
			try {
				$periods = (new AnnualOverviewService())->periods($dateFrom, $dateTo, $now->getTimezone(), $period, $periodYears, $periodMonths);
			} catch (\InvalidArgumentException $error) {
				return $this->errorResponse($error->getMessage(), Http::STATUS_BAD_REQUEST);
			}
			$workspaceId = $this->getWorkspaceId();
			if ($workspaceId === null) return $this->errorResponse('Workspace not found', Http::STATUS_FORBIDDEN);
			$areaQuery = $this->db->getQueryBuilder();
			$areaQuery->select('area.id', 'area.name', 'area.workspace_id', 'area.is_archived')
				->selectAlias($areaQuery->createFunction('COUNT(all_members.id)'), 'member_count')
				->from('cobudget_projects', 'area')
				->innerJoin('area', 'cobudget_members', 'own_member', $areaQuery->expr()->andX(
					$areaQuery->expr()->eq('own_member.project_id', 'area.id'),
					$areaQuery->expr()->eq('own_member.user_id', $areaQuery->createNamedParameter((string)$this->userId)),
					$areaQuery->expr()->eq('own_member.personal_workspace_id', $areaQuery->createNamedParameter($workspaceId, IQueryBuilder::PARAM_INT))
				))
				->innerJoin('area', 'cobudget_members', 'all_members', $areaQuery->expr()->eq('all_members.project_id', 'area.id'))
				->groupBy('area.id', 'area.name', 'area.workspace_id', 'area.is_archived');
			$areas = array_column($this->fetchAnnualAggregate($areaQuery), null, 'id');
			$this->entryScope = $amountView === 'area' ? 'shared' : 'personal';
			$this->reportAreaTotals = $amountView === 'area' ? array_values(array_map('intval', array_keys(array_filter($areas, static fn(array $area): bool => (int)$area['member_count'] > 1)))) : null;
			$from = $periods[0]['dateFrom'];
			$to = $periods[count($periods) - 1]['dateTo'];
			$cutoff = $includeFuturePayments ? $to : min($to, $now->getTimestamp());
			$narrowing = $this->annualNarrowingForGrouping($this->parseAnnualPaymentNarrowing($categories, $partners, $labels, $hashtags, $amountMin, $amountMax, '', $search), $grouping);
			// Resolve cross-workspace tag identities by normalized name. The full
			// amount view and its detail links must apply the same visible tag filter.
			$sourceNarrowing = $narrowing;
			$tagNames = [];
			if ($amountView === 'area' && $narrowing['hashtagIds'] !== []) {
				$tags = $this->db->getQueryBuilder();
				$tags->select('normalized_name')->from('cobudget_hashtags')->where($tags->expr()->eq('workspace_id', $tags->createNamedParameter($workspaceId, IQueryBuilder::PARAM_INT)))->andWhere($tags->expr()->in('id', $tags->createNamedParameter($narrowing['hashtagIds'], IQueryBuilder::PARAM_INT_ARRAY)));
				$tagNames = array_column($this->fetchAnnualAggregate($tags), 'normalized_name');
				$sourceNarrowing['hashtagIds'] = [];
				foreach ($areas as &$area) {
					if ((int)$area['member_count'] <= 1) continue;
					$tags = $this->db->getQueryBuilder();
					$tags->select('id')->from('cobudget_hashtags')->where($tags->expr()->eq('workspace_id', $tags->createNamedParameter((int)$area['workspace_id'], IQueryBuilder::PARAM_INT)))->andWhere($tags->expr()->in('normalized_name', $tags->createNamedParameter($tagNames ?: [''], IQueryBuilder::PARAM_STR_ARRAY)));
					$area['filterHashtags'] = array_map('intval', array_column($this->fetchAnnualAggregate($tags), 'id'));
				}
				unset($area);
			}
			$qb = $this->buildVisibleEntriesQuery($workspaceId);
			$qb->select('e.date', 'e.type', 'e.project_id AS group_id')
				->selectAlias($qb->createFunction('SUM(e.amount_cents)'), 'amount_cents')
				->selectAlias($qb->createFunction('COUNT(e.id)'), 'payment_count')
				->andWhere($qb->expr()->gte('e.date', $qb->createNamedParameter($from, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->lte('e.date', $qb->createNamedParameter($cutoff, IQueryBuilder::PARAM_INT)))
				->groupBy('e.date', 'e.type', 'e.project_id');
			$this->applyAnnualPaymentNarrowing($qb, $sourceNarrowing);
			if ($amountView === 'area' && $narrowing['hashtagIds'] !== []) {
				$tagFilter = $this->db->getQueryBuilder();
				$tagFilter->select('area_tag.entry_id')->from('cobudget_entry_hashtags', 'area_tag')
					->innerJoin('area_tag', 'cobudget_hashtags', 'tag_name', $tagFilter->expr()->andX($tagFilter->expr()->eq('tag_name.id', 'area_tag.hashtag_id'), $tagFilter->expr()->eq('tag_name.workspace_id', 'area_tag.workspace_id')))
					->where($tagFilter->expr()->eq('area_tag.entry_id', 'e.id'))->andWhere($tagFilter->expr()->eq('area_tag.workspace_id', 'e.workspace_id'));
				$qb->andWhere($qb->createFunction('EXISTS (' . $tagFilter->getSQL() . ' AND ' . $qb->expr()->in('tag_name.normalized_name', $qb->createNamedParameter($tagNames ?: [''], IQueryBuilder::PARAM_STR_ARRAY)) . ')'));
			}
			$rows = $this->fetchAnnualAggregate($qb);
			if ($includeFuturePayments) {
				$projected = $this->annualProjectedRecurrenceRows($workspaceId, null, $now->getTimestamp(), $to, $narrowing, true)['payments'];
				$enabled = $this->enabledAnnualLabels();
				foreach ($projected as $payment) {
					$labeled = false;
					foreach ($enabled as $label) if ($this->dbBool($payment[$label['column']] ?? false)) $labeled = true;
					if ($this->reportLabeledOnly && !$labeled && !$payment['has_description_tags']) continue;
					$rows[] = ['date' => $payment['date'], 'type' => $payment['type'], 'group_id' => $payment['project_id'], 'amount_cents' => $payment['amount_cents'], 'payment_count' => 1];
				}
			}
			return new DataResponse((new AreaOverviewService())->build($rows, $periods, $now->getTimezone(), $areas, $amountView) + ['periods' => [...$periods, ['dateFrom' => $from, 'dateTo' => $to]], 'cutoff' => $cutoff, 'amountView' => $amountView]);
		} catch (\Throwable $error) {
			return $this->loggedErrorResponse($error);
		} finally {
			$this->reportAreaTotals = null;
			$this->entryScope = 'personal';
			$this->reportLabeledOnly = false;
			$this->excludeTransfersInQueries = false;
		}
	}

	/** History coverage belongs to the selected financial scope, independently of payment filters. */
	private function annualHistoryStart(int $workspaceId, ?int $projectId): ?int {
		$qb = $this->buildVisibleEntriesQuery($workspaceId);
		$qb->selectAlias($qb->createFunction('MIN(e.date)'), 'first_date');
		if ($projectId !== null) $qb->andWhere($qb->expr()->eq('e.project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		try {
			$row = $result->fetch();
			return $row && $row['first_date'] !== null ? (int)$row['first_date'] : null;
		} finally { $result->closeCursor(); }
	}

	private function annualOverviewYears(int $workspaceId, ?int $projectId, \DateTimeZone $timezone): array {
		$qb = $this->buildVisibleEntriesQuery($workspaceId);
		$qb->selectDistinct('e.date');
		if ($projectId !== null) {
			$qb->andWhere($qb->expr()->eq('e.project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)));
		}
		$result = $qb->executeQuery();
		try {
			$dates = (static function() use ($result): \Generator {
				while ($row = $result->fetch()) {
					yield (int)$row['date'];
				}
			})();
			return (new AnnualOverviewService())->availableYears($dates, $timezone);
		} finally {
			$result->closeCursor();
		}
	}

	/**
	 * Label rows follow the user's feature settings. Tag rows repeat a payment
	 * for each description tag. The year total includes a payment once when it
	 * has an enabled label or a description tag.
	 *
	 * @return list<array<string, mixed>>
	 */
	/**
	 * Upcoming occurrences of visible recurring series, through the period end.
	 * The series head can sit outside the period. Areas with a former member are
	 * skipped because the recurring job will not create those payments.
	 *
	 * @param array{categoryIds: list<int>, partnerIds: list<int>, labelKeys: list<string>, labelsRequested: bool, hashtagIds: list<int>, amountMin: ?int, amountMax: ?int} $narrowing
	 * @return array{categories: list<array<string, mixed>>, partners: list<array<string, mixed>>, entries: list<array<string, mixed>>, hashtags: list<array<string, mixed>>, totals: list<array<string, mixed>>}
	 */
	private function annualProjectedRecurrenceRows(int $workspaceId, ?int $projectId, int $after, int $until, array $narrowing, bool $withPayments = false): array {
		$empty = ['categories' => [], 'partners' => [], 'entries' => [], 'hashtags' => [], 'totals' => []];
		if ($withPayments) $empty['payments'] = [];
		if ($after >= $until) {
			return $empty;
		}
		// Personal forecasts use the shared series head and its stored personal
		// allocation. Locked personal copies never carry recurrence automation.
		$qb = $this->buildVisibleEntriesQuery($workspaceId, true);
		$qb->select(
			'e.id',
			'e.description',
			'e.entry_kind',
			'e.project_id',
			'e.type',
			'e.amount_cents',
			'e.recurrence_interval',
			'e.recurrence_multiplier',
			'e.recurrence_next_date',
			'e.recurrence_end_date',
			'e.category_id',
			'c.name AS category_name',
			'c.icon AS category_icon',
			'parent_category.icon AS parent_icon',
			'parent_category.id AS parent_id',
			'parent_category.name AS parent_name',
			'e.payment_partner_id',
			'p.name AS partner_name'
		)
			->leftJoin('c', 'cobudget_categories', 'parent_category', $qb->expr()->eq('c.parent_category_id', 'parent_category.id'))
			->leftJoin('p', 'cobudget_payment_partners', 'partner_parent', $qb->expr()->eq('p.parent_payment_partner_id', 'partner_parent.id'))
			->addSelect('partner_parent.id AS partner_parent_id', 'partner_parent.name AS partner_parent_name')
			->andWhere($qb->expr()->isNotNull('e.recurrence_interval'))
			->andWhere($qb->expr()->isNotNull('e.recurrence_next_date'))
			->andWhere($qb->expr()->lte('e.recurrence_next_date', $qb->createNamedParameter($until, IQueryBuilder::PARAM_INT)));
		if ($this->entryScope === 'personal') {
			$qb->addSelect('future_visibility_share.amount_cents AS snapshot_share_cents');
		}
		foreach (self::ANNUAL_LABELS as $label) {
			$qb->addSelect('e.' . $label['column']);
		}
		if ($projectId !== null) {
			$qb->andWhere($qb->expr()->eq('e.project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)));
		}
		$former = $this->db->getQueryBuilder();
		$former->select('fm.id')
			->from('cobudget_members', 'fm')
			->where($former->expr()->eq('fm.project_id', 'e.project_id'));
		$qb->andWhere($qb->createFunction('NOT EXISTS (' . $former->getSQL() . ' AND ' . $qb->expr()->like('fm.user_id', $qb->createNamedParameter(ParticipantService::FORMER_PREFIX . '%')) . ')'));
		// Amounts must match the personal allocation, and tag IDs must match the
		// report workspace. Apply those after resolving the visible series heads.
		$this->applyAnnualPaymentNarrowing($qb, array_replace($narrowing, [
			'amountMin' => null, 'amountMax' => null, 'hashtagIds' => [],
			'reportFilters' => array_values(array_filter($narrowing['reportFilters'] ?? [], static fn(array $filter): bool => $filter['dimension'] !== 'hashtags')),
		]));
		$heads = $this->fetchAnnualAggregate($qb);
		if ($heads === []) {
			return $empty;
		}
		$projectNames = [];
		$projectIds = array_values(array_unique(array_filter(array_column($heads, 'project_id'))));
		if ($projectIds !== []) {
			$projects = $this->db->getQueryBuilder();
			$projects->select('id', 'name')->from('cobudget_projects')->where($projects->expr()->in('id', $projects->createNamedParameter($projectIds, IQueryBuilder::PARAM_INT_ARRAY)));
			foreach ($this->fetchAnnualAggregate($projects) as $project) $projectNames[(int)$project['id']] = (string)$project['name'];
		}
		$tagsByEntry = [];
		$hasDescriptionTags = [];
		$tagQuery = $this->db->getQueryBuilder();
		$reportTagJoin = $this->reportAreaTotals === null ? 'innerJoin' : 'leftJoin';
		$tagQuery->select('eh.entry_id', 'report_tag.id', 'report_tag.display_name')
			->from('cobudget_entry_hashtags', 'eh')
			->innerJoin('eh', 'cobudget_entries', 'tag_entry', $tagQuery->expr()->andX(
				$tagQuery->expr()->eq('tag_entry.id', 'eh.entry_id'),
				$tagQuery->expr()->eq('tag_entry.workspace_id', 'eh.workspace_id')
			))
			->innerJoin('eh', 'cobudget_hashtags', 'h', $tagQuery->expr()->andX(
				$tagQuery->expr()->eq('h.id', 'eh.hashtag_id'),
				$tagQuery->expr()->eq('h.workspace_id', 'eh.workspace_id')
			))
			->$reportTagJoin('h', 'cobudget_hashtags', 'report_tag', $tagQuery->expr()->andX(
				$tagQuery->expr()->eq('report_tag.normalized_name', 'h.normalized_name'),
				$tagQuery->expr()->eq('report_tag.workspace_id', $tagQuery->createNamedParameter($workspaceId, IQueryBuilder::PARAM_INT))
			))
			->where($tagQuery->expr()->in('eh.entry_id', $tagQuery->createNamedParameter(array_map(static fn(array $head): int => (int)$head['id'], $heads), IQueryBuilder::PARAM_INT_ARRAY)));
		foreach ($this->fetchAnnualAggregate($tagQuery) as $tag) {
			$hasDescriptionTags[(int)$tag['entry_id']] = true;
			if ((int)($tag['id'] ?? 0) <= 0) continue;
			$tagsByEntry[(int)$tag['entry_id']][] = ['id' => (int)$tag['id'], 'name' => (string)$tag['display_name']];
		}
		$enabled = $this->enabledAnnualLabels();
		$service = new AnnualOverviewService();
		foreach ($heads as $head) {
			if (!in_array((string)$head['type'], ['income', 'expense'], true)) {
				continue;
			}
			$amountCents = $this->entryAggregateAmountCents($head, []);
			$tags = $tagsByEntry[(int)$head['id']] ?? [];
			if (!(new ReportScopeService())->matches($head + ['hashtags' => $tags], $narrowing['reportFilters'] ?? [], $enabled)) continue;
			if ((($narrowing['amountMin'] ?? null) !== null && $amountCents < $narrowing['amountMin'])
				|| (($narrowing['amountMax'] ?? null) !== null && $amountCents > $narrowing['amountMax'])
				|| (($narrowing['hashtagIds'] ?? []) !== [] && array_intersect($narrowing['hashtagIds'], array_column($tags, 'id')) === [])
			) {
				continue;
			}
			$end = $head['recurrence_end_date'] === null || $head['recurrence_end_date'] === '' ? null : (int)$head['recurrence_end_date'];
			$dates = $service->recurrenceDates(
				(string)$head['recurrence_interval'],
				(int)$head['recurrence_multiplier'],
				(int)$head['recurrence_next_date'],
				$end,
				$after,
				$until
			);
			if ($dates === []) {
				continue;
			}
			$flags = [];
			foreach (self::ANNUAL_LABELS as $label) {
				$flags[$label['column']] = $this->dbBool($head[$label['column']] ?? false);
			}
			$hasEnabledLabel = false;
			foreach ($enabled as $label) {
				if (!empty($flags[$label['column']])) {
					$hasEnabledLabel = true;
				}
			}
			foreach ($dates as $date) {
				$base = [
					'date' => $date,
					'type' => (string)$head['type'],
					'amount_cents' => $amountCents,
					'payment_count' => 1,
					'project_id' => (int)($head['project_id'] ?? 0),
					'project_name' => $projectNames[(int)($head['project_id'] ?? 0)] ?? '',
				];
				if ($withPayments) $empty['payments'][] = $base + $flags + [
					'id' => 'projected:' . $head['id'] . ':' . $date, 'description' => (string)($head['description'] ?? ''),
					'category_id' => (int)($head['category_id'] ?? 0), 'category_name' => (string)($head['category_name'] ?? ''),
					'category_icon' => (string)($head['category_icon'] ?? 'Shape'),
					'parent_id' => (int)($head['parent_id'] ?? 0), 'parent_name' => (string)($head['parent_name'] ?? ''),
					'partner_parent_id' => (int)($head['partner_parent_id'] ?? 0), 'partner_parent_name' => (string)($head['partner_parent_name'] ?? ''),
					'partner_id' => (int)($head['payment_partner_id'] ?? 0), 'partner_name' => (string)($head['partner_name'] ?? ''),
					'project_id' => (int)($head['project_id'] ?? 0), 'project_name' => $projectNames[(int)($head['project_id'] ?? 0)] ?? '', 'hashtags' => $tags,
					'has_description_tags' => isset($hasDescriptionTags[(int)$head['id']]),
				];
				$empty['categories'][] = $base + [
					'group_id' => (int)($head['category_id'] ?? 0),
					'group_name' => (string)($head['category_name'] ?? ''),
					'group_icon' => (string)($head['category_icon'] ?? 'Shape'),
					'parent_icon' => (string)($head['parent_icon'] ?? 'Shape'),
					'parent_id' => (int)($head['parent_id'] ?? 0),
					'parent_name' => (string)($head['parent_name'] ?? ''),
				];
				$empty['partners'][] = $base + [
					'parent_id' => (int)($head['partner_parent_id'] ?? 0),
					'parent_name' => (string)($head['partner_parent_name'] ?? ''),
					'group_id' => (int)($head['payment_partner_id'] ?? 0),
					'group_name' => (string)($head['partner_name'] ?? ''),
				];
				$empty['entries'][] = $base + $flags;
				foreach ($tags as $tag) {
					if ($tag['id'] <= 0 || trim($tag['name']) === '') {
						continue;
					}
					$empty['hashtags'][] = $base + ['group_id' => $tag['id'], 'group_name' => $tag['name']];
				}
				if ($hasEnabledLabel || $tags !== []) {
					$empty['totals'][] = $base;
				}
			}
		}

		return $empty;
	}

	private function annualLabelAndTagRows(int $workspaceId, int $from, int $cutoff, ?int $projectId, array $narrowing, array $projected = ['entries' => [], 'hashtags' => [], 'totals' => []]): array {
		$labels = $this->enabledAnnualLabels();
		$entries = $this->buildVisibleEntriesQuery($workspaceId);
		$entries->select('e.date', 'e.type')
			->selectAlias($entries->createFunction('SUM(e.amount_cents)'), 'amount_cents')
			->selectAlias($entries->createFunction('COUNT(e.id)'), 'payment_count')
			->andWhere($entries->expr()->gte('e.date', $entries->createNamedParameter($from, IQueryBuilder::PARAM_INT)))
			->andWhere($entries->expr()->lte('e.date', $entries->createNamedParameter($cutoff, IQueryBuilder::PARAM_INT)))
			->groupBy('e.date', 'e.type');
		foreach (self::ANNUAL_LABELS as $label) {
			$entries->addSelect('e.' . $label['column'] . ' AS ' . $label['column']);
			$entries->addGroupBy('e.' . $label['column']);
		}
		if ($projectId !== null) {
			$entries->andWhere($entries->expr()->eq('e.project_id', $entries->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)));
		}
		$this->applyAnnualPaymentNarrowing($entries, $narrowing);

		$hashtags = $this->buildVisibleEntriesQuery($workspaceId);
		$hashtags->select('e.date', 'e.type', 'h.id AS group_id', 'h.display_name AS group_name')
			->selectAlias($hashtags->createFunction('SUM(e.amount_cents)'), 'amount_cents')
			->selectAlias($hashtags->createFunction('COUNT(e.id)'), 'payment_count')
			->innerJoin('e', 'cobudget_entry_hashtags', 'eh', $hashtags->expr()->andX(
				$hashtags->expr()->eq('eh.entry_id', 'e.id'),
				$hashtags->expr()->eq('eh.workspace_id', 'e.workspace_id')
			))
			->innerJoin('eh', 'cobudget_hashtags', 'h', $hashtags->expr()->andX(
				$hashtags->expr()->eq('h.id', 'eh.hashtag_id'),
				$hashtags->expr()->eq('h.workspace_id', 'eh.workspace_id')
			))
			->andWhere($hashtags->expr()->gte('e.date', $hashtags->createNamedParameter($from, IQueryBuilder::PARAM_INT)))
			->andWhere($hashtags->expr()->lte('e.date', $hashtags->createNamedParameter($cutoff, IQueryBuilder::PARAM_INT)))
			->groupBy('e.date', 'e.type', 'h.id', 'h.display_name');
		if ($projectId !== null) {
			$hashtags->andWhere($hashtags->expr()->eq('e.project_id', $hashtags->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)));
		}
		$this->applyAnnualPaymentNarrowing($hashtags, $narrowing);

		$totals = $this->buildVisibleEntriesQuery($workspaceId);
		$totals->select('e.date', 'e.type')
			->selectAlias($totals->createFunction('SUM(e.amount_cents)'), 'amount_cents')
			->selectAlias($totals->createFunction('COUNT(e.id)'), 'payment_count')
			->andWhere($totals->expr()->gte('e.date', $totals->createNamedParameter($from, IQueryBuilder::PARAM_INT)))
			->andWhere($totals->expr()->lte('e.date', $totals->createNamedParameter($cutoff, IQueryBuilder::PARAM_INT)))
			->andWhere($this->annualQualifyingCondition($totals, $labels))
			->groupBy('e.date', 'e.type');
		if ($projectId !== null) {
			$totals->andWhere($totals->expr()->eq('e.project_id', $totals->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)));
		}
		$this->applyAnnualPaymentNarrowing($totals, $narrowing);

		return (new AnnualOverviewService())->expandLabelsAndTags(
			array_merge($this->fetchAnnualAggregate($entries), $projected['entries'] ?? []),
			array_merge($this->fetchAnnualAggregate($hashtags), $projected['hashtags'] ?? []),
			$labels,
			array_merge($this->fetchAnnualAggregate($totals), $projected['totals'] ?? [])
		);
	}

	/**
	 * Match an enabled label or a description tag. The tag check stays outside
	 * the SUM so several tags on one payment still count as one payment.
	 *
	 * @param array<string, array{column: string, name: string}> $labels
	 */
	private function annualQualifyingCondition($qb, array $labels) {
		$allowed = [];
		foreach (self::ANNUAL_LABELS as $label) {
			$allowed[$label['column']] = true;
		}
		$hashtags = $this->db->getQueryBuilder();
		$hashtags->select('eh.entry_id')
			->from('cobudget_entry_hashtags', 'eh')
			->where($hashtags->expr()->eq('eh.entry_id', 'e.id'))
			->andWhere($hashtags->expr()->eq('eh.workspace_id', 'e.workspace_id'));
		$parts = [$qb->createFunction('EXISTS (' . $hashtags->getSQL() . ')')];
		foreach ($labels as $label) {
			$column = (string)($label['column'] ?? '');
			if (!isset($allowed[$column])) {
				continue;
			}
			$parts[] = $qb->expr()->eq('e.' . $column, $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL));
		}

		return $qb->expr()->orX(...$parts);
	}

	/** @return array<string, array{column: string, name: string}> */
	private function enabledAnnualLabels(): array {
		$enabled = [];
		foreach (self::ANNUAL_LABELS as $key => $label) {
			if ($this->config->getUserValue((string)$this->userId, 'cobudget', $label['setting'], 'yes') !== 'yes') {
				continue;
			}
			$enabled[$key] = [
				'column' => $label['column'],
				'name' => $this->l10n->t($label['label']),
			];
		}

		return $enabled;
	}

	/**
	 * Narrow the payments before they are grouped. Values inside one filter
	 * match when any of them applies. The hashtag check stays in EXISTS so a
	 * payment with several tags is still summed once.
	 *
	 * @return array{categoryIds: list<int>, partnerIds: list<int>, labelKeys: list<string>, labelsRequested: bool, hashtagIds: list<int>, amountMin: ?int, amountMax: ?int}
	 */
	private function parseAnnualPaymentNarrowing(string $categories, string $partners, string $labels, string $hashtags, string $amountMin, string $amountMax, string $reportFilters = '', string $search = ''): array {
		$min = $this->parseAnnualAmount($amountMin);
		$max = $this->parseAnnualAmount($amountMax);
		if ($min !== null && $max !== null && $min > $max) {
			[$min, $max] = [$max, $min];
		}

		return [
			'categoryIds' => $this->parseAnnualIdList($categories, true),
			'categoryKinds' => array_values(array_intersect(['income', 'expense'], explode(',', $categories))),
			'partnerIds' => $this->parseAnnualIdList($partners, true),
			'partnerKinds' => array_values(array_intersect(['income', 'expense'], explode(',', $partners))),
			'labelKeys' => $this->parseAnnualLabelList($labels),
			'labelsRequested' => $this->annualListWasRequested($labels),
			'hashtagIds' => $this->parseAnnualIdList($hashtags, false),
			'amountMin' => $min,
			'amountMax' => $max,
			'reportFilters' => (new ReportScopeService())->parse($reportFilters),
			'search' => $search,
		];
	}

	private function parseExcludedPaymentProjectIds(string $projects): array {
		$ids = [];
		foreach (explode(',', $projects) as $part) {
			if (preg_match('/^except-(\d+)$/D', $part, $match) === 1) {
				$id = (int)$match[1];
				$ids[$id] = $id;
				if (count($ids) >= 500) break;
			}
		}
		return array_values($ids);
	}

	/** @return list<int> */
	private function parseAnnualIdList(string $value, bool $allowZero): array {
		$ids = [];
		foreach (explode(',', $value) as $part) {
			$part = trim($part);
			if ($part === '' || preg_match('/^\d+$/', $part) !== 1) {
				continue;
			}
			$id = (int)$part;
			if ($id < 0 || ($id === 0 && !$allowZero) || isset($ids[$id])) {
				continue;
			}
			$ids[$id] = $id;
			if (count($ids) >= 50) {
				break;
			}
		}

		return array_values($ids);
	}

	/** @return list<string> */
	private function parseAnnualLabelList(string $value): array {
		$keys = [];
		foreach (explode(',', $value) as $part) {
			$part = trim($part);
			if ($part === '' || !isset(self::ANNUAL_LABELS[$part]) || isset($keys[$part])) {
				continue;
			}
			$keys[$part] = $part;
			if (count($keys) >= 50) {
				break;
			}
		}

		return array_values($keys);
	}

	private function annualListWasRequested(string $value): bool {
		foreach (explode(',', $value) as $part) {
			if (trim($part) !== '') {
				return true;
			}
		}

		return false;
	}

	private function parseAnnualAmount(string $value): ?int {
		$value = trim(str_replace(',', '.', $value));
		if ($value === '' || preg_match('/^\d+(?:\.\d{1,2})?$/', $value) !== 1) {
			return null;
		}
		[$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
		if (strlen($whole) > 12) {
			return null;
		}

		return ((int)$whole * 100) + (int)str_pad(substr($fraction, 0, 2), 2, '0');
	}

	/**
	 * Category, partner and label filters repeat the rows of those groupings.
	 * Description tags still narrow which payments contribute to a label or tag row.
	 *
	 * @param array{categoryIds: list<int>, partnerIds: list<int>, labelKeys: list<string>, labelsRequested: bool, hashtagIds: list<int>, amountMin: ?int, amountMax: ?int} $narrowing
	 * @return array{categoryIds: list<int>, partnerIds: list<int>, labelKeys: list<string>, labelsRequested: bool, hashtagIds: list<int>, amountMin: ?int, amountMax: ?int}
	 */
	private function annualNarrowingForGrouping(array $narrowing, string $grouping): array {
		if ($grouping === 'categories') {
			$narrowing['categoryIds'] = [];
			$narrowing['categoryKinds'] = [];
		} elseif ($grouping === 'paymentPartners') {
			$narrowing['partnerIds'] = [];
			$narrowing['partnerKinds'] = [];
		} elseif ($grouping === 'labelsAndTags') {
			$narrowing['labelKeys'] = [];
			$narrowing['labelsRequested'] = false;
		}

		return $narrowing;
	}

	/** @param array{categoryIds?: list<int>, partnerIds?: list<int>, labelKeys?: list<string>, labelsRequested?: bool, hashtagIds?: list<int>, amountMin?: ?int, amountMax?: ?int} $narrowing */
	private function annualNarrowingIsActive(array $narrowing): bool {
		return ($narrowing['reportFilters'] ?? []) !== []
			|| ($narrowing['categoryIds'] ?? []) !== []
			|| ($narrowing['categoryKinds'] ?? []) !== []
			|| ($narrowing['partnerIds'] ?? []) !== []
			|| ($narrowing['partnerKinds'] ?? []) !== []
			|| !empty($narrowing['labelsRequested'])
			|| ($narrowing['hashtagIds'] ?? []) !== []
			|| ($narrowing['amountMin'] ?? null) !== null
			|| ($narrowing['amountMax'] ?? null) !== null;
	}

	/** @param list<int> $ids */
	private function applyAnnualIdChoice($qb, array $ids, string $column, string $joinedId, ?string $parentColumn = null, array $parts = []): void {
		if ($ids === [] && $parts === []) {
			return;
		}
		$positive = array_values(array_filter($ids, static fn(int $id): bool => $id > 0));
		if (in_array(0, $ids, true)) {
			$parts[] = $qb->expr()->isNull($joinedId);
		}
		if ($positive !== []) {
			$parts[] = $qb->expr()->in($column, $qb->createNamedParameter($positive, IQueryBuilder::PARAM_INT_ARRAY));
			if ($parentColumn !== null) $parts[] = $qb->expr()->in($parentColumn, $qb->createNamedParameter($positive, IQueryBuilder::PARAM_INT_ARRAY));
		}
		if (count($parts) === 1) {
			$qb->andWhere($parts[0]);
		} elseif ($parts !== []) {
			$qb->andWhere($qb->expr()->orX(...$parts));
		}
	}

	/** Each drill-down choice intersects the original report filters, including choices in the same dimension. */
	private function applyReportScope($qb, array $filters): void {
		$enabled = $this->enabledAnnualLabels();
		foreach ($filters as $filter) {
			$id = $filter['id'];
			$dimension = $filter['dimension'];
			if (in_array($dimension, ['categories', 'paymentPartners'], true) && (str_starts_with($id, 'name:') || str_contains($id, ':area:'))) {
				$this->applyReportLookupScope($qb, $filter);
			} elseif ($dimension === 'type') {
				$qb->andWhere($qb->expr()->eq('e.type', $qb->createNamedParameter($id)));
			} elseif (in_array($dimension, ['categories', 'paymentPartners'], true)) {
				$category = $dimension === 'categories';
				$this->applyAnnualIdChoice($qb, [(int)$id], $category ? 'e.category_id' : 'e.payment_partner_id',
					$category ? 'c.id' : 'p.id', $filter['direct'] ? null : ($category ? 'c.parent_category_id' : 'p.parent_payment_partner_id'));
			} elseif ($dimension === 'projects') {
				$match = $qb->expr()->eq('e.project_id', $qb->createNamedParameter((int)$id, IQueryBuilder::PARAM_INT));
				$qb->andWhere($id === '0' ? $qb->expr()->orX($qb->expr()->isNull('e.project_id'), $match) : $match);
			} elseif ($dimension === 'labels') {
				if ($id !== '') {
					$qb->andWhere(isset($enabled[$id])
						? $qb->expr()->eq('e.' . $enabled[$id]['column'], $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL))
						: $qb->expr()->eq('e.id', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
				} else {
					foreach ($enabled as $label) $qb->andWhere($qb->expr()->orX($qb->expr()->isNull('e.' . $label['column']), $qb->expr()->eq('e.' . $label['column'], $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL))));
				}
			} elseif ($dimension === 'hashtags') {
				$tags = $this->db->getQueryBuilder();
				$tags->select('scope_tag.entry_id')->from('cobudget_entry_hashtags', 'scope_tag')
					->where($tags->expr()->eq('scope_tag.entry_id', 'e.id'))
					->andWhere($tags->expr()->eq('scope_tag.workspace_id', 'e.workspace_id'));
				$condition = $id === '0' ? '' : ' AND ' . $qb->expr()->eq('scope_tag.hashtag_id', $qb->createNamedParameter((int)$id, IQueryBuilder::PARAM_INT));
				$qb->andWhere($qb->createFunction(($id === '0' ? 'NOT EXISTS (' : 'EXISTS (') . $tags->getSQL() . $condition . ')'));
			}
		}
	}

	/** Resolve display groups from authorized history and series heads, then narrow the original query. */
	private function applyReportLookupScope($qb, array $filter): void {
		[$key, $area] = ReportLookupService::split($filter['id']);
		$lookups = $this->buildVisibleEntriesQuery($this->reportLookupWorkspaceId, true);
		$category = $filter['dimension'] === 'categories';
		$alias = $category ? 'c' : 'p';
		$lookups->selectDistinct($alias . '.id AS group_id')->addSelect($alias . '.name AS group_name');
		$lookups->leftJoin($alias, $category ? 'cobudget_categories' : 'cobudget_payment_partners', 'scope_lookup_parent',
			$lookups->expr()->eq($category ? 'c.parent_category_id' : 'p.parent_payment_partner_id', 'scope_lookup_parent.id'))
			->addSelect('scope_lookup_parent.id AS parent_id', 'scope_lookup_parent.name AS parent_name');
		$ids = [];
		foreach ($this->fetchAnnualAggregate($lookups) as $row) {
			if (ReportLookupService::matchesAggregate($row, $filter['dimension'], $key, $filter['direct'])) $ids[] = (int)($row['group_id'] ?? 0);
		}
		if ($ids === []) $qb->andWhere($qb->expr()->eq('e.id', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
		else $this->applyAnnualIdChoice($qb, array_values(array_unique($ids)), $category ? 'e.category_id' : 'e.payment_partner_id', $alias . '.id');
		if ($area !== null) $this->applyReportScope($qb, [['dimension' => 'projects', 'id' => (string)$area, 'direct' => true]]);
	}

	/** @param array{categoryIds?: list<int>, partnerIds?: list<int>, labelKeys?: list<string>, labelsRequested?: bool, hashtagIds?: list<int>, amountMin?: ?int, amountMax?: ?int, reportFilters?: list<array>} $narrowing */
	private function applyAnnualPaymentNarrowing($qb, array $narrowing): void {
		$this->applyEntrySearch($qb, $narrowing['search'] ?? '');
		if ($this->reportLabeledOnly) $qb->andWhere($this->annualQualifyingCondition($qb, $this->enabledAnnualLabels()));
		if (!$this->annualNarrowingIsActive($narrowing)) {
			return;
		}
		$this->applyReportScope($qb, $narrowing['reportFilters'] ?? []);
		foreach ([
			['category', 'e.category_id', 'c', $this->includeSubcategories ? 'c.parent_category_id' : null],
			['partner', 'e.payment_partner_id', 'p', null],
		] as [$lookup, $column, $alias, $parentColumn]) {
			$kinds = $narrowing[$lookup . 'Kinds'] ?? [];
			$parts = $kinds === [] ? [] : [
				$qb->expr()->in($alias . '.type', $qb->createNamedParameter($kinds, IQueryBuilder::PARAM_STR_ARRAY)),
			];
			$this->applyAnnualIdChoice($qb, $narrowing[$lookup . 'Ids'] ?? [], $column, $alias . '.id', $parentColumn, $parts);
		}

		$enabled = $this->enabledAnnualLabels();
		$labelKeys = array_values(array_filter(
			$narrowing['labelKeys'] ?? [],
			static fn(string $key): bool => isset($enabled[$key])
		));
		if (!empty($narrowing['labelsRequested']) && $labelKeys === []) {
			$qb->andWhere($qb->expr()->eq('e.id', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
		} elseif ($labelKeys !== []) {
			$parts = [];
			foreach ($labelKeys as $key) {
				$parts[] = $qb->expr()->eq('e.' . $enabled[$key]['column'], $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL));
			}
			$qb->andWhere(count($parts) === 1 ? $parts[0] : $qb->expr()->orX(...$parts));
		}

		$hashtagIds = $narrowing['hashtagIds'] ?? [];
		if ($hashtagIds !== []) {
			$placeholder = $qb->createNamedParameter($hashtagIds, IQueryBuilder::PARAM_INT_ARRAY);
			$hashtags = $this->db->getQueryBuilder();
			$hashtags->select('eh.entry_id')
				->from('cobudget_entry_hashtags', 'eh')
				->where($hashtags->expr()->eq('eh.entry_id', 'e.id'))
				->andWhere($hashtags->expr()->eq('eh.workspace_id', 'e.workspace_id'));
			$qb->andWhere($qb->createFunction('EXISTS (' . $hashtags->getSQL() . ' AND ' . $qb->expr()->in('eh.hashtag_id', $placeholder) . ')'));
		}

		if (($narrowing['amountMin'] ?? null) !== null) {
			$qb->andWhere($qb->expr()->gte('e.amount_cents', $qb->createNamedParameter($narrowing['amountMin'], IQueryBuilder::PARAM_INT)));
		}
		if (($narrowing['amountMax'] ?? null) !== null) {
			$qb->andWhere($qb->expr()->lte('e.amount_cents', $qb->createNamedParameter($narrowing['amountMax'], IQueryBuilder::PARAM_INT)));
		}
	}

	/**
	 * Filter options follow payments that exist in the selected year and scope.
	 * They stay independent of the extra filter and of the payments-until-today cutoff.
	 *
	 * @return array{categoryIds: list<int>, partnerIds: list<int>, labels: list<string>}
	 */
	private function annualFilterChoices(int $workspaceId, ?int $projectId, int $from, int $to): array {
		$labels = $this->enabledAnnualLabels();
		$qb = $this->buildVisibleEntriesQuery($workspaceId);
		$qb->select('c.id AS category_id', 'p.id AS partner_id')
			->andWhere($qb->expr()->gte('e.date', $qb->createNamedParameter($from, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lte('e.date', $qb->createNamedParameter($to, IQueryBuilder::PARAM_INT)))
			->groupBy('c.id', 'p.id');
		foreach ($labels as $label) {
			$qb->selectAlias($qb->createFunction('MAX(CASE WHEN e.' . $label['column'] . ' = ' . $qb->createNamedParameter(true, \PDO::PARAM_BOOL) . ' THEN 1 ELSE 0 END)'), $label['column']);
		}
		if ($projectId !== null) {
			$qb->andWhere($qb->expr()->eq('e.project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)));
		}
		$categoryIds = [];
		$partnerIds = [];
		$usedLabels = [];
		foreach ($this->fetchAnnualAggregate($qb) as $row) {
			$categoryId = (int)($row['category_id'] ?? 0);
			$partnerId = (int)($row['partner_id'] ?? 0);
			$categoryIds[$categoryId > 0 ? $categoryId : 0] = $categoryId > 0 ? $categoryId : 0;
			$partnerIds[$partnerId > 0 ? $partnerId : 0] = $partnerId > 0 ? $partnerId : 0;
			foreach ($labels as $key => $label) {
				if ($this->annualFlagIsSet($row[$label['column']] ?? null)) {
					$usedLabels[$key] = $key;
				}
			}
		}
		$categoryIds = array_values($categoryIds);
		$partnerIds = array_values($partnerIds);
		sort($categoryIds, SORT_NUMERIC);
		sort($partnerIds, SORT_NUMERIC);

		return [
			'categoryIds' => $categoryIds,
			'partnerIds' => $partnerIds,
			'labels' => array_values(array_filter(
				array_keys($labels),
				static fn(string $key): bool => isset($usedLabels[$key])
			)),
		];
	}

	private function annualFlagIsSet(mixed $value): bool {
		return $value === true || $value === 1 || $value === '1';
	}

	/** @return list<array{id: int, displayName: string}> */
	private function annualHashtagChoices(int $workspaceId, ?int $projectId, int $from, int $to): array {
		$qb = $this->buildVisibleEntriesQuery($workspaceId);
		$qb->select('h.id', 'h.display_name')
			->innerJoin('e', 'cobudget_entry_hashtags', 'eh', $qb->expr()->andX(
				$qb->expr()->eq('eh.entry_id', 'e.id'),
				$qb->expr()->eq('eh.workspace_id', 'e.workspace_id')
			))
			->innerJoin('eh', 'cobudget_hashtags', 'h', $qb->expr()->andX(
				$qb->expr()->eq('h.id', 'eh.hashtag_id'),
				$qb->expr()->eq('h.workspace_id', 'eh.workspace_id')
			))
			->andWhere($qb->expr()->gte('e.date', $qb->createNamedParameter($from, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lte('e.date', $qb->createNamedParameter($to, IQueryBuilder::PARAM_INT)))
			->groupBy('h.id', 'h.display_name')
			->orderBy('h.display_name', 'ASC');
		if ($projectId !== null) {
			$qb->andWhere($qb->expr()->eq('e.project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)));
		}
		$choices = [];
		foreach ($this->fetchAnnualAggregate($qb) as $row) {
			$id = (int)($row['id'] ?? 0);
			$name = trim((string)($row['display_name'] ?? ''));
			if ($id <= 0 || $name === '') {
				continue;
			}
			$choices[] = ['id' => $id, 'displayName' => $name];
		}

		return $choices;
	}

	private function fetchAnnualAggregate($qb): array {
		$result = $qb->executeQuery();
		try {
			return $result->fetchAll();
		} finally {
			$result->closeCursor();
		}
	}

	/**
	 * Suggests a category only when this user's personal payment history shows
	 * a clear habit for the exact workspace, area, type and payment partner.
	 *
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 60)]
	public function suggestCategory(int $paymentPartnerId, string $type = 'expense', ?int $projectId = null): DataResponse {
		try {
			if ($error = $this->authErrorResponse()) {
				return $error;
			}
			if ($validationError = $this->validatePositiveId($paymentPartnerId, 'Invalid payment partner id')) {
				return $validationError;
			}
			if (!in_array($type, ['expense', 'income'], true)) {
				return $this->errorResponse('Invalid payment type', Http::STATUS_BAD_REQUEST);
			}
			if ($projectId !== null && $projectId <= 0) {
				return $this->errorResponse('Invalid area id', Http::STATUS_BAD_REQUEST);
			}
			if ($projectId !== null && $this->projectVisibleForCurrentUser($projectId) === null) {
				return $this->errorResponse('Area not found', Http::STATUS_NOT_FOUND);
			}
			if (!$this->paymentPartnerAvailableInActiveWorkspace($paymentPartnerId, $projectId)) {
				return $this->errorResponse('Payment partner not found', Http::STATUS_NOT_FOUND);
			}

			$workspaceId = $this->getWorkspaceId();
			if ($workspaceId === null) {
				return $this->errorResponse('Workspace not found', Http::STATUS_FORBIDDEN);
			}

			$qb = $this->db->getQueryBuilder();
			$qb->select('e.category_id')
				->selectAlias($qb->createFunction('COUNT(*)'), 'usage_count')
				->from('cobudget_entries', 'e')
				->where($qb->expr()->eq('e.user_id', $qb->createNamedParameter($this->userId)))
				->andWhere($qb->expr()->eq('e.workspace_id', $qb->createNamedParameter($workspaceId, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->eq('e.entry_kind', $qb->createNamedParameter('personal')))
				->andWhere($qb->expr()->eq('e.type', $qb->createNamedParameter($type)))
				->andWhere($qb->expr()->eq('e.payment_partner_id', $qb->createNamedParameter($paymentPartnerId, IQueryBuilder::PARAM_INT)))
				->groupBy('e.category_id');

			if ($projectId === null) {
				$qb->andWhere($qb->expr()->isNull('e.project_id'));
			} else {
				$qb->andWhere($qb->expr()->eq('e.project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)));
			}

			$rows = $qb->executeQuery()->fetchAll();
			$total = array_sum(array_map(static fn(array $row): int => (int)$row['usage_count'], $rows));
			if ($total < 3) {
				return new DataResponse(['suggestion' => null]);
			}

			$hiddenCategoryIds = $projectId !== null
				? $this->projectHiddenCategoryIds($projectId)
				: json_decode(
					$this->config->getUserValue((string)$this->userId, 'cobudget', 'hidden_categories', '[]'),
					true
				);
			$hiddenCategoryIds = is_array($hiddenCategoryIds)
				? array_values(array_unique(array_filter(array_map('intval', $hiddenCategoryIds), static fn(int $id): bool => $id > 0)))
				: [];
			$candidates = [];
			foreach ($rows as $row) {
				$categoryId = isset($row['category_id']) ? (int)$row['category_id'] : 0;
				if ($categoryId <= 0
					|| in_array($categoryId, $hiddenCategoryIds, true)
					|| !$this->categoryAvailableInActiveWorkspace($categoryId, $projectId)) {
					continue;
				}
				$candidates[] = [
					'category_id' => $categoryId,
					'usage_count' => (int)$row['usage_count'],
				];
			}
			usort($candidates, static fn(array $left, array $right): int => $right['usage_count'] <=> $left['usage_count']);
			$top = $candidates[0] ?? null;
			if ($top === null
				|| $top['usage_count'] / $total < 0.8
				|| (($candidates[1]['usage_count'] ?? -1) === $top['usage_count'])) {
				return new DataResponse(['suggestion' => null]);
			}

			return new DataResponse([
				'suggestion' => [
					'categoryId' => $top['category_id'],
					'sampleCount' => $total,
					'matchCount' => $top['usage_count'],
					'confidence' => $top['usage_count'] / $total,
				],
			]);
		} catch (\Throwable $e) {
			return $this->loggedErrorResponse($e);
		}
	}

	/**
	 * Returns one payment that is visible to the current user. Locked personal
	 * payments use this endpoint to open their shared source for editing.
	 *
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 60)]
	public function show(int $id): DataResponse {
		try {
			if ($error = $this->authErrorResponse()) {
				return $error;
			}
			if ($validationError = $this->validatePositiveId($id)) {
				return $validationError;
			}

			$visible = $this->entryVisibleInActiveWorkspace($id);
			if ($visible === null) {
				return $this->errorResponse('Payment not found', Http::STATUS_NOT_FOUND);
			}

			$qb = $this->db->getQueryBuilder();
			$qb->select('e.*', 'c.name AS category_name', 'c.icon AS category_icon', 'p.name AS paymentPartner', 'pr.name AS project_name', 'pr.owner_id AS project_owner_id', 'source_e.user_id AS source_user_id', 'source_e.created_by AS source_created_by', 'source_e.is_settled AS source_is_settled', 'source_e.amount_cents AS source_amount_cents')
				->from('cobudget_entries', 'e')
				->leftJoin('e', 'cobudget_categories', 'c', $qb->expr()->eq('e.category_id', 'c.id'))
				->leftJoin('e', 'cobudget_payment_partners', 'p', $qb->expr()->eq('e.payment_partner_id', 'p.id'))
				->leftJoin('e', 'cobudget_projects', 'pr', $qb->expr()->eq('e.project_id', 'pr.id'))
				->leftJoin('e', 'cobudget_entries', 'source_e', $qb->expr()->eq('e.source_entry_id', 'source_e.id'))
				->where($qb->expr()->eq('e.id', $qb->createNamedParameter($id, \PDO::PARAM_INT)))
				->setMaxResults(1);
			$row = $qb->executeQuery()->fetch();
			if (!$row) {
				return $this->errorResponse('Payment not found', Http::STATUS_NOT_FOUND);
			}

			$row = $this->normalizeEntryRow($row);
			$row['editable_entry_id'] = !empty($row['is_locked']) && !empty($row['source_entry_id'])
				? (int)$row['source_entry_id']
				: (int)$row['id'];
			$row['can_delete'] = $this->canDeleteVisibleEntry($row);
			$row = $this->hashtagService->attachHashtagsToEntries([$row])[0] ?? $row;
			$row = $this->attachEntryAttachmentDetails([$row], (int)$row['workspace_id'])[0] ?? $row;
			$row = $this->attachEntryHistoryFlags([$row], (int)$row['workspace_id'])[0] ?? $row;

			return new DataResponse(['entry' => $row]);
		} catch (\Throwable $e) {
			return $this->loggedErrorResponse($e);
		}
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 5, period: 300)]
	public function exportCsv(
		string $search = '',
		?int $paymentPartnerId = null,
		?int $categoryId = null,
		?int $dateFrom = null,
		?int $dateTo = null,
		string $type = 'all',
		string $sortBy = 'date',
		string $sortDir = 'desc',
		?int $projectId = null,
		?bool $isSettled = null,
		?bool $isRecurring = null,
		?bool $isSubscription = null,
		?bool $isFixedCost = null,
		?bool $isChildRelated = null,
		?bool $isImportant = null,
		?bool $needsReview = null,
		?bool $isTaxRelevant = null,
		?bool $hasReminder = null,
		?bool $hasAttachment = null,
		?int $hashtagId = null,
		$isFuturePayments = false,
		string $entryScope = 'personal',
		bool $includeFuturePayments = false,
		bool $includeSubcategories = false,
		?bool $isInsurance = null,
		string $categories = '',
		string $partners = '',
		string $labels = '',
		string $hashtags = '',
		string $amountMin = '',
		string $amountMax = '',
		string $projects = '',
		string $periodYears = '',
		string $periodMonths = '',
		bool $clipboard = false,
		?int $settlementId = null
	): Response {
		$this->exportSettlementId = null;
		$this->exportSettledSharedProject = false;
		$this->includeFuturePayments = $includeFuturePayments;
		$this->includeSubcategories = $includeSubcategories;
		$this->paymentProjectIds = $this->parseAnnualIdList($projects, true);
		$this->includeAssignedPaymentAreas = in_array('assigned', explode(',', $projects), true);
		$this->excludedPaymentProjectIds = $this->parseExcludedPaymentProjectIds($projects);
		$this->paymentNarrowing = $this->parseAnnualPaymentNarrowing($categories, $partners, $labels, $hashtags, $amountMin, $amountMax);
		$isFuture = ($isFuturePayments === true || $isFuturePayments === 'true');
		try {
			if ($error = $this->authErrorResponse()) {
				return $error;
			}
			if ($settlementId !== null) {
				if ($validationError = $this->validatePositiveId($settlementId)) {
					return $validationError;
				}
				if ($validationError = $this->validatePositiveId((int)$projectId)) {
					return $validationError;
				}
				$entryScope = 'shared';
				$isSettled = true;
				$this->includeFuturePayments = true;
				$this->exportSettlementId = $settlementId;
			}
			$this->exportSettledSharedProject = $isSettled === true || $settlementId !== null;

			$this->paymentCalendarRanges = $this->paymentCalendarRanges($periodYears, $periodMonths);
			$this->entryScope = $this->normalizeEntryScope($entryScope, $projectId);
			$workspaceId = $this->entryScope === 'shared' ? $this->workspaceIdForEntryScope($projectId) : $this->getWorkspaceId();
			if ($workspaceId === null) {
				return $this->errorResponse('Area not found or not in the active workspace', Http::STATUS_FORBIDDEN);
			}
			if ($settlementId !== null && !$this->settlementBelongsToProject($settlementId, (int)$projectId, $workspaceId)) {
				return $this->errorResponse('Settlement not found', Http::STATUS_NOT_FOUND);
			}
			$projectShareBasisPoints = $this->projectShareBasisPointsFromProjects($this->fetchDashboardProjects($workspaceId));
			$entries = $clipboard
				? $this->fetchEntryRows($workspaceId, self::CLIPBOARD_EXPORT_LIMIT + 1, 0, $search, $paymentPartnerId, $categoryId, $dateFrom, $dateTo, $type, $sortBy, $sortDir, $projectId, $isSettled, $isRecurring, $isSubscription, $isFixedCost, $isChildRelated, $isImportant, $needsReview, $isTaxRelevant, $hasReminder, $hasAttachment, $hashtagId, $isFuture, $projectShareBasisPoints, $isInsurance)
				: $this->fetchEntryRows($workspaceId, self::EXPORT_LIMIT, 0, $search, $paymentPartnerId, $categoryId, $dateFrom, $dateTo, $type, $sortBy, $sortDir, $projectId, $isSettled, $isRecurring, $isSubscription, $isFixedCost, $isChildRelated, $isImportant, $needsReview, $isTaxRelevant, $hasReminder, $hasAttachment, $hashtagId, $isFuture, $projectShareBasisPoints, $isInsurance);
			if ($clipboard && count($entries) > self::CLIPBOARD_EXPORT_LIMIT) {
				return $this->errorResponse($this->l10n->t('At most %s payments can be copied to the clipboard. Please narrow your filters or export a CSV file.', [(string)self::CLIPBOARD_EXPORT_LIMIT]), Http::STATUS_BAD_REQUEST);
			}
			$csv = $this->buildEntriesCsv($entries, $projectShareBasisPoints);
			$filename = 'cobudget-zahlungen-' . date('Ymd-His') . '.csv';

			return new DataDownloadResponse($csv, $filename, 'text/csv; charset=UTF-8');
			} catch (\Throwable $e) {
				return $this->loggedErrorResponse($e);
			} finally {
				$this->exportSettlementId = null;
				$this->exportSettledSharedProject = false;
			}
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 60)]
	public function dashboard(
		int $limit = 50,
		int $offset = 0,
		string $search = '',
		?int $paymentPartnerId = null,
		?int $categoryId = null,
		?int $dateFrom = null,
		?int $dateTo = null,
		string $type = 'all',
		string $sortBy = 'date',
		string $sortDir = 'desc',
		?int $projectId = null,
		?bool $isSettled = null,
		?bool $isRecurring = null,
		?bool $isSubscription = null,
		?bool $isFixedCost = null,
		?bool $isChildRelated = null,
		?bool $isImportant = null,
		?bool $needsReview = null,
		?bool $isTaxRelevant = null,
		?bool $hasReminder = null,
		?bool $hasAttachment = null,
		?int $hashtagId = null,
		$isFuturePayments = false,
		$summaryOnly = false,
		string $entryScope = 'personal',
		bool $includeFuturePayments = false,
		bool $includeSubcategories = false,
		?bool $isInsurance = null,
		string $categories = '',
		string $partners = '',
		string $labels = '',
		string $hashtags = '',
		string $amountMin = '',
		string $amountMax = '',
		string $reportFilters = '',
		string $projects = '',
		string $periodYears = '',
		string $periodMonths = ''
	): DataResponse {
		$this->includeFuturePayments = $includeFuturePayments;
		$this->includeSubcategories = $includeSubcategories;
		$this->paymentProjectIds = $this->parseAnnualIdList($projects, true);
		$this->includeAssignedPaymentAreas = in_array('assigned', explode(',', $projects), true);
		$this->excludedPaymentProjectIds = $this->parseExcludedPaymentProjectIds($projects);
		$this->excludeTransfersInQueries = ($reportFilters !== '');
		$isFuture = ($isFuturePayments === true || $isFuturePayments === 'true');
		$isSummaryOnly = ($summaryOnly === true || $summaryOnly === 'true' || $summaryOnly === 1 || $summaryOnly === '1');
		try {
			if ($error = $this->authErrorResponse()) {
				return $error;
			}
			$this->paymentNarrowing = $this->parseAnnualPaymentNarrowing($categories, $partners, $labels, $hashtags, $amountMin, $amountMax, $reportFilters);
			[$limit, $offset] = $this->normalizePagination($limit, $offset);

			$this->paymentCalendarRanges = $this->paymentCalendarRanges($periodYears, $periodMonths);
			$this->entryScope = $this->normalizeEntryScope($entryScope, $projectId);
			$workspaceId = $this->entryScope === 'shared' ? $this->workspaceIdForEntryScope($projectId) : $this->getWorkspaceId();
			if ($workspaceId === null) {
				return $this->errorResponse('Area not found or not in the active workspace', Http::STATUS_FORBIDDEN);
			}
			if ($isSummaryOnly) {
				$projectShareBasisPoints = $this->fetchCurrentUserProjectShareBasisPoints();
				$summaryData = $this->fetchEntryAggregateData($workspaceId, $search, $paymentPartnerId, $categoryId, $dateFrom, $dateTo, $type, 'date', 'desc', $projectId, $isSettled, $isRecurring, $isSubscription, $isFixedCost, $isChildRelated, $isImportant, $needsReview, $isTaxRelevant, $hasReminder, $hasAttachment, $hashtagId, $isFuture, $projectShareBasisPoints, $isInsurance, countsOnly: true);
				$futureSummaryData = $this->fetchEntryAggregateData($workspaceId, $search, $paymentPartnerId, $categoryId, null, null, $type, 'date', 'asc', $projectId, $isSettled, $isRecurring, $isSubscription, $isFixedCost, $isChildRelated, $isImportant, $needsReview, $isTaxRelevant, $hasReminder, $hasAttachment, $hashtagId, true, $projectShareBasisPoints, $isInsurance, countsOnly: true);

				return new DataResponse([
					'tagCounts' => $this->dashboardTagCountsFromAggregates($summaryData, $futureSummaryData),
				]);
			}

			$projects = $this->fetchDashboardProjects($workspaceId);
			$projectShareBasisPoints = $this->projectShareBasisPointsFromProjects($projects);
			$main = $this->fetchEntryListPayload($workspaceId, $limit, $offset, $search, $paymentPartnerId, $categoryId, $dateFrom, $dateTo, $type, $sortBy, $sortDir, $projectId, $isSettled, $isRecurring, $isSubscription, $isFixedCost, $isChildRelated, $isImportant, $needsReview, $isTaxRelevant, $hasReminder, $hasAttachment, $hashtagId, $isFuture, $projectShareBasisPoints, false, $isInsurance);
			$mainAggregate = $main['_aggregate'];
			unset($main['_aggregate']);
			$calendarNow = $this->calendarDate();
			$currentYearStart = $calendarNow->setDate((int)$calendarNow->format('Y'), 1, 1)->setTime(0, 0)->getTimestamp();
			$currentYearData = $this->fetchEntryAggregateData($workspaceId, $search, $paymentPartnerId, $categoryId, $currentYearStart, null, $type, 'date', 'desc', $projectId, $isSettled, $isRecurring, $isSubscription, $isFixedCost, $isChildRelated, $isImportant, $needsReview, $isTaxRelevant, $hasReminder, $hasAttachment, $hashtagId, false, $projectShareBasisPoints, $isInsurance);
			$futureData = $this->fetchEntryAggregateData($workspaceId, $search, $paymentPartnerId, $categoryId, $dateFrom, $dateTo, $type, 'date', 'asc', $projectId, $isSettled, $isRecurring, $isSubscription, $isFixedCost, $isChildRelated, $isImportant, $needsReview, $isTaxRelevant, $hasReminder, $hasAttachment, $hashtagId, true, $projectShareBasisPoints, $isInsurance);

			return new DataResponse([
				'entries' => $main['entries'],
				'filterAvailability' => $main['filterAvailability'],
				'total' => $main['total'],
				'limit' => $main['limit'],
				'offset' => $main['offset'],
				'dateGroups' => $main['dateGroups'],
				'metrics' => $this->buildDashboardMetricsFromAggregates($mainAggregate, $currentYearData, $futureData),
				'years' => $this->annualOverviewYears($workspaceId, null, $calendarNow->getTimezone()),
				'tagCounts' => $this->dashboardTagCountsFromAggregates($mainAggregate, $futureData),
				'lookups' => [
					'categories' => $this->fetchDashboardCategories($workspaceId),
					'paymentPartners' => $this->fetchDashboardPaymentPartners($workspaceId),
					'projects' => $projects,
					'hashtags' => $this->hashtagService->fetchVisibleHashtagsForUser($workspaceId, (string)$this->userId),
				],
			]);
		} catch (\InvalidArgumentException $error) {
			return $this->errorResponse($error->getMessage(), Http::STATUS_BAD_REQUEST);
		} catch (\Throwable $e) {
			return $this->loggedErrorResponse($e);
		} finally {
			$this->excludeTransfersInQueries = false;
		}
	}

	private function fetchEntryListPayload(
		int $workspaceId,
		int $limit,
		int $offset,
		string $search,
		?int $paymentPartnerId,
		?int $categoryId,
		?int $dateFrom,
		?int $dateTo,
		string $type,
		string $sortBy,
		string $sortDir,
		?int $projectId,
		?bool $isSettled,
		?bool $isRecurring,
		?bool $isSubscription,
		?bool $isFixedCost,
		?bool $isChildRelated,
		?bool $isImportant,
		?bool $needsReview,
		?bool $isTaxRelevant,
		?bool $hasReminder,
		?bool $hasAttachment,
		?int $hashtagId,
		bool $isFuture,
		?array $projectShareBasisPoints = null,
		bool $includeLookups = false,
		?bool $isInsurance = null
	): array {
		if ($projectShareBasisPoints === null) {
			$projectShareBasisPoints = $this->projectShareBasisPointsFromProjects($this->fetchDashboardProjects($workspaceId));
		}

		[$limit, $offset] = $this->normalizePagination($limit, $offset);
		$aggregate = $this->fetchEntryAggregateData($workspaceId, $search, $paymentPartnerId, $categoryId, $dateFrom, $dateTo, $type, $sortBy, $sortDir, $projectId, $isSettled, $isRecurring, $isSubscription, $isFixedCost, $isChildRelated, $isImportant, $needsReview, $isTaxRelevant, $hasReminder, $hasAttachment, $hashtagId, $isFuture, $projectShareBasisPoints, $isInsurance);
		$entries = $this->fetchEntryRows($workspaceId, $limit, $offset, $search, $paymentPartnerId, $categoryId, $dateFrom, $dateTo, $type, $sortBy, $sortDir, $projectId, $isSettled, $isRecurring, $isSubscription, $isFixedCost, $isChildRelated, $isImportant, $needsReview, $isTaxRelevant, $hasReminder, $hasAttachment, $hashtagId, $isFuture, $projectShareBasisPoints, $isInsurance);

		$hasTransfers = $this->sharedAreaHasTransfers($workspaceId, $projectId, $isSettled, $isFuture);

		// Availability spans every matching payment, not just the current page.
		// Ignore these two filters themselves so they cannot hide one another.
		$availabilityQuery = $this->buildVisibleEntriesQuery($workspaceId, $isFuture);
		$this->applyFilters($availabilityQuery, $search, $paymentPartnerId, $categoryId, $dateFrom, $dateTo, $type, $projectId, $isSettled, $isRecurring, $isSubscription, $isFixedCost, $isChildRelated, $isImportant, $needsReview, $isTaxRelevant, null, null, $hashtagId, $isFuture, $isInsurance);
		$availabilityQuery->leftJoin('e', 'cobudget_entry_attachments', 'available_attachment', $availabilityQuery->expr()->eq('available_attachment.entry_id', 'e.id'));
		$availabilityQuery->selectAlias($availabilityQuery->createFunction('MAX(CASE WHEN e.reminder_date IS NOT NULL THEN 1 ELSE 0 END)'), 'has_reminders')
			->selectAlias($availabilityQuery->createFunction('MAX(CASE WHEN available_attachment.id IS NOT NULL THEN 1 ELSE 0 END)'), 'has_attachments');
		$availabilityResult = $availabilityQuery->executeQuery();
		$availability = $availabilityResult->fetch() ?: [];
		$availabilityResult->closeCursor();

		$payload = [
			'filterAvailability' => [
				'hasReminders' => (int)($availability['has_reminders'] ?? 0) > 0,
				'hasAttachments' => (int)($availability['has_attachments'] ?? 0) > 0,
				'hasTransfers' => $hasTransfers,
			],
			'entries' => $entries,
			'total' => $aggregate['count'],
			'limit' => $limit,
			'offset' => $offset,
			'dateGroups' => $this->buildDateGroupsFromAggregate($aggregate, $offset, count($entries), $sortBy),
			'_aggregate' => $aggregate,
		];

		if ($includeLookups) {
			$payload['lookups'] = [
				'hashtags' => $this->hashtagService->fetchVisibleHashtagsForUser($workspaceId, (string)$this->userId),
			];
		}

		return $payload;
	}

	private function sharedAreaHasTransfers(int $workspaceId, ?int $projectId, ?bool $isSettled, bool $isFuture): bool {
		if ($this->entryScope !== 'shared' || $this->excludeTransfersInQueries) {
			return false;
		}
		$qb = $this->buildVisibleEntriesQuery($workspaceId, $isFuture);
		$this->applyFilters($qb, '', null, null, null, null, 'transfer', $projectId, $isSettled, null, null, null, null, null, null, null, null, null, null, $isFuture, null);
		$qb->select('e.id')->setMaxResults(1);
		$result = $qb->executeQuery();
		$hasTransfers = $result->fetchOne() !== false;
		$result->closeCursor();
		return $hasTransfers;
	}

	/** @return array{0: int, 1: int} */
	private function normalizePagination(int $limit, int $offset): array {
		return [
			max(1, min(self::MAX_PAGE_SIZE, $limit)),
			max(0, min(self::MAX_PAGE_OFFSET, $offset)),
		];
	}

	private function fetchEntryAggregateData(
		int $workspaceId,
		string $search,
		?int $paymentPartnerId,
		?int $categoryId,
		?int $dateFrom,
		?int $dateTo,
		string $type,
		string $sortBy,
		string $sortDir,
		?int $projectId,
		?bool $isSettled,
		?bool $isRecurring,
		?bool $isSubscription,
		?bool $isFixedCost,
		?bool $isChildRelated,
		?bool $isImportant,
		?bool $needsReview,
		?bool $isTaxRelevant,
		?bool $hasReminder,
		?bool $hasAttachment,
		?int $hashtagId,
		bool $isFuture,
		array $projectShareBasisPoints,
		?bool $isInsurance = null,
		bool $countsOnly = false
	): array {
		$qb = $this->buildVisibleEntriesQuery($workspaceId, $isFuture);
		$this->applyFilters($qb, $search, $paymentPartnerId, $categoryId, $dateFrom, $dateTo, $type, $projectId, $isSettled, $isRecurring, $isSubscription, $isFixedCost, $isChildRelated, $isImportant, $needsReview, $isTaxRelevant, $hasReminder, $hasAttachment, $hashtagId, $isFuture, $isInsurance);
		if ($countsOnly) {
			return $this->fetchDashboardCounts($qb);
		}
		$qb->leftJoin('e', 'cobudget_entry_shares', 'personal_share', $qb->expr()->andX(
			$qb->expr()->eq('personal_share.entry_id', 'e.id'),
			$qb->expr()->eq('personal_share.user_id', $qb->createNamedParameter((string)$this->userId))
		));
		$qb->select(
			'e.id',
			'e.user_id',
			'e.entry_kind',
			'e.type',
			'e.amount',
			'e.amount_cents',
			'e.project_id',
			'e.split_mode',
			'e.split_user_id',
			'e.is_subscription',
			'e.is_fixed_cost',
			'e.is_child_related',
			'e.is_important',
			'e.needs_review',
			'e.is_tax_relevant',
			'e.is_insurance',
			'e.date',
			'e.recurrence_next_date',
			'personal_share.amount_cents AS snapshot_share_cents'
		);
		// Only attachment/tag joins can multiply rows; ordinary reads retain index ordering.
		if ($hasAttachment !== null || $hashtagId !== null) {
			$qb->groupBy('e.id');
			foreach ([
				'e.user_id',
				'e.entry_kind',
				'e.type',
				'e.amount',
				'e.amount_cents',
				'e.project_id',
				'e.split_mode',
				'e.split_user_id',
				'e.is_subscription',
				'e.is_fixed_cost',
				'e.is_child_related',
				'e.is_important',
				'e.needs_review',
				'e.is_tax_relevant',
				'e.is_insurance',
				'e.date',
				'e.recurrence_next_date',
				'personal_share.amount_cents',
				'c.name',
				'p.name',
				'e.description',
			] as $groupColumn) {
				$qb->addGroupBy($groupColumn);
			}
		}
		$this->applyEntryOrdering($qb, $sortBy, $sortDir, $isFuture);

		$aggregate = [
			'count' => 0,
			'metrics' => $this->zeroDashboardMetrics(),
			'metrics30Days' => $this->zeroDashboardMetrics(),
			'tagCounts' => $this->zeroDashboardTagCounts(),
			'monthlyMetrics' => [],
			'dateGroupSummaries' => [],
			'dateGroupLastIndexes' => [],
		];
		$future30DaysLimit = time() + 30 * 86400;
		$result = $qb->executeQuery();
		while ($entry = $result->fetch()) {
			if (($entry['snapshot_share_cents'] ?? null) === null) {
				unset($entry['snapshot_share_cents']);
			}
			$effectiveDate = $this->dateGroupTimestamp($entry, $isFuture);
			if ($isFuture && $effectiveDate > 0) {
				$entry['date'] = $effectiveDate;
			}

			$amountCents = $this->entryAggregateAmountCents($entry, $projectShareBasisPoints);
			$amount = $amountCents / 100;
			$index = $aggregate['count'];
			$aggregate['count']++;
			$this->accumulateDashboardMetrics($aggregate['metrics'], $entry, $amount);
			$this->accumulateDashboardTagCounts($aggregate['tagCounts'], $entry);

			if ($effectiveDate > 0) {
				$calendarDate = $this->calendarDate($effectiveDate);
				$monthKey = $calendarDate->format('Y-m');
				$aggregate['monthlyMetrics'][$monthKey] ??= $this->zeroDashboardMetrics();
				$this->accumulateDashboardMetrics($aggregate['monthlyMetrics'][$monthKey], $entry, $amount);
				if ($isFuture && $effectiveDate <= $future30DaysLimit) {
					$this->accumulateDashboardMetrics($aggregate['metrics30Days'], $entry, $amount);
				}

				foreach (['year-' . $calendarDate->format('Y'), 'month-' . $monthKey] as $key) {
					$aggregate['dateGroupSummaries'][$key] ??= [
						'income' => 0,
						'expense' => 0,
						'balance' => 0,
						'count' => 0,
					];
					$aggregate['dateGroupSummaries'][$key]['count']++;
					if (($entry['type'] ?? '') === 'income') {
						$aggregate['dateGroupSummaries'][$key]['income'] += $amountCents;
						$aggregate['dateGroupSummaries'][$key]['balance'] += $amountCents;
					} elseif (($entry['type'] ?? '') === 'expense') {
						$aggregate['dateGroupSummaries'][$key]['expense'] += $amountCents;
						$aggregate['dateGroupSummaries'][$key]['balance'] -= $amountCents;
					}
					$aggregate['dateGroupLastIndexes'][$key] = $index;
				}
			}
		}
		$result->closeCursor();

		return $aggregate;
	}

	/** Count navigation badges in SQL without transferring every matching payment. */
	private function fetchDashboardCounts($qb): array {
		$qb->selectAlias($qb->createFunction('COUNT(DISTINCT e.id)'), 'payment_count');
		$conditions = ['income' => "e.type = 'income'"];
		foreach ([
			'important' => 'is_important', 'review' => 'needs_review',
			'fixedCosts' => 'is_fixed_cost', 'childRelated' => 'is_child_related',
			'subscriptions' => 'is_subscription', 'taxRelevant' => 'is_tax_relevant',
			'insurance' => 'is_insurance',
		] as $key => $column) {
			$conditions[$key] = $qb->expr()->eq('e.' . $column, $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL));
		}
		foreach ($conditions as $key => $condition) {
			// DISTINCT preserves one count per payment even when filters join tags.
			$qb->selectAlias($qb->createFunction('COUNT(DISTINCT CASE WHEN ' . $condition . ' THEN e.id END)'), strtolower($key));
		}
		$result = $qb->executeQuery();
		try {
			$row = $result->fetch() ?: [];
			$counts = $this->zeroDashboardTagCounts();
			foreach ($conditions as $key => $_condition) $counts[$key] = (int)($row[strtolower($key)] ?? 0);
			return ['count' => (int)($row['payment_count'] ?? 0), 'tagCounts' => $counts];
		} finally {
			$result->closeCursor();
		}
	}

	private function buildDateGroupsFromAggregate(array $aggregate, int $offset, int $pageCount, string $sortBy): array {
		if ($sortBy !== 'date' || ($aggregate['count'] ?? 0) === 0) {
			return ['summaries' => [], 'visibleKeys' => []];
		}

		$pageEnd = $pageCount > 0 ? $offset + $pageCount - 1 : -1;
		$visibleKeys = [];
		foreach ($aggregate['dateGroupLastIndexes'] as $key => $lastIndex) {
			if ($lastIndex >= $offset && $lastIndex <= $pageEnd) {
				$visibleKeys[] = $key;
			}
		}

		$summaries = [];
		foreach ($aggregate['dateGroupSummaries'] as $key => $summary) {
			$summaries[$key] = [
				'income' => $this->centsToAmount((int)$summary['income']),
				'expense' => $this->centsToAmount((int)$summary['expense']),
				'balance' => $this->centsToAmount((int)$summary['balance']),
				'count' => (int)$summary['count'],
			];
		}

		return ['summaries' => $summaries, 'visibleKeys' => $visibleKeys];
	}

	private function accumulateDashboardMetrics(array &$summary, array $entry, float $amount): void {
		if (($entry['type'] ?? '') === 'income') {
			$summary['income'] += $amount;
			$summary['balance'] += $amount;
			$signedAmount = $amount;
		} elseif (($entry['type'] ?? '') === 'expense') {
			$summary['expense'] += $amount;
			$summary['balance'] -= $amount;
			$signedAmount = -$amount;
		} else {
			return;
		}

		if ($this->dbBool($entry['is_important'] ?? false)) {
			$summary['important'] += $signedAmount;
		}
		if ($this->dbBool($entry['needs_review'] ?? false)) {
			$summary['review'] += $signedAmount;
		}
		if ($this->dbBool($entry['is_child_related'] ?? false)) {
			$summary['childRelated'] += $signedAmount;
		}
		if ($this->dbBool($entry['is_tax_relevant'] ?? false)) {
			$summary['taxRelevant'] += $signedAmount;
		}
		if ($this->dbBool($entry['is_insurance'] ?? false)) {
			$summary['insurance'] += $signedAmount;
		}
		if (($entry['type'] ?? '') === 'expense' && $this->dbBool($entry['is_subscription'] ?? false)) {
			$summary['subscriptions'] += $amount;
		}
		if (($entry['type'] ?? '') === 'expense' && $this->dbBool($entry['is_fixed_cost'] ?? false)) {
			$summary['fixedCosts'] += $amount;
		}
	}

	private function accumulateDashboardTagCounts(array &$counts, array $entry): void {
		if (($entry['type'] ?? '') === 'income') {
			$counts['income']++;
		}
		foreach ([
			'is_important' => 'important',
			'needs_review' => 'review',
			'is_fixed_cost' => 'fixedCosts',
			'is_child_related' => 'childRelated',
			'is_subscription' => 'subscriptions',
			'is_tax_relevant' => 'taxRelevant',
			'is_insurance' => 'insurance',
		] as $column => $key) {
			if ($this->dbBool($entry[$column] ?? false)) {
				$counts[$key]++;
			}
		}
	}

	private function buildDashboardMetricsFromAggregates(array $main, array $currentYear, array $future): array {
		$currentMonthMetrics = $main['monthlyMetrics'][$this->calendarDate()->format('Y-m')] ?? $this->zeroDashboardMetrics();

		return [
			'total' => $main['metrics'],
			'average' => $this->calculateAverageDashboardMetricsFromAggregate($main),
			'currentMonth' => $currentMonthMetrics,
			'currentYear' => $currentYear['metrics'],
			'future' => $future['metrics'],
			'future30Days' => $future['metrics30Days'],
		];
	}

	private function calculateAverageDashboardMetricsFromAggregate(array $aggregate): array {
		$monthlyMetrics = $aggregate['monthlyMetrics'] ?? [];
		if ($monthlyMetrics === []) {
			return $this->zeroDashboardMetrics();
		}
		ksort($monthlyMetrics);
		if (count($monthlyMetrics) === 1) {
			return reset($monthlyMetrics);
		}

		$currentMonth = $this->calendarDate()->format('Y-m');
		$selected = $monthlyMetrics;
		if ((string)array_key_last($monthlyMetrics) >= $currentMonth) {
			$past = array_filter($monthlyMetrics, static fn(array $metrics, string $month): bool => $month < $currentMonth, ARRAY_FILTER_USE_BOTH);
			if ($past !== []) {
				$selected = $past;
			}
		}

		$keys = array_keys($selected);
		$first = new \DateTimeImmutable($keys[0] . '-01 00:00:00', $this->calendarDate()->getTimezone());
		$last = new \DateTimeImmutable($keys[count($keys) - 1] . '-01 00:00:00', $first->getTimezone());
		$summary = $this->zeroDashboardMetrics();
		foreach ($selected as $metrics) {
			foreach ($summary as $key => $_value) {
				$summary[$key] += (float)($metrics[$key] ?? 0);
			}
		}

		$monthCount = $this->monthSpanInclusive($first->getTimestamp(), $last->getTimestamp());
		if ($this->paymentCalendarRanges !== []) {
			$monthCount = 0;
			foreach ($this->paymentCalendarRanges as [$start, $end]) {
				$from = max($start, $first);
				$to = min($end, $last->modify('+1 month'));
				if ($from < $to) {
					$monthCount += $this->monthSpanInclusive($from->getTimestamp(), $to->modify('-1 second')->getTimestamp());
				}
			}
		}
		return $this->divideDashboardMetrics($summary, $monthCount);
	}

	private function dashboardTagCountsFromAggregates(array $main, array $future): array {
		$counts = $main['tagCounts'] ?? $this->zeroDashboardTagCounts();
		$counts['future'] = (int)($future['count'] ?? 0);

		return $counts;
	}

	private function dateGroupTimestamp(array $entry, bool $isFuture): int {
		if ($isFuture && !empty($entry['recurrence_next_date']) && (int)($entry['date'] ?? 0) <= time()) {
			return (int)$entry['recurrence_next_date'];
		}

		return (int)($entry['date'] ?? 0);
	}

	/** @return list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}> */
	private function paymentCalendarRanges(string $years, string $months): array {
		if ($years === '') return [];
		$years = array_slice(array_values(array_filter($this->parseAnnualIdList($years, false), static fn(int $year): bool => $year >= 1970 && $year <= 9999)), 0, 50);
		$months = $months === '' ? range(1, 12) : array_filter($this->parseAnnualIdList($months, false), static fn(int $month): bool => $month <= 12);
		sort($years);
		sort($months);
		$ranges = [];
		$calendar = $this->calendarDate()->setTime(0, 0);
		foreach ($years as $year) {
			foreach ($months as $month) {
				$start = $calendar->setDate($year, $month, 1);
				$end = $start->modify('+1 month')->setTime(0, 0);
				$last = count($ranges) - 1;
				if ($last >= 0 && $ranges[$last][1] == $start) {
					$ranges[$last][1] = $end;
				} else {
					$ranges[] = [$start, $end];
				}
			}
		}
		return $ranges;
	}

	private function calendarDate(?int $timestamp = null): \DateTimeImmutable {
		if ($this->calendarTimezone === null) {
			$timezone = trim((string)$this->request->getHeader('X-CoBudget-Timezone'));
			if ($timezone === '' || !in_array($timezone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
				$timezone = date_default_timezone_get();
			}
			$this->calendarTimezone = new \DateTimeZone($timezone);
		}

		return (new \DateTimeImmutable('@' . ($timestamp ?? time())))->setTimezone($this->calendarTimezone);
	}

	private function fetchEntryRows(
		int $workspaceId,
		int $limit,
		int $offset,
		string $search,
		?int $paymentPartnerId,
		?int $categoryId,
		?int $dateFrom,
		?int $dateTo,
		string $type,
		string $sortBy,
		string $sortDir,
		?int $projectId,
		?bool $isSettled,
		?bool $isRecurring,
		?bool $isSubscription,
		?bool $isFixedCost,
		?bool $isChildRelated,
		?bool $isImportant,
		?bool $needsReview,
		?bool $isTaxRelevant,
		?bool $hasReminder,
		?bool $hasAttachment,
		?int $hashtagId,
		bool $isFuture,
		array $projectShareBasisPoints,
		?bool $isInsurance = null
	): array {
		$qb = $this->buildVisibleEntriesQuery($workspaceId, $isFuture);
		$qb->leftJoin('e', 'cobudget_entries', 'source_e', $qb->expr()->eq('e.source_entry_id', 'source_e.id'))
			->leftJoin('e', 'cobudget_projects', 'pr', $qb->expr()->eq('e.project_id', 'pr.id'));
		$qb->select('e.*', 'c.name AS category_name', 'c.icon AS category_icon', 'p.name AS paymentPartner', 'pr.name AS project_name', 'pr.owner_id AS project_owner_id', 'source_e.user_id AS source_user_id', 'source_e.created_by AS source_created_by', 'source_e.is_settled AS source_is_settled', 'source_e.amount_cents AS source_amount_cents');
		$this->applyFilters($qb, $search, $paymentPartnerId, $categoryId, $dateFrom, $dateTo, $type, $projectId, $isSettled, $isRecurring, $isSubscription, $isFixedCost, $isChildRelated, $isImportant, $needsReview, $isTaxRelevant, $hasReminder, $hasAttachment, $hashtagId, $isFuture, $isInsurance);
		// PostgreSQL needs each selected table's primary key when deduplicating joined rows.
		$qb->groupBy('e.id')
			->addGroupBy('c.id')
			->addGroupBy('p.id')
			->addGroupBy('pr.id')
			->addGroupBy('source_e.id');
		$this->applyEntryOrdering($qb, $sortBy, $sortDir, $isFuture);
		$qb->setMaxResults($limit);
		$qb->setFirstResult($offset);

		$result = $qb->executeQuery();
		$entries = $result->fetchAll();
		$result->closeCursor();
		$entries = $this->entryShareService->attachPersonalShares($entries, (string)$this->userId);
		$entries = array_map(function(array $entry) use ($projectShareBasisPoints): array {
			$entry = $this->normalizeEntryRow($entry);
			$personalAmountCents = $this->entryPersonalAmountCents($entry, $projectShareBasisPoints);
			$entry['personal_amount_cents'] = $personalAmountCents;
			$entry['personal_amount'] = $personalAmountCents / 100;
			$entry['editable_entry_id'] = !empty($entry['is_locked']) && !empty($entry['source_entry_id'])
				? (int)$entry['source_entry_id']
				: (int)$entry['id'];
			$entry['can_delete'] = $this->canDeleteVisibleEntry($entry);

			return $entry;
		}, $entries);
		$entries = $this->attachEntryHistoryFlags($entries, $workspaceId);
		$entries = $this->attachEntryAttachmentDetails($entries, $workspaceId);
		$entries = $this->hashtagService->attachHashtagsToEntries($entries);

		if ($isFuture) {
			foreach ($entries as &$entry) {
				$entry['original_date'] = $entry['date'];
				$entry['date'] = $this->dateGroupTimestamp($entry, true);
			}
		}

		return $entries;
	}

	private function buildEntriesCsv(array $entries, array $projectShareBasisPoints): string {
		$handle = fopen('php://temp', 'r+');
		if ($handle === false) {
			throw new \RuntimeException('CSV export could not be created.');
		}

		fwrite($handle, "\xEF\xBB\xBF");
		$headers = [
			'ID',
			'Date',
			'Type',
			'Type key',
			'Amount',
			'Amount cents',
			'Personal share',
			'Personal share cents',
			'Currency',
			'Purpose or description',
			'Category ID',
			'Category',
			'Payment partner ID',
			'Payment partner',
			'Area ID',
			'Area',
			'Paid/received by ID',
			'Paid/received by',
			'Split',
			'Labels',
			'Hashtags',
			'Important',
			'Review',
			'Fixed costs',
			'Children',
			'Subscription',
			'Tax-relevant',
			'Insurance',
			'Settled',
			'Settlement ID',
			'Recurring',
			'Repeat every',
			'Recurrence unit',
			'Next recurrence',
			'Recurrence until',
			'Reminder',
			'Reminder text',
			'Planned',
			'Receipts',
			'Receipt names',
			'Receipt paths',
		];
		fputcsv($handle, array_map(fn(string $header): string => $this->l10n->t($header), $headers), ';', '"', '');

		foreach ($entries as $entry) {
			$type = (string)($entry['type'] ?? '');
			$signedAmountCents = $this->signedExportCents($this->amountCentsFromRow($entry) ?? 0, $type);
			$personalAmountCents = $type === 'transfer'
				? 0
				: $this->signedExportCents($this->entryPersonalAmountCents($entry, $projectShareBasisPoints), $type);
			fputcsv($handle, [
				(string)(int)($entry['id'] ?? 0),
				$this->exportDate($entry['date'] ?? null),
				$this->exportText($this->exportTypeLabel($type)),
				$this->exportText($type),
				$this->exportAmountFromCents($signedAmountCents),
				(string)$signedAmountCents,
				$this->exportAmountFromCents($personalAmountCents),
				(string)$personalAmountCents,
				$this->exportText($entry['currency'] ?? ''),
				$this->exportText($entry['description'] ?? ''),
				$this->exportNullableId($entry['category_id'] ?? null),
				$this->exportText($entry['category_name'] ?? ''),
				$this->exportNullableId($entry['payment_partner_id'] ?? null),
				$this->exportText($entry['paymentPartner'] ?? ''),
				$this->exportNullableId($entry['project_id'] ?? null),
				$this->exportText($entry['project_name'] ?? ''),
				$this->exportText($entry['user_id'] ?? ''),
				$this->exportText($entry['user_display_name'] ?? $entry['user_id'] ?? ''),
				$this->exportText($type === 'transfer'
					? $this->l10n->t('Internal payment to %s', [$entry['split_user_display_name'] ?? $entry['split_user_id'] ?? ''])
					: $this->exportSplitMode((string)($entry['split_mode'] ?? ''))),
				$this->exportText(implode(', ', $this->exportTagLabels($entry))),
				$this->exportText(implode(', ', $this->exportHashtagLabels($entry))),
				$this->exportBool($entry['is_important'] ?? false),
				$this->exportBool($entry['needs_review'] ?? false),
				$this->exportBool($entry['is_fixed_cost'] ?? false),
				$this->exportBool($entry['is_child_related'] ?? false),
				$this->exportBool($entry['is_subscription'] ?? false),
				$this->exportBool($entry['is_tax_relevant'] ?? false),
				$this->exportBool($entry['is_insurance'] ?? false),
				$this->exportBool($entry['is_settled'] ?? false),
				$this->exportNullableId($entry['settlement_id'] ?? null),
				$this->exportBool(!empty($entry['recurrence_interval']) || !empty($entry['recurrence_next_date'])),
				$this->exportNullableNumber($entry['recurrence_interval'] ?? null),
				$this->exportText($entry['recurrence_unit'] ?? ''),
				$this->exportDateTime($entry['recurrence_next_date'] ?? null),
				$this->exportDate($entry['recurrence_end_date'] ?? null),
				$this->exportDateTime($entry['reminder_date'] ?? null),
				$this->exportText($entry['reminder_text'] ?? ''),
				$this->exportBool($this->isPlannedEntry($entry)),
				(string)(int)($entry['attachments_count'] ?? 0),
				$this->exportText(implode(', ', $entry['attachment_names'] ?? [])),
				$this->exportText(implode(', ', $entry['attachment_paths'] ?? [])),
			], ';', '"', '');
		}

		rewind($handle);
		$csv = stream_get_contents($handle);
		fclose($handle);

		return $csv === false ? '' : $csv;
	}

	private function signedExportCents(int $amountCents, string $type): int {
		if ($type === 'expense') {
			return -abs($amountCents);
		}

		return abs($amountCents);
	}

	private function exportAmountFromCents(int $amountCents): string {
		return number_format($amountCents / 100, 2, '.', '');
	}

	private function exportText(mixed $value): string {
		return CsvCellSanitizer::sanitize((string)$value);
	}

	private function exportBool($value): string {
		return $this->dbBool($value) ? $this->l10n->t('Yes') : $this->l10n->t('No');
	}

	private function exportDate($timestamp): string {
		$timestamp = (int)($timestamp ?? 0);
		return $timestamp > 0 ? date('Y-m-d', $timestamp) : '';
	}

	private function exportDateTime($timestamp): string {
		$timestamp = (int)($timestamp ?? 0);
		return $timestamp > 0 ? date('Y-m-d H:i', $timestamp) : '';
	}

	private function exportNullableId($value): string {
		$id = (int)($value ?? 0);
		return $id > 0 ? (string)$id : '';
	}

	private function exportNullableNumber($value): string {
		if ($value === null || $value === '') {
			return '';
		}

		return (string)(int)$value;
	}

	private function exportTypeLabel(string $type): string {
		return match ($type) {
			'income' => $this->l10n->t('Income'),
			'transfer' => $this->l10n->t('Internal payment'),
			default => $this->l10n->t('Expense'),
		};
	}

	private function exportSplitMode(string $splitMode): string {
		return $this->normalizeSplitMode($splitMode) === 'single_user'
			? $this->l10n->t('Assigned fully to the selected user')
			: $this->l10n->t('By area split');
	}

	private function exportTagLabels(array $entry): array {
		$tags = [];
		if ($this->dbBool($entry['is_important'] ?? false)) {
			$tags[] = $this->l10n->t('Important');
		}
		if ($this->dbBool($entry['needs_review'] ?? false)) {
			$tags[] = $this->l10n->t('Review');
		}
		if ($this->dbBool($entry['is_fixed_cost'] ?? false)) {
			$tags[] = $this->l10n->t('Fixed costs');
		}
		if ($this->dbBool($entry['is_child_related'] ?? false)) {
			$tags[] = $this->l10n->t('Children');
		}
		if ($this->dbBool($entry['is_subscription'] ?? false)) {
			$tags[] = $this->l10n->t('Subscription');
		}
		if ($this->dbBool($entry['is_tax_relevant'] ?? false)) {
			$tags[] = $this->l10n->t('Tax-relevant');
		}
		if ($this->dbBool($entry['is_insurance'] ?? false)) {
			$tags[] = $this->l10n->t('Insurance');
		}

		return $tags;
	}

	private function exportHashtagLabels(array $entry): array {
		$hashtags = [];
		foreach (($entry['hashtags'] ?? []) as $hashtag) {
			if (!is_array($hashtag)) {
				continue;
			}
			$name = trim((string)($hashtag['displayName'] ?? $hashtag['name'] ?? ''));
			if ($name !== '') {
				$hashtags[] = '#' . $name;
			}
		}

		return $hashtags;
	}

	private function isPlannedEntry(array $entry): bool {
		$date = (int)($entry['date'] ?? 0);
		$recurrenceDate = (int)($entry['recurrence_next_date'] ?? 0);
		$now = time();

		return ($date > $now) || ($recurrenceDate > $now);
	}

	private function attachEntryAttachmentDetails(array $entries, int $workspaceId): array {
		if ($entries === []) {
			return $entries;
		}

		$ids = array_values(array_filter(array_map(static fn(array $entry): int => (int)($entry['id'] ?? 0), $entries)));
		if ($ids === []) {
			return $entries;
		}

		$details = [];
		foreach (array_chunk($ids, self::EXPORT_ATTACHMENT_CHUNK_SIZE) as $idChunk) {
			$qb = $this->db->getQueryBuilder();
			$idFilter = $qb->expr()->orX();
			foreach ($idChunk as $entryId) {
				$idFilter->add($qb->expr()->eq('entry_id', $qb->createNamedParameter($entryId, \PDO::PARAM_INT)));
			}
			$qb->select('entry_id', 'file_name', 'file_path')
				->from('cobudget_entry_attachments')
				->where($idFilter)
				->orderBy('entry_id', 'ASC')
				->addOrderBy('created_at', 'ASC')
				->addOrderBy('id', 'ASC');
			$result = $qb->executeQuery();
			$rows = $result->fetchAll();
			$result->closeCursor();

			foreach ($rows as $row) {
				$entryId = (int)$row['entry_id'];
				if (!isset($details[$entryId])) {
					$details[$entryId] = [
						'count' => 0,
						'names' => [],
						'paths' => [],
					];
				}
				$details[$entryId]['count']++;
				$details[$entryId]['names'][] = (string)($row['file_name'] ?? '');
				$details[$entryId]['paths'][] = (string)($row['file_path'] ?? '');
			}
		}

		return array_map(static function(array $entry) use ($details): array {
			$entryId = (int)($entry['id'] ?? 0);
			$attachmentDetails = $details[$entryId] ?? [
				'count' => 0,
				'names' => [],
				'paths' => [],
			];
			$entry['attachments_count'] = $attachmentDetails['count'];
			$entry['attachment_names'] = $attachmentDetails['names'];
			$entry['attachment_paths'] = $attachmentDetails['paths'];
			return $entry;
		}, $entries);
	}

	private function attachEntryHistoryFlags(array $entries, int $workspaceId): array {
		if ($entries === []) {
			return $entries;
		}

		$ids = array_values(array_filter(array_map(static fn(array $entry): int => (int)($entry['id'] ?? 0), $entries)));
		if ($ids === []) {
			return $entries;
		}

		$counts = [];
		foreach (array_chunk($ids, self::ENTRY_HISTORY_CHUNK_SIZE) as $idChunk) {
			$qb = $this->db->getQueryBuilder();
			$idFilter = $qb->expr()->orX();
			foreach ($idChunk as $entryId) {
				$idFilter->add($qb->expr()->eq('entry_id', $qb->createNamedParameter($entryId, \PDO::PARAM_INT)));
			}

			$qb->select('entry_id')
				->selectAlias($qb->createFunction('COUNT(*)'), 'history_count')
				->from('cobudget_entry_history')
				->where($idFilter)
				->andWhere($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)))
				->groupBy('entry_id');
			$result = $qb->executeQuery();
			$rows = $result->fetchAll();
			$result->closeCursor();

			foreach ($rows as $row) {
				$counts[(int)$row['entry_id']] = (int)$row['history_count'];
			}
		}

		return array_map(static function(array $entry) use ($counts): array {
			$entryId = (int)($entry['id'] ?? 0);
			$count = $counts[$entryId] ?? 0;
			$entry['has_history'] = $count > 0;
			$entry['history_count'] = $count;
			return $entry;
		}, $entries);
	}

	private function buildVisibleEntriesQuery(int $workspaceId, bool $includeSharedFutureSources = false) {
		$this->reportLookupWorkspaceId = $workspaceId;
		$qb = $this->db->getQueryBuilder();
		$qb->from('cobudget_entries', 'e')
			->leftJoin('e', 'cobudget_categories', 'c', $qb->expr()->eq('e.category_id', 'c.id'))
			->leftJoin('e', 'cobudget_payment_partners', 'p', $qb->expr()->eq('e.payment_partner_id', 'p.id'));

		if ($this->reportAreaTotals !== null) {
			$personal = $qb->expr()->andX(
				$qb->expr()->eq('e.entry_kind', $qb->createNamedParameter('personal')),
				$qb->expr()->eq('e.user_id', $qb->createNamedParameter((string)$this->userId)),
				$qb->expr()->eq('e.workspace_id', $qb->createNamedParameter($workspaceId, IQueryBuilder::PARAM_INT))
			);
			if ($this->reportAreaTotals !== []) $personal->add($qb->expr()->orX($qb->expr()->isNull('e.project_id'), $qb->expr()->notIn('e.project_id', $qb->createNamedParameter($this->reportAreaTotals, IQueryBuilder::PARAM_INT_ARRAY))));
			if ($this->reportAreaTotals === []) $qb->where($personal);
			else {
				$qb->leftJoin('e', 'cobudget_projects', 'visible_report_area', $qb->expr()->eq('visible_report_area.id', 'e.project_id'));
				$shared = $qb->expr()->andX(
					$qb->expr()->eq('e.entry_kind', $qb->createNamedParameter('shared')),
					$qb->expr()->in('e.project_id', $qb->createNamedParameter($this->reportAreaTotals, IQueryBuilder::PARAM_INT_ARRAY)),
					$qb->expr()->eq('e.workspace_id', 'visible_report_area.workspace_id')
				);
				$qb->where($qb->expr()->orX($personal, $shared));
			}
		} elseif ($this->entryScope === 'shared') {
			$qb->innerJoin('e', 'cobudget_members', 'm', $qb->expr()->andX(
				$qb->expr()->eq('e.project_id', 'm.project_id'),
				$qb->expr()->eq('m.user_id', $qb->createNamedParameter((string)$this->userId))
			))
				->where($qb->expr()->eq('e.entry_kind', $qb->createNamedParameter('shared')))
				->andWhere($qb->expr()->eq('e.workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)));
		} elseif ($includeSharedFutureSources) {
			$qb->leftJoin('e', 'cobudget_members', 'm', $qb->expr()->andX(
				$qb->expr()->eq('e.project_id', 'm.project_id'),
				$qb->expr()->eq('m.user_id', $qb->createNamedParameter((string)$this->userId))
			))
				->leftJoin('e', 'cobudget_entry_shares', 'future_visibility_share', $qb->expr()->andX(
					$qb->expr()->eq('future_visibility_share.entry_id', 'e.id'),
					$qb->expr()->eq('future_visibility_share.user_id', $qb->createNamedParameter((string)$this->userId))
				))
				->where($qb->expr()->orX(
					$qb->expr()->andX(
						$qb->expr()->eq('e.entry_kind', $qb->createNamedParameter('personal')),
						$qb->expr()->isNull('e.source_entry_id'),
						$qb->expr()->eq('e.user_id', $qb->createNamedParameter((string)$this->userId)),
						$qb->expr()->eq('e.workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT))
					),
					$qb->expr()->andX(
						$qb->expr()->eq('e.entry_kind', $qb->createNamedParameter('shared')),
						$qb->expr()->isNotNull('m.user_id'),
						$qb->expr()->eq('m.personal_workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)),
						$qb->expr()->gt('future_visibility_share.amount_cents', $qb->createNamedParameter(0, \PDO::PARAM_INT))
					)
				));
		} else {
			$qb->where($qb->expr()->eq('e.entry_kind', $qb->createNamedParameter('personal')))
				->andWhere($qb->expr()->eq('e.user_id', $qb->createNamedParameter((string)$this->userId)))
				->andWhere($qb->expr()->eq('e.workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)));
		}

		if ($this->reportWithoutArea) $qb->andWhere($qb->expr()->isNull('e.project_id'));
		$this->applyAnnualIdChoice($qb, $this->reportProjectIds, 'e.project_id', 'e.project_id');
		if ($this->excludeTransfersInQueries || $this->reportAreaTotals !== null || $this->entryScope !== 'shared') {
			$qb->andWhere($qb->expr()->neq('e.type', $qb->createNamedParameter('transfer')));
		}
		return $qb;
	}

	private function normalizeEntryScope(string $entryScope, ?int $projectId): string {
		$entryScope = strtolower(trim($entryScope));
		if ($entryScope === 'shared' && $projectId !== null && $projectId > 0) {
			if ($this->projectUsesSharedEntries($projectId) || ($this->exportSettledSharedProject && $this->projectVisibleForCurrentUser($projectId) !== null)) {
				return 'shared';
			}
		}

		return 'personal';
	}

	private function settlementBelongsToProject(int $settlementId, int $projectId, int $workspaceId): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from('cobudget_settlements')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($settlementId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)))
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$exists = $result->fetchOne() !== false;
		$result->closeCursor();

		return $exists;
	}

	private function plannedDateExpression($qb) {
		$now = $qb->createNamedParameter(time(), \PDO::PARAM_INT);
		return $qb->createFunction('CASE WHEN e.date > ' . $now . ' THEN e.date ELSE COALESCE(e.recurrence_next_date, e.date) END');
	}

	private function applyEntryOrdering($qb, string $sortBy, string $sortDir, bool $isFuture): void {
		if (in_array($sortBy, ['date', 'amount', 'paymentPartner', 'description', 'category_name'], true)) {
			$dir = strtolower($sortDir) === 'asc' ? 'ASC' : 'DESC';
			if ($sortBy === 'category_name') {
				$qb->orderBy('c.name', $dir);
			} elseif ($sortBy === 'paymentPartner') {
				$qb->orderBy('p.name', $dir);
			} elseif ($sortBy === 'amount') {
				$qb->orderBy('e.amount_cents', $dir);
			} elseif ($sortBy === 'date' && $isFuture) {
				$qb->orderBy($this->plannedDateExpression($qb), $dir);
			} else {
				$qb->orderBy('e.' . $sortBy, $dir);
			}
		} elseif ($isFuture) {
			$qb->orderBy($this->plannedDateExpression($qb), 'ASC');
		} else {
			$qb->orderBy('e.date', 'DESC');
		}

		$qb->addOrderBy('e.id', 'DESC');
	}

	private function fetchDashboardCategories(int $workspaceId): array {
		$hiddenJson = $this->config->getUserValue($this->userId, 'cobudget', 'hidden_categories', '[]');
		$hiddenIds = json_decode($hiddenJson, true);
		$hiddenIds = is_array($hiddenIds) ? array_map('intval', $hiddenIds) : [];

		$qb = $this->db->getQueryBuilder();
		$globalScope = $qb->expr()->andX(
			$qb->expr()->eq('is_global', $qb->createNamedParameter(true, \PDO::PARAM_BOOL)),
			$qb->expr()->eq('is_hidden', $qb->createNamedParameter(false, \PDO::PARAM_BOOL))
		);
		$qb->select('*')
			->from('cobudget_categories')
			->where(
				$qb->expr()->orX(
					$globalScope,
					$qb->expr()->andX(
						$qb->expr()->eq('user_id', $qb->createNamedParameter($this->userId)),
						$qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)),
						$qb->expr()->isNull('project_id')
					)
				)
			);

		$result = $qb->executeQuery();
		$categories = $result->fetchAll();
		$result->closeCursor();

		$categories = array_values(array_filter($categories, static function(array $category) use ($hiddenIds): bool {
			return !in_array((int)$category['id'], $hiddenIds, true);
		}));

		return $this->addRecentUsageCounts($categories, 'category_id', $workspaceId);
	}

	private function fetchDashboardPaymentPartners(int $workspaceId): array {
		$hiddenJson = $this->config->getUserValue($this->userId, 'cobudget', 'hidden_payment_partners', '[]');
		$hiddenIds = json_decode($hiddenJson, true);
		$hiddenIds = is_array($hiddenIds) ? array_map('intval', $hiddenIds) : [];

		$qb = $this->db->getQueryBuilder();
		$globalScope = $qb->expr()->andX(
			$qb->expr()->eq('is_global', $qb->createNamedParameter(true, \PDO::PARAM_BOOL)),
			$qb->expr()->eq('is_hidden', $qb->createNamedParameter(false, \PDO::PARAM_BOOL))
		);
		$qb->select('*')
			->from('cobudget_payment_partners')
			->where(
				$qb->expr()->orX(
					$globalScope,
					$qb->expr()->andX(
						$qb->expr()->eq('user_id', $qb->createNamedParameter($this->userId)),
						$qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)),
						$qb->expr()->isNull('project_id')
					)
				)
			);

		$result = $qb->executeQuery();
		$paymentPartners = $result->fetchAll();
		$result->closeCursor();

		$paymentPartners = array_values(array_filter($paymentPartners, static function(array $paymentPartner) use ($hiddenIds): bool {
			return !in_array((int)$paymentPartner['id'], $hiddenIds, true);
		}));

		$paymentPartners = $this->attachPaymentPartnerHierarchy($paymentPartners);
		return $this->addRecentUsageCounts($paymentPartners, 'payment_partner_id', $workspaceId);
	}

	private function fetchDashboardProjects(int $workspaceId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('p.*')
			->from('cobudget_projects', 'p')
			->innerJoin('p', 'cobudget_members', 'm', $qb->expr()->eq('p.id', 'm.project_id'))
			->where($qb->expr()->eq('m.user_id', $qb->createNamedParameter($this->userId)));

		$result = $qb->executeQuery();
		$projects = $result->fetchAll();
		$result->closeCursor();

		if ($projects === []) {
			return [];
		}

		$projectIds = array_values(array_unique(array_map(static function(array $project): int {
			return (int)$project['id'];
		}, $projects)));
		$membersByProject = $this->fetchProjectMembersByProjectIds($projectIds);
		$entriesByProject = $this->fetchOpenSharedEntriesByProjectIds($projectIds);

		foreach ($projects as &$project) {
			$projectId = (int)$project['id'];
			$memberRows = $membersByProject[$projectId] ?? [];
			$shares = $this->memberShareBasisPoints($memberRows);
			$project['member_count'] = count($memberRows);
			$project['my_share_basis_points'] = $shares[(string)$this->userId] ?? 10000;
			$project['personal_balance'] = 0.0;

			$personalBalanceCents = 0;
			foreach ($entriesByProject[$projectId] ?? [] as $entry) {
				$amountCents = $this->amountCentsFromRow($entry) ?? 0;
				$personalShareCents = array_key_exists('snapshot_share_cents', $entry)
					? max(0, (int)$entry['snapshot_share_cents'])
					: $this->entryShareCentsForUser($entry, (string)$this->userId, $amountCents, $shares);
				$isEntryUser = ($entry['user_id'] ?? null) === $this->userId;
				if (($entry['type'] ?? '') === 'transfer') {
					$isRecipient = $this->entrySplitTargetUserId($entry) === (string)$this->userId;
					$personalBalanceCents += ($isEntryUser ? $amountCents : 0) - ($isRecipient ? $amountCents : 0);
				} else {
					$personalBalanceCents += ($entry['type'] ?? '') === 'income'
						? $personalShareCents - ($isEntryUser ? $amountCents : 0)
						: ($isEntryUser ? $amountCents : 0) - $personalShareCents;
				}
			}

			$project['personal_balance'] = round($personalBalanceCents / 100, 2);
		}
		unset($project);

		return $projects;
	}

	private function fetchProjectMembersByProjectIds(array $projectIds): array {
		if ($projectIds === []) {
			return [];
		}

		$membersByProject = [];
		foreach (array_chunk($projectIds, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('project_id', 'user_id', 'share_basis_points')
				->from('cobudget_members')
				->where($qb->expr()->in('project_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->orderBy('id', 'ASC');

			$result = $qb->executeQuery();
			while ($row = $result->fetch()) {
				$membersByProject[(int)$row['project_id']][] = $row;
			}
			$result->closeCursor();
		}

		return $membersByProject;
	}

	private function fetchOpenSharedEntriesByProjectIds(array $projectIds): array {
		if ($projectIds === []) {
			return [];
		}

		$entriesByProject = [];
		foreach (array_chunk($projectIds, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('id', 'project_id', 'user_id', 'entry_kind', 'amount', 'amount_cents', 'type', 'split_mode', 'split_user_id')
				->from('cobudget_entries')
				->where($qb->expr()->in('project_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->andWhere($qb->expr()->eq('entry_kind', $qb->createNamedParameter('shared')))
				->andWhere($qb->expr()->eq('is_settled', $qb->createNamedParameter(false, \PDO::PARAM_BOOL)));

			$result = $qb->executeQuery();
			$rows = $result->fetchAll();
			$result->closeCursor();
			$rows = $this->entryShareService->attachPersonalShares($rows, (string)$this->userId);
			foreach ($rows as $row) {
				$entriesByProject[(int)$row['project_id']][] = $row;
			}
		}

		return $entriesByProject;
	}

	private function projectShareBasisPointsFromProjects(array $projects): array {
		$shares = [];
		foreach ($projects as $project) {
			if (!isset($project['id'])) {
				continue;
			}

			$shares[(int)$project['id']] = max(0, (int)($project['my_share_basis_points'] ?? 10000));
		}

		return $shares;
	}

	private function fetchCurrentUserProjectShareBasisPoints(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('project_id', 'share_basis_points')
			->from('cobudget_members')
			->where($qb->expr()->eq('user_id', $qb->createNamedParameter((string)$this->userId)));
		$result = $qb->executeQuery();
		$shares = [];
		while ($row = $result->fetch()) {
			$shares[(int)$row['project_id']] = max(0, (int)($row['share_basis_points'] ?? 10000));
		}
		$result->closeCursor();

		return $shares;
	}

	private function zeroDashboardMetrics(): array {
		return [
			'income' => 0.0,
			'expense' => 0.0,
			'balance' => 0.0,
			'important' => 0.0,
			'review' => 0.0,
			'subscriptions' => 0.0,
			'fixedCosts' => 0.0,
			'childRelated' => 0.0,
			'taxRelevant' => 0.0,
			'insurance' => 0.0,
		];
	}

	private function zeroDashboardTagCounts(): array {
		return [
			'income' => 0,
			'future' => 0,
			'important' => 0,
			'review' => 0,
			'fixedCosts' => 0,
			'childRelated' => 0,
			'subscriptions' => 0,
			'taxRelevant' => 0,
			'insurance' => 0,
		];
	}

	private function entryPersonalAmount(array $entry, array $projectShareBasisPoints): float {
		return $this->entryPersonalAmountCents($entry, $projectShareBasisPoints) / 100;
	}

	private function entryAggregateAmountCents(array $entry, array $projectShareBasisPoints): int {
		if ($this->entryScope === 'shared') {
			return max(0, $this->amountCentsFromRow($entry) ?? 0);
		}

		return $this->entryPersonalAmountCents($entry, $projectShareBasisPoints);
	}

	private function entryPersonalAmountCents(array $entry, array $projectShareBasisPoints): int {
		if (($entry['type'] ?? '') === 'transfer') {
			return 0;
		}
		$amountCents = $this->amountCentsFromRow($entry) ?? 0;
		if ((string)($entry['entry_kind'] ?? 'personal') === 'personal') {
			return $amountCents;
		}
		$projectId = empty($entry['project_id']) ? null : (int)$entry['project_id'];
		if ($projectId === null) {
			return $amountCents;
		}
		if (array_key_exists('snapshot_share_cents', $entry)) {
			return max(0, (int)$entry['snapshot_share_cents']);
		}

		if ($this->normalizeSplitMode($entry['split_mode'] ?? null) === 'single_user') {
			return $this->entrySplitTargetUserId($entry) === (string)$this->userId ? $amountCents : 0;
		}

		$shareBasisPoints = $projectShareBasisPoints[$projectId] ?? 10000;
		return (int)round($amountCents * $shareBasisPoints / 10000);
	}

	private function monthSpanInclusive(int $minDate, int $maxDate): int {
		$minParts = $this->calendarDate($minDate);
		$maxParts = $this->calendarDate($maxDate);

		return (((int)$maxParts->format('Y') - (int)$minParts->format('Y')) * 12) + (int)$maxParts->format('n') - (int)$minParts->format('n') + 1;
	}

	private function divideDashboardMetrics(array $metrics, int $months): array {
		$months = max(1, $months);
		foreach ($metrics as $key => $value) {
			$metrics[$key] = ((float)$value) / $months;
		}

		return $metrics;
	}

	private function dbBool($value): bool {
		return $value === true || $value === 1 || $value === '1';
	}

	private function normalizeEntryRow(array $entry): array {
		unset($entry['planned_delivery'], $entry['planned_notified'], $entry['import_key']);
		$entry = $this->normalizeAmountRow($entry);
		// Expose the job's effective time without rewriting legacy series timestamps.
		$entry['recurrence_due_date'] = !empty($entry['recurrence_next_date'])
			? RecurringPaymentService::normalizeToRecurrenceTime((int)$entry['recurrence_next_date'])
			: null;
		foreach (['is_subscription', 'is_fixed_cost', 'is_child_related', 'is_important', 'needs_review', 'is_tax_relevant', 'is_insurance', 'is_settled', 'is_locked', 'source_is_settled', 'reminder_notified'] as $key) {
			if (array_key_exists($key, $entry)) {
				$entry[$key] = $this->dbBool($entry[$key]);
			}
		}
		$entry['area_is_settled'] = $this->areaIsSettled($entry);
		// Only open, linked personal shares expose the canonical payment total.
		$entry['source_amount_cents'] = !empty($entry['is_locked']) && !empty($entry['source_entry_id'])
			&& !$entry['area_is_settled'] && isset($entry['source_amount_cents'])
			? (int)$entry['source_amount_cents'] : null;

		if (!empty($entry['user_id'])) {
			$userId = (string)$entry['user_id'];
			$participant = $this->participantService->participant($userId);
			$entry['user_display_name'] = $participant['displayName'];
			$entry['user_is_former'] = $participant['isFormer'];
			$entry['user_is_active'] = $participant['isActive'];
		}
		if (!empty($entry['source_user_id'])) {
			$sourceParticipant = $this->participantService->participant((string)$entry['source_user_id']);
			$entry['paid_by_user_id'] = (string)$entry['source_user_id'];
			$entry['paid_by_display_name'] = $sourceParticipant['displayName'];
			$entry['paid_by_is_former'] = $sourceParticipant['isFormer'];
		}
		if (!empty($entry['split_user_id'])) {
			$splitParticipant = $this->participantService->participant((string)$entry['split_user_id']);
			$entry['split_user_display_name'] = $splitParticipant['displayName'];
			$entry['split_user_is_former'] = $splitParticipant['isFormer'];
			$entry['split_user_is_active'] = $splitParticipant['isActive'];
		}

		return $entry;
	}

	private function areaIsSettled(array $entry): bool {
		return $this->dbBool($entry['is_settled'] ?? false)
			|| $this->dbBool($entry['source_is_settled'] ?? false)
			|| (int)($entry['settlement_id'] ?? 0) > 0
			|| (int)($entry['settled_at'] ?? 0) > 0;
	}

	private function applyEntrySearch($qb, string $search): void {
		$search = mb_substr(trim($search), 0, 255);
		if ($search !== '') {
			$escaped = isset($this->db)
				? $this->db->escapeLikeParameter($search)
				: addcslashes($search, '\\_%');
			$searchParam = $qb->createNamedParameter('%' . $escaped . '%');
			$qb->andWhere($qb->expr()->orX(
				$qb->expr()->iLike('e.description', $searchParam),
				$qb->expr()->iLike('p.name', $searchParam),
				$qb->expr()->iLike('c.name', $searchParam),
				$qb->expr()->iLike('c.code', $searchParam)
			));
		}
	}

	private function applyFilters($qb, $search, $paymentPartnerId, $categoryId, $dateFrom, $dateTo, $type, $projectId, $isSettled, $isRecurring = null, $isSubscription = null, $isFixedCost = null, $isChildRelated = null, $isImportant = null, $needsReview = null, $isTaxRelevant = null, $hasReminder = null, $hasAttachment = null, ?int $hashtagId = null, $isFuturePayments = false, ?bool $isInsurance = null) {
		$now = time();
		if ($isFuturePayments) {
			$qb->andWhere($qb->expr()->orX(
				$qb->expr()->isNotNull('e.recurrence_next_date'),
				$qb->expr()->gt('e.date', $qb->createNamedParameter($now, \PDO::PARAM_INT))
			));
		} elseif (!$this->includeFuturePayments) {
			$qb->andWhere($qb->expr()->lte('e.date', $qb->createNamedParameter($now, \PDO::PARAM_INT)));
		}
		
		if ($projectId !== null) {
			$qb->andWhere($qb->expr()->eq('e.project_id', $qb->createNamedParameter($projectId)));
		}
		
		if ($isSettled !== null) {
			$qb->andWhere($qb->expr()->eq('e.is_settled', $qb->createNamedParameter($isSettled, \PDO::PARAM_BOOL)));
		}

		if ($this->exportSettlementId !== null) {
			$qb->andWhere($qb->expr()->eq('e.settlement_id', $qb->createNamedParameter($this->exportSettlementId, \PDO::PARAM_INT)));
		}

		$this->applyEntrySearch($qb, (string)$search);

		if ($paymentPartnerId !== null) {
			$qb->andWhere($paymentPartnerId === 0
				? $qb->expr()->isNull('p.id')
				: $qb->expr()->eq('e.payment_partner_id', $qb->createNamedParameter($paymentPartnerId)));
		}

		if ($categoryId !== null) {
			if ($categoryId === 0) {
				$qb->andWhere($qb->expr()->isNull('c.id'));
			} elseif ($this->includeSubcategories) {
				$qb->andWhere($qb->expr()->orX(
					$qb->expr()->eq('e.category_id', $qb->createNamedParameter($categoryId)),
					$qb->expr()->eq('c.parent_category_id', $qb->createNamedParameter($categoryId))
				));
			} else {
				$qb->andWhere($qb->expr()->eq('e.category_id', $qb->createNamedParameter($categoryId)));
			}
		}

		if ($hashtagId !== null) {
			$qb->innerJoin('e', 'cobudget_entry_hashtags', 'hashtag_filter', $qb->expr()->eq('hashtag_filter.entry_id', 'e.id'));
			$qb->andWhere($qb->expr()->eq('hashtag_filter.hashtag_id', $qb->createNamedParameter($hashtagId, \PDO::PARAM_INT)));
			$qb->andWhere($qb->expr()->eq('hashtag_filter.workspace_id', 'e.workspace_id'));
		}

		$effectiveDateColumn = $isFuturePayments
			? $this->plannedDateExpression($qb)
			: 'e.date';
		if ($this->paymentCalendarRanges !== []) {
			$ranges = [];
			foreach ($this->paymentCalendarRanges as [$start, $end]) {
				$ranges[] = $qb->expr()->andX(
					$qb->expr()->gte($effectiveDateColumn, $qb->createNamedParameter($start->getTimestamp(), \PDO::PARAM_INT)),
					$qb->expr()->lt($effectiveDateColumn, $qb->createNamedParameter($end->getTimestamp(), \PDO::PARAM_INT)),
				);
			}
			$qb->andWhere($qb->expr()->orX(...$ranges));
		}
		if ($dateFrom !== null) {
			$qb->andWhere($qb->expr()->gte($effectiveDateColumn, $qb->createNamedParameter($dateFrom, \PDO::PARAM_INT)));
		}

		if ($dateTo !== null) {
			$qb->andWhere($qb->expr()->lte($effectiveDateColumn, $qb->createNamedParameter($dateTo, \PDO::PARAM_INT)));
		}

		if ($type === 'income' || $type === 'expense' || $type === 'transfer') {
			$qb->andWhere($qb->expr()->eq('e.type', $qb->createNamedParameter($type)));
		}

		if ($isRecurring === true) {
			$qb->andWhere($qb->expr()->isNotNull('e.recurrence_interval'));
		} elseif ($isRecurring === false) {
			$qb->andWhere($qb->expr()->isNull('e.recurrence_interval'));
		}

		if ($isSubscription !== null) {
			$qb->andWhere($qb->expr()->eq('e.is_subscription', $qb->createNamedParameter($isSubscription, \PDO::PARAM_BOOL)));
		}

		if ($isFixedCost !== null) {
			$qb->andWhere($qb->expr()->eq('e.is_fixed_cost', $qb->createNamedParameter($isFixedCost, \PDO::PARAM_BOOL)));
		}

		if ($isChildRelated !== null) {
			$qb->andWhere($qb->expr()->eq('e.is_child_related', $qb->createNamedParameter($isChildRelated, \PDO::PARAM_BOOL)));
		}

		if ($isImportant !== null) {
			$qb->andWhere($qb->expr()->eq('e.is_important', $qb->createNamedParameter($isImportant, \PDO::PARAM_BOOL)));
		}

		if ($needsReview !== null) {
			$qb->andWhere($qb->expr()->eq('e.needs_review', $qb->createNamedParameter($needsReview, \PDO::PARAM_BOOL)));
		}

		if ($isTaxRelevant !== null) {
			$qb->andWhere($qb->expr()->eq('e.is_tax_relevant', $qb->createNamedParameter($isTaxRelevant, \PDO::PARAM_BOOL)));
		}
		if ($isInsurance !== null) {
			$qb->andWhere($qb->expr()->eq('e.is_insurance', $qb->createNamedParameter($isInsurance ?? false, \PDO::PARAM_BOOL)));
		}

		if ($hasReminder === true) {
			$qb->andWhere($qb->expr()->isNotNull('e.reminder_date'));
		} elseif ($hasReminder === false) {
			$qb->andWhere($qb->expr()->isNull('e.reminder_date'));
		}

		if ($hasAttachment !== null) {
			$qb->leftJoin('e', 'cobudget_entry_attachments', 'attachment_filter', $qb->expr()->eq('attachment_filter.entry_id', 'e.id'));
			if ($hasAttachment === true) {
				$qb->andWhere($qb->expr()->isNotNull('attachment_filter.id'));
			} else {
				$qb->andWhere($qb->expr()->isNull('attachment_filter.id'));
			}
		}

		if ($this->excludedPaymentProjectIds !== []) {
			$excludedAreas = array_values(array_filter($this->excludedPaymentProjectIds));
			$excludeUnassigned = in_array(0, $this->excludedPaymentProjectIds, true);
			if ($excludeUnassigned) $qb->andWhere($qb->expr()->isNotNull('e.project_id'));
			if ($excludedAreas !== []) {
				$match = $qb->expr()->notIn('e.project_id', $qb->createNamedParameter($excludedAreas, IQueryBuilder::PARAM_INT_ARRAY));
				$qb->andWhere($excludeUnassigned ? $match : $qb->expr()->orX($qb->expr()->isNull('e.project_id'), $match));
			}
		}
		$areaParts = $this->includeAssignedPaymentAreas ? [$qb->expr()->isNotNull('e.project_id')] : [];
		$this->applyAnnualIdChoice($qb, $this->paymentProjectIds, 'e.project_id', 'e.project_id', null, $areaParts);
		$this->applyAnnualPaymentNarrowing($qb, $this->paymentNarrowing);
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 60)]
	public function create(
		string $type = 'expense',
		float $amount = 0,
		?string $description = '',
		int $date = 0,
		string $currency = 'EUR',
		?int $projectId = null,
		?int $categoryId = null,
		?int $paymentPartnerId = null,
		?string $recurrenceInterval = null,
		?int $recurrenceMultiplier = null,
		?int $recurrenceNextDate = null,
		?int $recurrenceEndDate = null,
		bool $isSubscription = false,
		bool $isFixedCost = false,
		bool $isChildRelated = false,
		bool $isImportant = false,
		bool $needsReview = false,
		bool $isTaxRelevant = false,
		?int $reminderDate = null,
		bool $reminderNotified = false,
		?string $reminderText = null,
		?int $recurrenceParentId = null,
		?string $userId = null,
		?string $splitMode = null,
		?string $splitUserId = null,
		?bool $isInsurance = null,
		?array $reminderDetails = null
	): DataResponse {
		try {
			if ($error = $this->authErrorResponse()) {
				return $error;
			}

			if ($this->config->getUserValue((string)$this->userId, 'cobudget', 'enable_reminders', 'yes') !== 'yes') {
				$reminderDate = null;
				$reminderText = null;
				$reminderNotified = false;
				$reminderDetails = null;
			}

			if ($date === 0) {
				$date = time();
			}

			if ($type === 'transfer') {
				$categoryId = null;
				$paymentPartnerId = null;
				$splitMode = 'single_user';
			}

			$amountCents = null;
			if ($validationError = $this->validateEntryPayload($type, $amount, $date, $description, $currency, $projectId, $categoryId, $paymentPartnerId, $recurrenceInterval, $recurrenceMultiplier, $recurrenceNextDate, $recurrenceEndDate, $reminderDate, $reminderText, $amountCents, $recurrenceParentId, allowTransfer: true)) {
				return $validationError;
			}
			if ($validationError = $this->validateSplitMode($splitMode)) {
				return $validationError;
			}
			if ($type === 'transfer') {
				if ($projectId === null || !$this->projectUsesSharedEntries($projectId) || $this->activeProjectMemberCount($projectId) < 2) {
					return $this->errorResponse('Internal payments are only available in shared areas.', Http::STATUS_BAD_REQUEST);
				}
				if ($this->normalizeSplitUserId($splitUserId) === null) {
					return $this->errorResponse('Sender and recipient must be different members.', Http::STATUS_BAD_REQUEST);
				}
			}
			$entryUserId = $userId;
			if ($validationError = $this->validateEntryUserId($projectId, $entryUserId)) {
				return $validationError;
			}
			if ($validationError = $this->validateProjectSplitUser($projectId, $splitMode, $splitUserId, $entryUserId)) {
				return $validationError;
			}
			if ($validationError = $this->validateActiveSplitTarget($projectId, $splitMode, $splitUserId)) {
				return $validationError;
			}
			if ($type === 'transfer' && $splitUserId === $entryUserId) {
				return $this->errorResponse('Sender and recipient must be different members.', Http::STATUS_BAD_REQUEST);
			}
			if ($type !== 'expense') {
				$isSubscription = false;
				$isFixedCost = false;
			}
			if ($type === 'transfer') {
				$isChildRelated = false;
				$isImportant = false;
				$needsReview = false;
				$isTaxRelevant = false;
				$isInsurance = false;
			}

			$workspaceId = $this->workspaceIdForEntryScope($projectId);
			if ($workspaceId === null) {
				return $this->errorResponse('Area not found or not in the active workspace', Http::STATUS_FORBIDDEN);
			}
			if ($projectId !== null) {
				$project = $this->projectVisibleForCurrentUser($projectId);
				if ($project === null) {
					return $this->errorResponse('Area not found or not in the active workspace', Http::STATUS_FORBIDDEN);
				}
				if ($this->dbBool($project['is_archived'] ?? false)) {
					return $this->errorResponse('Archived areas cannot accept new payments.', Http::STATUS_CONFLICT);
				}
			}
			$entryKind = $this->projectUsesSharedEntries($projectId) ? 'shared' : 'personal';
			if ($entryKind === 'shared' && $this->projectHasFormerMember($projectId)) {
				return $this->errorResponse(
					$this->l10n->t('This area contains a former member. Settle existing payments and remove the former member before creating new payments.'),
					Http::STATUS_CONFLICT
				);
			}

			$reminderLocked = false;
			$this->db->beginTransaction();
			try {
				if ($reminderDetails !== null) {
					$this->reminderService->lockPaymentEdit((string)$this->userId);
					$reminderLocked = true;
					$reminderDraft = $this->reminderService->paymentDraft((string)$this->userId, null, $reminderDetails);
				}
				$qb = $this->db->getQueryBuilder();
				$qb->insert('cobudget_entries')
				->values([
					'user_id' => $qb->createNamedParameter($entryUserId),
					'created_by' => $qb->createNamedParameter((string)$this->userId),
					'project_id' => $qb->createNamedParameter($projectId, $projectId === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
					'entry_kind' => $qb->createNamedParameter($entryKind),
					'source_entry_id' => $qb->createNamedParameter(null, \PDO::PARAM_NULL),
					'is_locked' => $qb->createNamedParameter(false, \PDO::PARAM_BOOL),
					'allocation_basis_points' => $qb->createNamedParameter(null, \PDO::PARAM_NULL),
					'type' => $qb->createNamedParameter($type),
					'amount' => $qb->createNamedParameter($this->centsToAmountString($amountCents)),
					'amount_cents' => $qb->createNamedParameter($amountCents, \PDO::PARAM_INT),
					'currency' => $qb->createNamedParameter($currency),
					'date' => $qb->createNamedParameter($date, \PDO::PARAM_INT),
					'category_id' => $qb->createNamedParameter($categoryId, $categoryId === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
					'description' => $qb->createNamedParameter($description ?? ''),
					'payment_partner_id' => $qb->createNamedParameter($paymentPartnerId, $paymentPartnerId === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
					'split_mode' => $qb->createNamedParameter($splitMode),
					'split_user_id' => $qb->createNamedParameter($splitUserId, $splitUserId === null ? \PDO::PARAM_NULL : \PDO::PARAM_STR),
					'is_settled' => $qb->createNamedParameter(false, \PDO::PARAM_BOOL),
					'recurrence_interval' => $qb->createNamedParameter($recurrenceInterval, $recurrenceInterval === null ? \PDO::PARAM_NULL : \PDO::PARAM_STR),
					'recurrence_multiplier' => $qb->createNamedParameter($recurrenceMultiplier, $recurrenceMultiplier === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
					'recurrence_next_date' => $qb->createNamedParameter($recurrenceNextDate, $recurrenceNextDate === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
					'recurrence_end_date' => $qb->createNamedParameter($recurrenceEndDate, $recurrenceEndDate === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
					'is_subscription' => $qb->createNamedParameter($isSubscription, \PDO::PARAM_BOOL),
					'is_fixed_cost' => $qb->createNamedParameter($isFixedCost, \PDO::PARAM_BOOL),
					'is_child_related' => $qb->createNamedParameter($isChildRelated, \PDO::PARAM_BOOL),
					'is_important' => $qb->createNamedParameter($isImportant, \PDO::PARAM_BOOL),
					'needs_review' => $qb->createNamedParameter($needsReview, \PDO::PARAM_BOOL),
					'is_tax_relevant' => $qb->createNamedParameter($isTaxRelevant, \PDO::PARAM_BOOL),
					'is_insurance' => $qb->createNamedParameter($isInsurance ?? false, \PDO::PARAM_BOOL),
					'reminder_date' => $qb->createNamedParameter($reminderDate, $reminderDate === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
					'planned_notified' => $qb->createNamedParameter($date <= time(), \PDO::PARAM_BOOL),
					'reminder_notified' => $qb->createNamedParameter($reminderNotified, \PDO::PARAM_BOOL),
					'reminder_text' => $qb->createNamedParameter($reminderText, $reminderText === null ? \PDO::PARAM_NULL : \PDO::PARAM_STR),
					'recurrence_parent_id' => $qb->createNamedParameter($recurrenceParentId, $recurrenceParentId === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
					'recurrence_series_id' => $qb->createNamedParameter(null, \PDO::PARAM_NULL),
					'workspace_id' => $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT),
				]);
				$qb->executeStatement();

				$id = (int)$this->db->lastInsertId('*PREFIX*cobudget_entries');
				if ($type !== 'transfer') {
					$this->hashtagService->syncEntryHashtags($id, $workspaceId, $description ?? '');
				}
				if ($recurrenceInterval !== null) {
					$this->setEntryRecurrenceSeriesId($id, $id, $workspaceId);
				}
				if ($reminderDetails !== null) $this->reminderService->savePaymentDetails((string)$this->userId, $id, $reminderDetails, $reminderDraft);
				if ($entryKind === 'shared') {
					// File-backed receipt copies are the last mutating step before commit.
					$this->entryProjectionService->syncSharedEntry($id);
				}
				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			} finally {
				if ($reminderLocked) $this->reminderService->unlockPaymentEdit((string)$this->userId);
			}
			if ($entryKind === 'shared') {
				try {
					$this->projectNotificationService->notifyEntryCreated(
						$projectId,
						$workspaceId,
						$id,
						(string)$this->userId,
						$entryUserId,
						$type,
						$amountCents ?? 0,
						$currency,
						$description ?? '',
						$type === 'transfer' ? (string)$splitUserId : ''
					);
				} catch (\Throwable $notificationError) {
					$this->logInternalException($notificationError, 'Failed to notify shared-area members after payment commit');
				}
			}
			$this->dataChangeService->publishForEntry([
				'entry_kind' => $entryKind,
				'project_id' => $projectId,
				'user_id' => $entryUserId,
			], ['entries', 'projects', 'analytics', 'budgets']);

			return new DataResponse(['id' => $id, 'status' => 'success']);
		} catch (\Throwable $e) {
			if ($reminderDetails !== null && $e instanceof \DomainException) return $this->errorResponse($this->l10n->t('The reminder has changed or already exists. Reload the overview.'), 409);
			if ($reminderDetails !== null && $e instanceof \InvalidArgumentException) return $this->errorResponse($this->l10n->t('Check the reminder fields. To reactivate, choose a future reminder time.'), 400);
			return $this->loggedErrorResponse($e);
		}
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 240, period: 60)]
	public function importPacket(): DataResponse {
		if ($error = $this->authErrorResponse()) {
			return $error;
		}
		if ($this->config->getUserValue($this->userId, 'cobudget', 'enable_payment_imports', 'no') !== 'yes') {
			return $this->errorResponse('Enable payment imports in Settings to use this feature.', Http::STATUS_FORBIDDEN);
		}
		if ($this->request->getHeader('Content-Type') !== 'application/octet-stream') {
			return $this->errorResponse('Expected a binary import packet.', 415);
		}
		$length = $this->request->getHeader('Content-Length');
		if ($length !== '' && (!ctype_digit($length) || (int)$length > self::MAX_IMPORT_PACKET_BYTES)) {
			return $this->errorResponse('Incomplete or oversized import packet.', 413);
		}
		$stream = $this->request->put;
		if (!is_resource($stream)) {
			return $this->errorResponse('Missing import packet.', 400);
		}
		try {
			$body = stream_get_contents($stream, self::MAX_IMPORT_PACKET_BYTES + 1);
		} finally {
			fclose($stream);
		}
		if ($body !== false && strlen($body) > self::MAX_IMPORT_PACKET_BYTES) {
			return $this->errorResponse('Incomplete or oversized import packet.', 413);
		}
		if ($body === false || ($length !== '' && strlen($body) !== (int)$length)) {
			return $this->errorResponse('Incomplete or oversized import packet.', 400);
		}
		try {
			$packet = PaymentImportJson::decode($body, true, 8);
		} catch (\JsonException $e) {
			return $this->errorResponse('Invalid import packet.', 400);
		}
		if (!is_array($packet) || !is_string($packet['importId'] ?? null)
			|| !preg_match('/^[a-f0-9]{64}$/D', $packet['importId'])
			|| !is_int($packet['offset'] ?? null) || !is_bool($packet['dryRun'] ?? null)
			|| !is_array($packet['payments'] ?? null) || !array_is_list($packet['payments'])
			|| (isset($packet['projectId']) && !is_int($packet['projectId']))
			|| (isset($packet['scope']) && !is_string($packet['scope']))
			|| (!$packet['dryRun'] && empty($packet['scope']))) {
			return $this->errorResponse('Invalid import packet.', 400);
		}
		return $this->bulkImport($packet['projectId'] ?? null, $packet['payments'], $packet['dryRun'],
			$packet['importId'], $packet['offset'], $packet['scope'] ?? null);
	}

	/** Build an isolated import context for a stored rule without changing the cron session. */
	public function forScheduledImport(string $userId, int $workspaceId, string $timezone): self {
		$context = clone $this;
		$context->userId = $userId;
		$user = \OCP\Server::get(\OCP\IUserManager::class)->get($userId);
		if (!$user || !$user->isEnabled() || !$context->workspaceBelongsToUser($workspaceId)) {
			throw new \DomainException('The account or workspace is no longer available.');
		}
		$context->workspaceId = $workspaceId;
		$context->workspaceHeaderErrorResponse = null;
		$context->calendarTimezone = new \DateTimeZone($timezone);
		$languages = \OCP\Server::get(\OCP\L10N\IFactory::class);
		$context->l10n = $languages->get('cobudget', $languages->getUserLanguage($user));
		return $context;
	}

	/** Recover the currency of an unfinished delivery from before it was stored in the journal. */
	private function previousImportCurrency(string $scope, string $importId, int $previousRows): ?string {
		for ($start = 0; $start < $previousRows; $start += self::MAX_IMPORT_PACKET_ROWS) {
			$keys = [];
			for ($i = $start; $i < min($previousRows, $start + self::MAX_IMPORT_PACKET_ROWS); $i++) {
				$keys[] = hash('sha256', $scope . $importId . ':' . $i);
			}
			$q = $this->db->getQueryBuilder();
			$result = $q->select('currency')->from('cobudget_entries')
				->where($q->expr()->in('import_key', $q->createNamedParameter($keys, IQueryBuilder::PARAM_STR_ARRAY)))
				->orderBy('id')->setMaxResults(1)->executeQuery();
			try {
				$value = $result->fetchOne();
				if (is_string($value) && $value !== '') return $value;
			} finally {
				$result->closeCursor();
			}
		}
		return null;
	}

	public function bulkImport(?int $projectId, array $payments, bool $dryRun, string $importId, int $offset = 0, ?string $expectedScope = null, ?string $deliveryCurrency = null, int $previousRows = 0): DataResponse {
		try {
			if ($error = $this->authErrorResponse()) {
				return $error;
			}

			$commitLimit = self::MAX_IMPORT_PACKET_ROWS;
			if ($projectId !== null) {
				if ($projectId <= 0) {
					return $this->errorResponse('Invalid area id', Http::STATUS_BAD_REQUEST);
				}
				if ($this->config->getUserValue((string)$this->userId, 'cobudget', 'enable_projects', 'yes') !== 'yes') {
					return $this->errorResponse('Areas are disabled.', Http::STATUS_FORBIDDEN);
				}
				$project = $this->projectVisibleForCurrentUser($projectId);
				if ($project === null) {
					return $this->errorResponse('Area not found or not in the active workspace', Http::STATUS_FORBIDDEN);
				}
				if ($this->dbBool($project['is_archived'] ?? false)) {
					return $this->errorResponse('Archived areas cannot accept new payments.', Http::STATUS_CONFLICT);
				}
				$workspaceId = (int)$project['workspace_id'];
				$isAreaOwner = (string)($project['owner_id'] ?? '') === (string)$this->userId;
				$memberCount = $this->projectMemberCountInActiveWorkspace($projectId);
				if ($memberCount === null || $memberCount < 1) {
					return $this->errorResponse('Area not found or not in the active workspace', Http::STATUS_FORBIDDEN);
				}
				$entryKind = $memberCount > 1 ? 'shared' : 'personal';
				// One write packet creates at most 100 member projections.
				$commitLimit = min($commitLimit, max(1, intdiv(100, $memberCount)));
				if ($entryKind === 'shared' && $this->projectHasFormerMember($projectId)) {
					return $this->errorResponse(
						$this->l10n->t('This area contains a former member. Settle existing payments and remove the former member before creating new payments.'),
						Http::STATUS_CONFLICT
					);
				}
			} else {
				$workspaceId = $this->getWorkspaceId();
				if ($workspaceId === null) {
					return $this->errorResponse('Invalid workspace id', Http::STATUS_BAD_REQUEST);
				}
				$isAreaOwner = true;
				$entryKind = 'personal';
			}

			if (!is_array($payments) || $payments === []) {
				return $this->errorResponse('The import file contains no payments.', Http::STATUS_BAD_REQUEST);
			}
			if (count($payments) > self::MAX_IMPORT_PACKET_ROWS) {
				return $this->errorResponse('An import packet may contain at most 50 payments.', Http::STATUS_BAD_REQUEST);
			}
			if ($offset < 0 || $offset + count($payments) > self::MAX_BULK_IMPORT_ENTRIES) {
				return $this->errorResponse(
					(string)$this->l10n->t('A bulk import may contain at most %s payments.', [(string)self::MAX_BULK_IMPORT_ENTRIES]),
					Http::STATUS_BAD_REQUEST
				);
			}

			if (!$dryRun && count($payments) > $commitLimit) {
				return $this->errorResponse('The import target has changed. Open the preview again.', 409);
			}
			$scope = hash('sha256', json_encode([$this->userId, $workspaceId, $projectId], JSON_THROW_ON_ERROR));
			if ($expectedScope !== null && $scope !== $expectedScope) {
				return $this->errorResponse('The import target has changed. Open the preview again.', 409);
			}
			$keys = [];
			foreach (array_keys($payments) as $index) {
				$keys[$index] = hash('sha256', $scope . $importId . ':' . ($offset + $index));
			}
			$query = $this->db->getQueryBuilder();
			$result = $query->select('import_key')->from('cobudget_entries')
				->where($query->expr()->in('import_key', $query->createNamedParameter($keys, IQueryBuilder::PARAM_STR_ARRAY)))
				->executeQuery();
			$saved = array_flip(array_column($result->fetchAll(), 'import_key'));
			$result->closeCursor();
			$incomesEnabled = $this->config->getUserValue((string)$this->userId, 'cobudget', 'enable_incomes', 'yes') === 'yes';
			$futureEnabled = $this->config->getUserValue((string)$this->userId, 'cobudget', 'enable_future_payments', 'yes') === 'yes';
			$enabledLabels = [
				'important' => $this->config->getUserValue((string)$this->userId, 'cobudget', 'enable_important_payments', 'yes') === 'yes',
				'review' => $this->config->getUserValue((string)$this->userId, 'cobudget', 'enable_review_payments', 'yes') === 'yes',
				'fixed_cost' => $this->config->getUserValue((string)$this->userId, 'cobudget', 'enable_fixed_costs', 'yes') === 'yes',
				'children' => $this->config->getUserValue((string)$this->userId, 'cobudget', 'enable_child_related', 'yes') === 'yes',
				'subscription' => $this->config->getUserValue((string)$this->userId, 'cobudget', 'enable_subscriptions', 'yes') === 'yes',
				'tax_relevant' => $this->config->getUserValue((string)$this->userId, 'cobudget', 'enable_tax_relevant', 'yes') === 'yes',
				'insurance' => $this->config->getUserValue((string)$this->userId, 'cobudget', 'enable_insurance', 'yes') === 'yes',
			];
			$currency = $deliveryCurrency ?? $this->previousImportCurrency($scope, $importId, $previousRows) ?? $this->effectiveCurrency();

			$existingCategories = $this->loadBulkImportLookupMap('cobudget_categories', $workspaceId, $projectId, array_column($payments, 'category'));
			$existingPartners = $this->loadBulkImportLookupMap('cobudget_payment_partners', $workspaceId, $projectId, array_column($payments, 'payment_partner'));

			$timezone = $this->calendarDate()->getTimezone();
			$now = time();
			$todayStr = $this->calendarDate($now)->format('Y-m-d');

			$errors = [];
			$normalizedRows = [];
			$newCategories = [];
			$newPaymentPartners = [];
			$expenseCount = 0;
			$expenseCents = 0;
			$incomeCount = 0;
			$incomeCents = 0;

			foreach ($payments as $index => $rawRow) {
				if (isset($saved[$keys[$index]])) {
					continue;
				}
				$rowNum = $offset + $index + 1;
				if (count($errors) >= self::MAX_BULK_IMPORT_ERRORS) {
					break;
				}
				if (!is_array($rawRow) || ($rawRow !== [] && array_is_list($rawRow))) {
					$errors[] = (string)$this->l10n->t('Row %s: Expected a JSON object.', [(string)$rowNum]);
					continue;
				}

				$rowError = false;
				foreach (array_keys($rawRow) as $key) {
					if (!is_string($key) || !in_array($key, self::BULK_IMPORT_ALLOWED_FIELDS, true)) {
						$errors[] = (string)$this->l10n->t('Row %1$s: Unknown field "%2$s".', [(string)$rowNum, (string)$key]);
						$rowError = true;
						if (count($errors) >= self::MAX_BULK_IMPORT_ERRORS) {
							break;
						}
					}
				}
				if ($rowError) {
					continue;
				}

				$dateStr = $rawRow['date'] ?? null;
				$timestamp = $this->parseBulkImportTimestamp($dateStr, $timezone, $now, $todayStr);
				if ($timestamp === null) {
					$errors[] = (string)$this->l10n->t('Row %s: Invalid date. Expected format YYYY-MM-DD.', [(string)$rowNum]);
					$rowError = true;
				} elseif ($timestamp > self::MAX_ENTRY_TIMESTAMP) {
					$errors[] = (string)$this->l10n->t('Row %1$s: The date %2$s is too late to store as a payment.', [(string)$rowNum, $dateStr]);
					$rowError = true;
				} elseif ((string)$dateStr > $todayStr && !$futureEnabled) {
					$errors[] = (string)$this->l10n->t('Row %s: Planned payments in the future are disabled in your settings.', [(string)$rowNum]);
					$rowError = true;
				}

				$signedCents = $this->parseBulkImportAmountCents($rawRow['amount'] ?? null);
				$type = null;
				$amountCents = 0;
				if ($signedCents === null || $signedCents === 0) {
					$errors[] = (string)$this->l10n->t('Row %s: Invalid amount. Use a non-zero amount with up to two decimal places, for example -45.90.', [(string)$rowNum]);
					$rowError = true;
				} else {
					$type = $signedCents < 0 ? 'expense' : 'income';
					$amountCents = abs($signedCents);
					if ($type === 'income' && !$incomesEnabled) {
						$errors[] = (string)$this->l10n->t('Row %s: Income payments are disabled in your settings.', [(string)$rowNum]);
						$rowError = true;
					}
				}

				$categoryName = $this->parseBulkImportLookupName($rawRow['category'] ?? null, $categoryValid);
				if (!$categoryValid) {
					$errors[] = (string)$this->l10n->t('Row %s: Invalid category. Must be text up to 128 characters.', [(string)$rowNum]);
					$rowError = true;
				}

				$partnerName = $this->parseBulkImportLookupName($rawRow['payment_partner'] ?? null, $partnerValid);
				if (!$partnerValid) {
					$errors[] = (string)$this->l10n->t('Row %s: Invalid payment partner. Must be text up to 128 characters.', [(string)$rowNum]);
					$rowError = true;
				}

				$description = $this->parseBulkImportDescription($rawRow['description'] ?? null, $descriptionValid);
				if (!$descriptionValid) {
					$errors[] = (string)$this->l10n->t('Row %s: Invalid description. Must be text up to 512 characters.', [(string)$rowNum]);
					$rowError = true;
				}

				$flags = [];
				foreach (self::BULK_IMPORT_LABEL_MAP as $jsonKey => $dbColumn) {
					$rawFlag = array_key_exists($jsonKey, $rawRow) ? $rawRow[$jsonKey] : 0;
					if ($rawFlag === null) {
						$rawFlag = 0;
					}
					$parsedFlag = $this->parseBulkImportLabelFlag($rawFlag);
					if ($parsedFlag === null) {
						$errors[] = (string)$this->l10n->t('Row %1$s: Invalid value for "%2$s". Allowed values are 0 or 1.', [(string)$rowNum, $jsonKey]);
						$rowError = true;
						$flags[$dbColumn] = false;
						continue;
					}
					$allowedForType = !in_array($jsonKey, ['fixed_cost', 'subscription'], true) || $type === 'expense';
					$flags[$dbColumn] = $parsedFlag && $enabledLabels[$jsonKey] && $allowedForType;
				}

				if ($rowError || $type === null || $timestamp === null) {
					continue;
				}

				$categoryId = null;
				$resolvedCategoryName = '';
				$isNewCategory = false;
				$categoryKey = '';
				if ($categoryName !== '') {
					$categoryKey = $type . ':' . $this->normalizeVisibleName($categoryName);
					if (isset($existingCategories[$categoryKey])) {
						$categoryId = (int)$existingCategories[$categoryKey]['id'];
						$resolvedCategoryName = (string)$existingCategories[$categoryKey]['name'];
					} else {
						$resolvedCategoryName = $categoryName;
						$isNewCategory = true;
						if (!isset($newCategories[$categoryKey])) {
							$newCategories[$categoryKey] = [
								'key' => $categoryKey,
								'name' => $categoryName,
								'type' => $type,
							];
						}
					}
				}

				$partnerId = null;
				$resolvedPartnerName = '';
				$isNewPartner = false;
				$partnerKey = '';
				if ($partnerName !== '') {
					$partnerKey = $type . ':' . $this->normalizeVisibleName($partnerName);
					if (isset($existingPartners[$partnerKey])) {
						$partnerId = (int)$existingPartners[$partnerKey]['id'];
						$resolvedPartnerName = (string)$existingPartners[$partnerKey]['name'];
					} else {
						$resolvedPartnerName = $partnerName;
						$isNewPartner = true;
						if (!isset($newPaymentPartners[$partnerKey])) {
							$newPaymentPartners[$partnerKey] = [
								'key' => $partnerKey,
								'name' => $partnerName,
								'type' => $type,
							];
						}
					}
				}

				if ($type === 'expense') {
					$expenseCount++;
					$expenseCents += $amountCents;
				} else {
					$incomeCount++;
					$incomeCents += $amountCents;
				}

				$normalizedRows[] = [
					'rowNumber' => $rowNum,
					'date' => (string)$dateStr,
					'timestamp' => $timestamp,
					'type' => $type,
					'amountCents' => $amountCents,
					'signedAmount' => ($type === 'expense' ? -1 : 1) * ($amountCents / 100),
					'categoryKey' => $categoryKey,
					'categoryId' => $categoryId,
					'categoryName' => $resolvedCategoryName,
					'isNewCategory' => $isNewCategory,
					'paymentPartnerKey' => $partnerKey,
					'paymentPartnerId' => $partnerId,
					'paymentPartnerName' => $resolvedPartnerName,
					'isNewPaymentPartner' => $isNewPartner,
					'description' => $description,
					'flags' => $flags,
				];
			}

			$permissionBlocked = false;
			if ($projectId !== null && !$isAreaOwner && ($newCategories !== [] || $newPaymentPartners !== [])) {
				$permissionBlocked = true;
				$missing = [];
				if ($newCategories) {
					$missing[] = $this->l10n->t('Missing categories: %s.', [implode(', ', array_unique(array_column($newCategories, 'name')))]);
				}
				if ($newPaymentPartners) {
					$missing[] = $this->l10n->t('Missing payment partners: %s.', [implode(', ', array_unique(array_column($newPaymentPartners, 'name')))]);
				}
				$errors[] = implode(' ', $missing);
			}

			if ($errors !== []) {
				$status = $permissionBlocked && count($errors) === 1
					? Http::STATUS_FORBIDDEN
					: Http::STATUS_BAD_REQUEST;
				return new DataResponse([
					'error' => $errors[0],
					'errors' => $errors,
					'valid' => false,
				], $status);
			}

			if ($dryRun) {
				$previewRows = array_map(static function(array $row): array {
					return [
						'rowNumber' => $row['rowNumber'],
						'date' => $row['date'],
						'type' => $row['type'],
						'amountCents' => $row['amountCents'],
						'signedAmount' => $row['signedAmount'],
						'categoryName' => $row['categoryName'],
						'isNewCategory' => $row['isNewCategory'],
						'paymentPartnerName' => $row['paymentPartnerName'],
						'isNewPaymentPartner' => $row['isNewPaymentPartner'],
						'description' => $row['description'],
						'is_important' => $row['flags']['is_important'],
						'needs_review' => $row['flags']['needs_review'],
						'is_fixed_cost' => $row['flags']['is_fixed_cost'],
						'is_child_related' => $row['flags']['is_child_related'],
						'is_subscription' => $row['flags']['is_subscription'],
						'is_tax_relevant' => $row['flags']['is_tax_relevant'],
						'is_insurance' => $row['flags']['is_insurance'],
					];
				}, $normalizedRows);

				return new DataResponse([
					'status' => 'preview',
					'scope' => $scope,
					'commitLimit' => $commitLimit,
					'skippedCount' => count($saved),
					'valid' => true,
					'summary' => [
						'totalCount' => count($normalizedRows),
						'expenseCount' => $expenseCount,
						'expenseTotal' => $expenseCents / 100,
						'incomeCount' => $incomeCount,
						'incomeTotal' => $incomeCents / 100,
						'currency' => $currency,
					],
					'newCategories' => array_values(array_map(static fn(array $item): array => [
						'name' => $item['name'],
						'type' => $item['type'],
					], $newCategories)),
					'newPaymentPartners' => array_values(array_map(static fn(array $item): array => [
						'name' => $item['name'],
						'type' => $item['type'],
					], $newPaymentPartners)),
					'rows' => $previewRows,
				]);
			}

			if (!$normalizedRows) {
				return new DataResponse(['status' => 'success', 'currency' => $currency, 'importedCount' => 0, 'skippedCount' => count($saved),
					'createdCategoriesCount' => 0, 'createdPaymentPartnersCount' => 0]);
			}

			$this->db->beginTransaction();
			try {
				$createdCategoryIds = [];
				foreach ($newCategories as $key => $item) {
					$createdCategoryIds[$key] = $this->insertBulkImportLookup(
						'cobudget_categories',
						$item['name'],
						$item['type'],
						$workspaceId,
						$projectId,
						true
					);
				}

				$createdPartnerIds = [];
				foreach ($newPaymentPartners as $key => $item) {
					$createdPartnerIds[$key] = $this->insertBulkImportLookup(
						'cobudget_payment_partners',
						$item['name'],
						$item['type'],
						$workspaceId,
						$projectId,
						false
					);
				}

				$entryDescriptionsByEntryId = [];
				$sharedEntryIds = [];
				foreach ($normalizedRows as $row) {
					$categoryId = $row['categoryId'] ?? ($row['categoryKey'] !== '' ? ($createdCategoryIds[$row['categoryKey']] ?? null) : null);
					$partnerId = $row['paymentPartnerId'] ?? ($row['paymentPartnerKey'] !== '' ? ($createdPartnerIds[$row['paymentPartnerKey']] ?? null) : null);

					$qb = $this->db->getQueryBuilder();
					$qb->insert('cobudget_entries')
						->values([
							'user_id' => $qb->createNamedParameter((string)$this->userId),
							'import_key' => $qb->createNamedParameter($keys[$row['rowNumber'] - $offset - 1]),
							'created_by' => $qb->createNamedParameter((string)$this->userId),
							'project_id' => $qb->createNamedParameter($projectId, $projectId === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
							'entry_kind' => $qb->createNamedParameter($entryKind),
							'source_entry_id' => $qb->createNamedParameter(null, \PDO::PARAM_NULL),
							'is_locked' => $qb->createNamedParameter(false, \PDO::PARAM_BOOL),
							'allocation_basis_points' => $qb->createNamedParameter(null, \PDO::PARAM_NULL),
							'type' => $qb->createNamedParameter($row['type']),
							'amount' => $qb->createNamedParameter($this->centsToAmountString($row['amountCents'])),
							'amount_cents' => $qb->createNamedParameter($row['amountCents'], \PDO::PARAM_INT),
							'currency' => $qb->createNamedParameter($currency),
							'date' => $qb->createNamedParameter($row['timestamp'], \PDO::PARAM_INT),
							'category_id' => $qb->createNamedParameter($categoryId, $categoryId === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
							'description' => $qb->createNamedParameter($row['description']),
							'payment_partner_id' => $qb->createNamedParameter($partnerId, $partnerId === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
							'split_mode' => $qb->createNamedParameter('project_shares'),
							'split_user_id' => $qb->createNamedParameter(null, \PDO::PARAM_NULL),
							'is_settled' => $qb->createNamedParameter(false, \PDO::PARAM_BOOL),
							'recurrence_interval' => $qb->createNamedParameter(null, \PDO::PARAM_NULL),
							'recurrence_multiplier' => $qb->createNamedParameter(null, \PDO::PARAM_NULL),
							'recurrence_next_date' => $qb->createNamedParameter(null, \PDO::PARAM_NULL),
							'recurrence_end_date' => $qb->createNamedParameter(null, \PDO::PARAM_NULL),
							'is_subscription' => $qb->createNamedParameter($row['flags']['is_subscription'], \PDO::PARAM_BOOL),
							'is_fixed_cost' => $qb->createNamedParameter($row['flags']['is_fixed_cost'], \PDO::PARAM_BOOL),
							'is_child_related' => $qb->createNamedParameter($row['flags']['is_child_related'], \PDO::PARAM_BOOL),
							'is_important' => $qb->createNamedParameter($row['flags']['is_important'], \PDO::PARAM_BOOL),
							'needs_review' => $qb->createNamedParameter($row['flags']['needs_review'], \PDO::PARAM_BOOL),
							'is_tax_relevant' => $qb->createNamedParameter($row['flags']['is_tax_relevant'], \PDO::PARAM_BOOL),
							'is_insurance' => $qb->createNamedParameter($row['flags']['is_insurance'], \PDO::PARAM_BOOL),
							'reminder_date' => $qb->createNamedParameter(null, \PDO::PARAM_NULL),
							'planned_notified' => $qb->createNamedParameter(true, \PDO::PARAM_BOOL),
							'reminder_notified' => $qb->createNamedParameter(false, \PDO::PARAM_BOOL),
							'reminder_text' => $qb->createNamedParameter(null, \PDO::PARAM_NULL),
							'recurrence_parent_id' => $qb->createNamedParameter(null, \PDO::PARAM_NULL),
							'recurrence_series_id' => $qb->createNamedParameter(null, \PDO::PARAM_NULL),
							'workspace_id' => $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT),
						]);
					$qb->executeStatement();

					$entryId = (int)$this->db->lastInsertId('*PREFIX*cobudget_entries');
					$entryDescriptionsByEntryId[$entryId] = $row['description'];
					if ($entryKind === 'shared') {
						$sharedEntryIds[] = $entryId;
					}
				}
				$this->hashtagService->syncNewEntriesHashtags($workspaceId, $entryDescriptionsByEntryId);
				if ($sharedEntryIds !== []) {
					$this->entryProjectionService->syncSharedEntries($sharedEntryIds, false);
				}
				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}

			// Notifications are deliberately suppressed for bulk imports.
			$this->dataChangeService->publishForEntry([
				'entry_kind' => $entryKind,
				'project_id' => $projectId,
				'user_id' => (string)$this->userId,
			], ['entries', 'projects', 'analytics', 'budgets']);

			return new DataResponse([
				'status' => 'success',
				'importedCount' => count($normalizedRows),
				'currency' => $currency,
				'skippedCount' => count($saved),
				'createdCategoriesCount' => count($newCategories),
				'createdPaymentPartnersCount' => count($newPaymentPartners),
			]);
		} catch (\OCP\DB\Exception $e) {
			if ($e->getReason() === \OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				return $this->errorResponse('A concurrent import changed this packet. Retry the same file.', 409);
			}
			return $this->loggedErrorResponse($e);
		} catch (\Throwable $e) {
			return $this->loggedErrorResponse($e);
		}
	}

	/** @return array<string, array{id: int, name: string}> */
	private function loadBulkImportLookupMap(string $table, int $workspaceId, ?int $projectId, array $names): array {
		$wanted = [];
		foreach ($names as $name) {
			if (is_string($name)) {
				$wanted[$this->normalizeVisibleName($name)] = true;
			}
		}
		if (!$wanted) return [];
		$qb = $this->db->getQueryBuilder();
		$globalScope = $qb->expr()->andX(
			$qb->expr()->eq('is_global', $qb->createNamedParameter(true, \PDO::PARAM_BOOL)),
			$qb->expr()->eq('is_hidden', $qb->createNamedParameter(false, \PDO::PARAM_BOOL))
		);
		$localScope = $projectId !== null
			? $qb->expr()->andX(
				$qb->expr()->eq('is_global', $qb->createNamedParameter(false, \PDO::PARAM_BOOL)),
				$qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)),
				$qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, \PDO::PARAM_INT))
			)
			: $qb->expr()->andX(
				$qb->expr()->eq('is_global', $qb->createNamedParameter(false, \PDO::PARAM_BOOL)),
				$qb->expr()->eq('user_id', $qb->createNamedParameter((string)$this->userId)),
				$qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)),
				$qb->expr()->isNull('project_id')
			);

		$qb->select('id', 'name', 'type', 'is_global')
			->from($table)
			->where($qb->expr()->orX($globalScope, $localScope))
			->orderBy('is_global', 'DESC')
			->addOrderBy('id', 'ASC');
		$result = $qb->executeQuery();
		$map = [];
		while ($row = $result->fetch()) {
			$type = (string)($row['type'] ?? 'expense');
			$name = (string)($row['name'] ?? '');
			$normalized = $this->normalizeVisibleName($name);
			if (!isset($wanted[$normalized])) continue;
			$key = $type . ':' . $normalized;
			if (!isset($map[$key])) {
				$map[$key] = [
					'id' => (int)$row['id'],
					'name' => $name,
				];
			}
		}

		$result->closeCursor();
		return $map;
	}

	private function insertBulkImportLookup(string $table, string $name, string $type, int $workspaceId, ?int $projectId, bool $withIcon): int {
		$values = [
			'name' => null,
			'type' => null,
			'is_global' => null,
			'is_hidden' => null,
			'user_id' => null,
			'workspace_id' => null,
			'project_id' => null,
		];
		$qb = $this->db->getQueryBuilder();
		$values['name'] = $qb->createNamedParameter($name);
		$values['type'] = $qb->createNamedParameter($type);
		$values['is_global'] = $qb->createNamedParameter(false, \PDO::PARAM_BOOL);
		$values['is_hidden'] = $qb->createNamedParameter(false, \PDO::PARAM_BOOL);
		$values['user_id'] = $qb->createNamedParameter((string)$this->userId);
		$values['workspace_id'] = $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT);
		$values['project_id'] = $projectId === null
			? $qb->createNamedParameter(null, \PDO::PARAM_NULL)
			: $qb->createNamedParameter($projectId, \PDO::PARAM_INT);
		if ($withIcon) {
			$values['icon'] = $qb->createNamedParameter('Shape');
		}

		$qb->insert($table)->values($values);
		$qb->executeStatement();

		return (int)$this->db->lastInsertId('*PREFIX*' . $table);
	}

	private function parseBulkImportTimestamp(mixed $value, \DateTimeZone $timezone, int $now, string $todayStr): ?int {
		if (!is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $matches) !== 1) {
			return null;
		}
		$year = (int)$matches[1];
		$month = (int)$matches[2];
		$day = (int)$matches[3];
		if ($year < 1970 || !checkdate($month, $day, $year)) {
			return null;
		}

		$noon = new \DateTimeImmutable($value . ' 12:00:00', $timezone);
		$timestamp = $noon->getTimestamp();
		if ($value === $todayStr && $timestamp > $now) {
			return $now;
		}

		return $timestamp;
	}

	private function parseBulkImportAmountCents(mixed $rawAmount): ?int {
		if (is_int($rawAmount)) {
			$normalized = (string)$rawAmount;
		} elseif (is_float($rawAmount)) {
			if (!is_finite($rawAmount)) {
				return null;
			}
			// A numeric JSON value must already equal a whole number of cents.
			$normalized = sprintf('%.2F', $rawAmount);
			if ((float)$normalized !== $rawAmount) return null;
		} elseif (is_string($rawAmount)) {
			$normalized = trim($rawAmount);
		} else {
			return null;
		}

		if (preg_match('/^([+-]?)(\d+)(?:\.(\d{1,2}))?$/', $normalized, $matches) !== 1) {
			return null;
		}

		$sign = $matches[1] === '-' ? -1 : 1;
		$wholeDigits = ltrim($matches[2], '0');
		if (strlen($wholeDigits) > 8) {
			return null;
		}
		$whole = $wholeDigits === '' ? 0 : (int)$wholeDigits;
		$fraction = isset($matches[3]) ? (int)str_pad($matches[3], 2, '0', STR_PAD_RIGHT) : 0;
		$cents = ($whole * 100) + $fraction;
		if ($cents <= 0 || $cents > 9999999999) {
			return null;
		}

		return $sign * $cents;
	}

	private function parseBulkImportLookupName(mixed $value, ?bool &$valid = null): string {
		if ($value === null) {
			$valid = true;
			return '';
		}
		if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || str_contains($value, "\u{FFFD}") || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
			$valid = false;
			return '';
		}

		$normalized = trim((string)preg_replace('/\s+/u', ' ', $value));
		if (mb_strlen($normalized) > 128) {
			$valid = false;
			return '';
		}

		$valid = true;
		return $normalized;
	}

	private function parseBulkImportDescription(mixed $value, ?bool &$valid = null): string {
		if ($value === null) {
			$valid = true;
			return '';
		}
		if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || str_contains($value, "\u{FFFD}") || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) {
			$valid = false;
			return '';
		}

		$normalized = trim($value);
		if (mb_strlen($normalized) > 512) {
			$valid = false;
			return '';
		}

		$valid = true;
		return $normalized;
	}

	private function parseBulkImportLabelFlag(mixed $value): ?bool {
		if ($value === 0 || $value === false || $value === '0') {
			return false;
		}
		if ($value === 1 || $value === true || $value === '1') {
			return true;
		}

		return null;
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 60)]
	public function update(
		int $id,
		string $type = 'expense',
		float $amount = 0,
		?string $description = '',
		int $date = 0,
		string $currency = 'EUR',
		?int $projectId = null,
		?int $categoryId = null,
		?int $paymentPartnerId = null,
		?string $recurrenceInterval = null,
		?int $recurrenceMultiplier = null,
		?int $recurrenceNextDate = null,
		?int $recurrenceEndDate = null,
		bool $isSubscription = false,
		bool $isFixedCost = false,
		bool $isChildRelated = false,
		bool $isImportant = false,
		bool $needsReview = false,
		bool $isTaxRelevant = false,
		?int $reminderDate = null,
		bool $reminderNotified = false,
		?string $reminderText = null,
		?string $userId = null,
		?string $splitMode = null,
		?string $splitUserId = null,
		?bool $isInsurance = null,
		?array $reminderDetails = null
	): DataResponse {
			try {
				if ($error = $this->authErrorResponse()) {
					return $error;
				}

				if ($validationError = $this->validatePositiveId($id)) {
					return $validationError;
				}

			$entry = $this->entryVisibleInActiveWorkspace($id);
			if (!$entry) {
				return $this->errorResponse('Payment not found', Http::STATUS_NOT_FOUND);
			}
			if ($entry['is_settled']) {
				return $this->errorResponse('Settled payments cannot be edited', Http::STATUS_FORBIDDEN);
			}
			if (!empty($entry['is_locked'])) {
				return $this->errorResponse('This personal payment is controlled by an open shared payment.', Http::STATUS_CONFLICT);
			}
			// Hiding reminders must not clear or reschedule existing reminders when editing payments.
			$remindersEnabled = $this->config->getUserValue((string)$this->userId, 'cobudget', 'enable_reminders', 'yes') === 'yes';
			if (!$remindersEnabled) {
				$reminderDate = isset($entry['reminder_date']) ? (int)$entry['reminder_date'] : null;
				$reminderText = $entry['reminder_text'];
				$reminderNotified = (bool)$entry['reminder_notified'];
				$reminderDetails = null;
			}
			$currentWorkspaceId = (int)$entry['workspace_id'];
			$oldEntryKind = (string)($entry['entry_kind'] ?? (empty($entry['project_id']) ? 'personal' : 'shared'));
			$oldProjectId = empty($entry['project_id']) ? null : (int)$entry['project_id'];
			$isReleasedPersonal = $oldEntryKind === 'personal'
				&& empty($entry['is_locked'])
				&& (!empty($entry['settlement_id']) || !empty($entry['settled_at']));
			if ($isReleasedPersonal && $projectId !== $oldProjectId) {
				return $this->errorResponse('A released personal payment cannot be moved to another area.', Http::STATUS_CONFLICT);
			}
			if ($isReleasedPersonal) {
				$userId = (string)$entry['user_id'];
				$splitMode = 'single_user';
				$splitUserId = (string)$entry['user_id'];
			}

			if ((($entry['type'] ?? 'expense') === 'transfer') !== ($type === 'transfer')) {
				return $this->errorResponse('Internal payments cannot change payment type.', Http::STATUS_BAD_REQUEST);
			}
			if ($type === 'transfer') {
				$categoryId = null;
				$paymentPartnerId = null;
				$splitMode = 'single_user';
			}

			$amountCents = null;
			if ($validationError = $this->validateEntryPayload($type, $amount, $date, $description, $currency, $projectId, $categoryId, $paymentPartnerId, $recurrenceInterval, $recurrenceMultiplier, $recurrenceNextDate, $recurrenceEndDate, $reminderDate, $reminderText, $amountCents, allowTransfer: true)) {
				return $validationError;
			}
			if ($validationError = $this->validateSplitMode($splitMode)) {
				return $validationError;
			}
			if ($type === 'transfer') {
				if ($projectId === null || !$this->projectUsesSharedEntries($projectId)) {
					return $this->errorResponse('Internal payments are only available in shared areas.', Http::STATUS_BAD_REQUEST);
				}
				if ($this->normalizeSplitUserId($splitUserId) === null) {
					return $this->errorResponse('Sender and recipient must be different members.', Http::STATUS_BAD_REQUEST);
				}
			}
			$entryUserId = $userId;
			if ($validationError = $this->validateEntryUserId($projectId, $entryUserId, (string)($entry['user_id'] ?? ''))) {
				return $validationError;
			}
			if ($validationError = $this->validateProjectSplitUser($projectId, $splitMode, $splitUserId, $entryUserId)) {
				return $validationError;
			}
			if ($validationError = $this->validateActiveSplitTarget(
				$projectId,
				$splitMode,
				$splitUserId,
				$this->normalizeSplitMode($entry['split_mode'] ?? null) === 'single_user'
					? $this->entrySplitTargetUserId($entry)
					: null
			)) {
				return $validationError;
			}
			if ($type === 'transfer' && $splitUserId === $entryUserId) {
				return $this->errorResponse('Sender and recipient must be different members.', Http::STATUS_BAD_REQUEST);
			}
			if ($type !== 'expense') {
				$isSubscription = false;
				$isFixedCost = false;
			}
			if ($type === 'transfer') {
				$isChildRelated = false;
				$isImportant = false;
				$needsReview = false;
				$isTaxRelevant = false;
				$isInsurance = false;
			}
			if ($oldEntryKind === 'shared' && ($projectId === null || $oldProjectId !== $projectId)) {
				return $this->errorResponse('An open shared payment cannot be moved to another area.', Http::STATUS_CONFLICT);
			}
			$targetEntryKind = $oldEntryKind === 'shared'
				? 'shared'
				: ($isReleasedPersonal ? 'personal' : ($this->projectUsesSharedEntries($projectId) ? 'shared' : 'personal'));
			$targetWorkspaceId = $targetEntryKind === 'shared' ? $this->workspaceIdForEntryScope($projectId) : $currentWorkspaceId;
			if ($targetWorkspaceId === null) {
				return $this->errorResponse('Area not found or not in the active workspace', Http::STATUS_FORBIDDEN);
			}
			if ($targetWorkspaceId !== $currentWorkspaceId) {
				return $this->errorResponse('The workspace of an existing payment cannot be changed', Http::STATUS_CONFLICT);
			}
			$workspaceId = $currentWorkspaceId;
			if (
				$oldProjectId !== $projectId
				&& (
					!$this->participantService->isActive((string)($entry['user_id'] ?? ''))
					|| (
						$this->normalizeSplitMode($entry['split_mode'] ?? null) === 'single_user'
						&& !$this->participantService->isActive($this->entrySplitTargetUserId($entry))
					)
				)
			) {
				return $this->errorResponse('Payments involving a former member cannot be moved to another area.', Http::STATUS_CONFLICT);
			}
			$updatedEntry = $entry;
			$updatedEntry['user_id'] = $entryUserId;
			$updatedEntry['project_id'] = $projectId;
			$updatedEntry['entry_kind'] = $targetEntryKind;
			$updatedEntry['workspace_id'] = $workspaceId;
			$updatedEntry['type'] = $type;
			$updatedEntry['amount'] = $this->centsToAmountString($amountCents);
			$updatedEntry['amount_cents'] = $amountCents;
			$updatedEntry['currency'] = $currency;
			$updatedEntry['date'] = $date;
			$updatedEntry['category_id'] = $categoryId;
			$updatedEntry['description'] = $description ?? '';
			$updatedEntry['payment_partner_id'] = $paymentPartnerId;
			$updatedEntry['split_mode'] = $splitMode;
			$updatedEntry['split_user_id'] = $splitUserId;
			$updatedEntry['recurrence_interval'] = $recurrenceInterval;
			$updatedEntry['recurrence_multiplier'] = $recurrenceMultiplier;
			$updatedEntry['recurrence_next_date'] = $recurrenceNextDate;
			$updatedEntry['recurrence_end_date'] = $recurrenceEndDate;
			$updatedEntry['is_subscription'] = $isSubscription;
			$updatedEntry['is_fixed_cost'] = $isFixedCost;
			$updatedEntry['is_child_related'] = $isChildRelated;
			$updatedEntry['is_important'] = $isImportant;
			$updatedEntry['needs_review'] = $needsReview;
			$updatedEntry['is_tax_relevant'] = $isTaxRelevant;
			$updatedEntry['is_insurance'] = $isInsurance ?? false;
			$updatedEntry['reminder_date'] = $reminderDate;
			$updatedEntry['reminder_notified'] = $reminderNotified;
			$updatedEntry['reminder_text'] = $reminderText;

			$reminderLocked = false;
			$this->db->beginTransaction();
			try {
				if ($reminderDetails !== null) {
					$this->reminderService->lockPaymentEdit((string)$this->userId);
					$reminderLocked = true;
					$reminderDraft = $this->reminderService->paymentDraft((string)$this->userId, $id, $reminderDetails);
				}
				$projectionEntriesBefore = $oldEntryKind === 'shared'
					? $this->entryProjectionService->personalEntriesForSource($id)
					: [];
				$historyContext = $this->newEntryHistoryContext();
				$qb = $this->db->getQueryBuilder();
				$qb->update('cobudget_entries')
				->set('user_id', $qb->createNamedParameter($entryUserId))
				->set('project_id', $qb->createNamedParameter($projectId, $projectId === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT))
				->set('entry_kind', $qb->createNamedParameter($targetEntryKind))
				->set('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT))
				->set('type', $qb->createNamedParameter($type))
				->set('amount', $qb->createNamedParameter($this->centsToAmountString($amountCents)))
				->set('amount_cents', $qb->createNamedParameter($amountCents, \PDO::PARAM_INT))
				->set('currency', $qb->createNamedParameter($currency))
				->set('date', $qb->createNamedParameter($date, \PDO::PARAM_INT))
				->set('category_id', $qb->createNamedParameter($categoryId, $categoryId === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT))
				->set('description', $qb->createNamedParameter($description ?? ''))
				->set('payment_partner_id', $qb->createNamedParameter($paymentPartnerId, $paymentPartnerId === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT))
				->set('split_mode', $qb->createNamedParameter($splitMode))
				->set('split_user_id', $qb->createNamedParameter($splitUserId, $splitUserId === null ? \PDO::PARAM_NULL : \PDO::PARAM_STR))
				->set('recurrence_interval', $qb->createNamedParameter($recurrenceInterval, $recurrenceInterval === null ? \PDO::PARAM_NULL : \PDO::PARAM_STR))
				->set('recurrence_multiplier', $qb->createNamedParameter($recurrenceMultiplier, $recurrenceMultiplier === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT))
				->set('recurrence_next_date', $qb->createNamedParameter($recurrenceNextDate, $recurrenceNextDate === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT))
				->set('recurrence_end_date', $qb->createNamedParameter($recurrenceEndDate, $recurrenceEndDate === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT))
				->set('is_subscription', $qb->createNamedParameter($isSubscription, \PDO::PARAM_BOOL))
				->set('is_fixed_cost', $qb->createNamedParameter($isFixedCost, \PDO::PARAM_BOOL))
				->set('is_child_related', $qb->createNamedParameter($isChildRelated, \PDO::PARAM_BOOL))
				->set('is_important', $qb->createNamedParameter($isImportant, \PDO::PARAM_BOOL))
				->set('needs_review', $qb->createNamedParameter($needsReview, \PDO::PARAM_BOOL))
				->set('is_tax_relevant', $qb->createNamedParameter($isTaxRelevant, \PDO::PARAM_BOOL))
				->set('is_insurance', $qb->createNamedParameter($isInsurance ?? false, \PDO::PARAM_BOOL))
				->set('planned_notified', $qb->createNamedParameter(($date > time() && $date !== (int)$entry['date'] && empty($entry['planned_delivery'])) ? false : (bool)($entry['planned_notified'] ?? true), \PDO::PARAM_BOOL))
				->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \PDO::PARAM_INT)))
				->andWhere($qb->expr()->eq('workspace_id', $qb->createNamedParameter($currentWorkspaceId, \PDO::PARAM_INT)));
				if ($remindersEnabled) {
					$qb
						->set('reminder_date', $qb->createNamedParameter($reminderDate, $reminderDate === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT))
						->set('reminder_notified', $qb->createNamedParameter($reminderNotified, \PDO::PARAM_BOOL))
						->set('reminder_text', $qb->createNamedParameter($reminderText, $reminderText === null ? \PDO::PARAM_NULL : \PDO::PARAM_STR));
				}
				$qb->executeStatement();
				if ($targetEntryKind !== 'shared' && $oldEntryKind === 'shared') {
					throw new \RuntimeException('Shared payments cannot be converted to personal payments.');
				}
				$this->recordEntryHistory($id, $workspaceId, $projectId, $entry, $updatedEntry, $historyContext);
				if ($type === 'transfer') {
					$this->hashtagService->deleteHashtagsForEntries([$id]);
				} else {
					$this->hashtagService->syncEntryHashtags($id, $workspaceId, $description ?? '');
				}

				if ($recurrenceInterval !== null) {
					$this->setEntryRecurrenceSeriesId($id, empty($entry['recurrence_series_id']) ? $id : (int)$entry['recurrence_series_id'], $workspaceId);
				}
				if ($reminderDetails !== null) $this->reminderService->savePaymentDetails((string)$this->userId, $id, $reminderDetails, $reminderDraft);
				if ($targetEntryKind === 'shared') {
					// Keep physical receipt projection after all rollback-capable metadata work.
					$this->entryProjectionService->syncSharedEntry($id);
					$this->recordPersonalProjectionHistories(
						$projectionEntriesBefore,
						$this->entryProjectionService->personalEntriesForSource($id),
						$historyContext
					);
				}
				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			} finally {
				if ($reminderLocked) $this->reminderService->unlockPaymentEdit((string)$this->userId);
			}
			$this->dataChangeService->publishForEntryChange($entry, $updatedEntry, ['entries', 'projects', 'analytics', 'budgets']);

				return new DataResponse(['status' => 'success']);
			} catch (\Throwable $e) {
			if ($reminderDetails !== null && $e instanceof \DomainException) return $this->errorResponse($this->l10n->t('The reminder has changed or already exists. Reload the overview.'), 409);
			if ($reminderDetails !== null && $e instanceof \InvalidArgumentException) return $this->errorResponse($this->l10n->t('Check the reminder fields. To reactivate, choose a future reminder time.'), 400);
			return $this->loggedErrorResponse($e);
		}
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	public function stopRecurrence(int $id): DataResponse {
			try {
				if ($error = $this->authErrorResponse()) {
					return $error;
				}

				if ($validationError = $this->validatePositiveId($id)) {
					return $validationError;
				}

				$entry = $this->entryVisibleInActiveWorkspace($id);

			if (!$entry) {
				return $this->errorResponse('Not found', Http::STATUS_NOT_FOUND);
			}
			if ($this->dbBool($entry['is_locked'] ?? false)) {
				return $this->errorResponse('This personal payment is controlled by an open shared payment.', Http::STATUS_CONFLICT);
			}
			$workspaceId = (int)$entry['workspace_id'];

			$updateQb = $this->db->getQueryBuilder();
			$updateQb->update('cobudget_entries')
				->set('recurrence_interval', $updateQb->createNamedParameter(null, \PDO::PARAM_NULL))
				->set('recurrence_multiplier', $updateQb->createNamedParameter(null, \PDO::PARAM_NULL))
				->set('recurrence_next_date', $updateQb->createNamedParameter(null, \PDO::PARAM_NULL))
				->set('recurrence_end_date', $updateQb->createNamedParameter(null, \PDO::PARAM_NULL))
				->where($updateQb->expr()->eq('id', $updateQb->createNamedParameter($id, \PDO::PARAM_INT)))
				->andWhere($updateQb->expr()->eq('workspace_id', $updateQb->createNamedParameter($workspaceId, \PDO::PARAM_INT)));
			$updateQb->executeStatement();
			$updatedEntry = $entry;
			$updatedEntry['recurrence_interval'] = null;
			$updatedEntry['recurrence_multiplier'] = null;
			$updatedEntry['recurrence_next_date'] = null;
			$updatedEntry['recurrence_end_date'] = null;
			$this->recordEntryHistory(
				$id,
				$workspaceId,
				empty($entry['project_id']) ? null : (int)$entry['project_id'],
				$entry,
				$updatedEntry
			);
			$this->dataChangeService->publishForEntry($entry, ['entries', 'projects', 'analytics', 'budgets']);

			return new DataResponse(['status' => 'success']);
		} catch (\Throwable $e) {
			return $this->loggedErrorResponse($e);
		}
	}

	#[NoAdminRequired]
	public function history(int $id): DataResponse {
		try {
			if ($error = $this->authErrorResponse()) {
				return $error;
			}

			if ($validationError = $this->validatePositiveId($id)) {
				return $validationError;
			}

			$entry = $this->entryVisibleInActiveWorkspace($id);
			if ($entry === null) {
				return $this->errorResponse('Payment not found', Http::STATUS_NOT_FOUND);
			}

			$qb = $this->db->getQueryBuilder();
			$qb->select('*')
				->from('cobudget_entry_history')
				->where($qb->expr()->eq('entry_id', $qb->createNamedParameter($id, \PDO::PARAM_INT)))
				->andWhere($qb->expr()->eq('workspace_id', $qb->createNamedParameter((int)$entry['workspace_id'], \PDO::PARAM_INT)))
				->orderBy('changed_at', 'DESC')
				->addOrderBy('id', 'DESC');
			$result = $qb->executeQuery();
			$rows = $result->fetchAll();
			$result->closeCursor();

			return new DataResponse([
				'history' => array_map(fn(array $row): array => $this->normalizeEntryHistoryRow($row), $rows),
			]);
		} catch (\Throwable $e) {
			return $this->loggedErrorResponse($e);
		}
	}

	#[NoAdminRequired]
	public function attachments(int $id): DataResponse {
		try {
			if ($error = $this->authErrorResponse()) {
				return $error;
			}
			if (!$this->receiptsEnabled()) {
				return $this->errorResponse('Receipts are disabled', Http::STATUS_FORBIDDEN);
			}

			if ($validationError = $this->validatePositiveId($id)) {
				return $validationError;
			}

			$entry = $this->entryVisibleInActiveWorkspace($id);
			if ($entry === null) {
				return $this->errorResponse('Payment not found', Http::STATUS_NOT_FOUND);
			}
			$workspaceId = (int)$entry['workspace_id'];

			return new DataResponse([
				'attachments' => $this->fetchEntryAttachments($id, (int)$workspaceId),
			]);
		} catch (\Throwable $e) {
			return $this->loggedErrorResponse($e);
		}
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	public function uploadAttachment(int $id): DataResponse {
		$createdFile = null;
		$attachmentStored = false;
		try {
			if ($error = $this->authErrorResponse()) {
				return $error;
			}
			if (!$this->receiptsEnabled()) {
				return $this->errorResponse('Receipts are disabled', Http::STATUS_FORBIDDEN);
			}

			if ($validationError = $this->validatePositiveId($id)) {
				return $validationError;
			}

			$entry = $this->entryVisibleInActiveWorkspace($id);
			if ($entry === null) {
				return $this->errorResponse('Payment not found', Http::STATUS_NOT_FOUND);
			}
			if ($attachmentMutationError = $this->attachmentMutationError($entry)) {
				return $attachmentMutationError;
			}
			$workspaceId = (int)$entry['workspace_id'];

			$upload = $this->request->getUploadedFile('file');
			if (!is_array($upload) || empty($upload['tmp_name'])) {
				return $this->errorResponse('No file uploaded', Http::STATUS_BAD_REQUEST);
			}

			$attachmentValidation = $this->validateUploadedAttachment($upload);
			if ($attachmentValidation['error'] instanceof DataResponse) {
				return $attachmentValidation['error'];
			}
			$detectedMimeType = (string)$attachmentValidation['mimeType'];

			$tmpPath = (string)$upload['tmp_name'];
			$content = file_get_contents($tmpPath);
			if ($content === false) {
				return $this->errorResponse('File could not be read', Http::STATUS_BAD_REQUEST);
			}

			$originalName = (string)($upload['name'] ?? 'beleg');
			$displayName = $this->sanitizeAttachmentFileName($originalName);
			$fileName = $this->uniqueAttachmentFileName($displayName, $id);
			$folderPath = $this->attachmentFolderPath((int)($entry['date'] ?? time()));
			$userFolder = $this->rootFolder->getUserFolder((string)$this->userId);
			$targetFolder = $this->ensureFolderPath($userFolder, $folderPath);
			$fileName = $this->resolveUniqueNameInFolder($targetFolder, $fileName);
			$createdFile = $targetFolder->newFile($fileName);
			$createdFile->putContent($content);

			$relativePath = trim($folderPath . '/' . $fileName, '/');
			$mimeType = $detectedMimeType;
			$fileSize = method_exists($createdFile, 'getSize') ? (int)$createdFile->getSize() : (int)($upload['size'] ?? strlen($content));
			$fileId = $createdFile->getId();

			$this->db->beginTransaction();
			try {
				$qb = $this->db->getQueryBuilder();
				$qb->insert('cobudget_entry_attachments')
					->values([
						'entry_id' => $qb->createNamedParameter($id, \PDO::PARAM_INT),
						'source_attachment_id' => $qb->createNamedParameter(null, \PDO::PARAM_NULL),
						'workspace_id' => $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT),
						'owner_user_id' => $qb->createNamedParameter($this->userId),
						'file_id' => $qb->createNamedParameter($fileId, \PDO::PARAM_INT),
						'file_path' => $qb->createNamedParameter($relativePath),
						'file_name' => $qb->createNamedParameter(mb_substr($displayName, 0, 255)),
						'mime_type' => $qb->createNamedParameter($mimeType !== '' ? mb_substr($mimeType, 0, 128) : null, $mimeType === '' ? \PDO::PARAM_NULL : \PDO::PARAM_STR),
						'file_size' => $qb->createNamedParameter($fileSize, \PDO::PARAM_INT),
						'created_at' => $qb->createNamedParameter(time(), \PDO::PARAM_INT),
					]);
				$qb->executeStatement();

				$attachmentId = (int)$this->db->lastInsertId('*PREFIX*cobudget_entry_attachments');
				$attachment = $this->fetchEntryAttachment($attachmentId, $id, (int)$workspaceId);
				if ($attachment === null) {
					throw new \RuntimeException('Receipt metadata could not be loaded after insert.');
				}
				if ((string)($entry['entry_kind'] ?? '') === 'shared') {
					$this->attachmentProjectionService->syncSharedEntry($id);
				}
				$this->db->commit();
				$attachmentStored = true;
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}
			$this->dataChangeService->publishForEntry($entry, ['entries']);

			return new DataResponse([
				'status' => 'success',
				'attachment' => $this->normalizeAttachmentRow($attachment),
			]);
		} catch (\Throwable $e) {
			if (!$attachmentStored && $createdFile instanceof File) {
				try {
					ReceiptFile::deleteFile($createdFile);
				} catch (\Throwable $cleanupError) {
					$this->logInternalException($cleanupError, 'Failed to remove receipt file after metadata rollback');
				}
			}
			return $this->loggedErrorResponse($e);
		}
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function downloadAttachment(int $id, int $attachmentId, ?int $workspaceId = null): Response {
		try {
			if ($error = $this->authErrorResponse()) {
				return $error;
			}
			if (!$this->receiptsEnabled()) {
				return $this->errorResponse('Receipts are disabled', Http::STATUS_FORBIDDEN);
			}

			if ($validationError = $this->validatePositiveId($id)) {
				return $validationError;
			}
			if ($validationError = $this->validatePositiveId($attachmentId)) {
				return $validationError;
			}
			if ($workspaceId !== null) {
				if ($validationError = $this->validatePositiveId($workspaceId, 'Invalid workspace id')) {
					return $validationError;
				}
			}

			$entry = $this->entryVisibleInActiveWorkspace($id);
			if ($entry === null) {
				return $this->errorResponse('Payment not found', Http::STATUS_NOT_FOUND);
			}
			$activeWorkspaceId = (int)$entry['workspace_id'];
			if ($workspaceId !== null && (int)$workspaceId !== $activeWorkspaceId) {
				return $this->errorResponse('Workspace not found or no permission', Http::STATUS_FORBIDDEN);
			}

			$attachment = $this->fetchEntryAttachment($attachmentId, $id, (int)$activeWorkspaceId);
			if ($attachment === null) {
				return $this->errorResponse('Receipt not found', Http::STATUS_NOT_FOUND);
			}

			$receipt = ReceiptFile::open($this->rootFolder, $attachment);
			if ($receipt === null) {
				return $this->errorResponse('Receipt file not found', Http::STATUS_NOT_FOUND);
			}
			$file = $receipt['file'];
			$rawMimeType = strtolower(trim((string)($attachment['mime_type'] ?: $file->getMimeType() ?: '')));
			$safeInline = $rawMimeType !== '' && $this->isSafeAttachmentMimeType($rawMimeType);
			if ($safeInline) {
				$headers = [
					'Content-Disposition' => "inline; filename*=UTF-8''" . rawurlencode($file->getName()),
					'Content-Type' => $rawMimeType,
					'Content-Length' => (string)$file->getSize(),
					'X-Content-Type-Options' => 'nosniff',
				];
			} else {
				$headers = [
					'Content-Disposition' => "attachment; filename*=UTF-8''" . rawurlencode($file->getName()),
					'Content-Type' => 'application/octet-stream',
					'Content-Length' => (string)$file->getSize(),
					'X-Content-Type-Options' => 'nosniff',
				];
			}
			$response = new StreamResponse($receipt['stream'], Http::STATUS_OK, $headers);
			$response->setETag($file->getEtag());
			$response->setLastModified((new \DateTime())->setTimestamp($file->getMTime()));
			return $response;
		} catch (\Throwable $e) {
			return $this->loggedErrorResponse($e);
		}
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	public function destroyAttachment(int $id, int $attachmentId): DataResponse {
		try {
			if ($error = $this->authErrorResponse()) {
				return $error;
			}
			if (!$this->receiptsEnabled()) {
				return $this->errorResponse('Receipts are disabled', Http::STATUS_FORBIDDEN);
			}

			if ($validationError = $this->validatePositiveId($id)) {
				return $validationError;
			}
			if ($validationError = $this->validatePositiveId($attachmentId)) {
				return $validationError;
			}

			$entry = $this->entryVisibleInActiveWorkspace($id);
			if ($entry === null) {
				return $this->errorResponse('Payment not found', Http::STATUS_NOT_FOUND);
			}
			if ($attachmentMutationError = $this->attachmentMutationError($entry)) {
				return $attachmentMutationError;
			}
			$workspaceId = (int)$entry['workspace_id'];

			$attachment = $this->fetchEntryAttachment($attachmentId, $id, (int)$workspaceId);
			if ($attachment === null) {
				return $this->errorResponse('Receipt not found', Http::STATUS_NOT_FOUND);
			}
			$ownerUserId = $this->attachmentOwnerUserId($attachment);
			if ($ownerUserId === null || $ownerUserId !== (string)$this->userId) {
				return $this->errorResponse('Only the receipt owner can delete this file', Http::STATUS_FORBIDDEN);
			}

			$this->db->beginTransaction();
			try {
				if ((string)($entry['entry_kind'] ?? '') === 'shared') {
					$this->attachmentProjectionService->deleteSourceAttachmentCopies($attachmentId);
				}
				$deleted = $this->deleteAttachmentRow($attachmentId, $id, (int)$workspaceId, $ownerUserId);
				if ($deleted < 1) {
					throw new \RuntimeException('Receipt metadata could not be deleted.');
				}
				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}

			$this->deleteAttachmentFileAfterCommit($attachment);
			$this->dataChangeService->publishForEntry($entry, ['entries']);

			return new DataResponse(['status' => 'success']);
		} catch (\Throwable $e) {
			return $this->loggedErrorResponse($e);
		}
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 60)]
	public function destroy(int $id): DataResponse {
			try {
				if ($error = $this->authErrorResponse()) {
					return $error;
				}

				if ($validationError = $this->validatePositiveId($id)) {
					return $validationError;
				}

			$entry = $this->entryVisibleInActiveWorkspace($id);
			if (!$entry) {
				return $this->errorResponse('Payment not found', Http::STATUS_NOT_FOUND);
			}

			if (!empty($entry['is_locked']) && !empty($entry['source_entry_id'])) {
				$id = (int)$entry['source_entry_id'];
				$entry = $this->entryVisibleInActiveWorkspace($id);
				if (!$entry) {
					return $this->errorResponse('Payment not found', Http::STATUS_NOT_FOUND);
				}
			}

			if (!empty($entry['is_settled'])) {
				return $this->errorResponse('Settled payments cannot be deleted', Http::STATUS_FORBIDDEN);
			}
			if ((string)($entry['entry_kind'] ?? 'personal') === 'shared' && !$this->canDeleteSharedEntry($entry)) {
				return $this->errorResponse('Only the payment creator or area admin can delete this shared payment.', Http::STATUS_FORBIDDEN);
			}
			if ((string)($entry['entry_kind'] ?? 'personal') !== 'shared' && (string)($entry['user_id'] ?? '') !== (string)$this->userId) {
				return $this->errorResponse('Payment not found', Http::STATUS_NOT_FOUND);
			}

			$this->db->beginTransaction();
			try {
				$entryIds = $this->entryProjectionService->prepareEntryDeletion([$id]);
				$attachments = $this->fetchEntryAttachmentsForEntries($entryIds);
				$this->deleteEntryAttachmentRowsForEntries($entryIds);
				$this->hashtagService->deleteHashtagsForEntries($entryIds);
				$this->deleteEntryHistoryForEntries($entryIds);
				$this->entryShareService->deleteForEntries($entryIds);
				$deleted = $this->deleteEntryRowsByIds($entryIds);
				if ($deleted !== count($entryIds)) {
					throw new \RuntimeException('Payment could not be deleted.');
				}
				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}

			$this->deleteEntryAttachmentFilesAfterCommit($attachments);
			$this->dataChangeService->publishForEntry($entry, ['entries', 'projects', 'analytics', 'budgets']);

			return new DataResponse(['status' => 'success']);
		} catch (\Throwable $e) {
			return $this->loggedErrorResponse($e);
		}
	}

	private function canDeleteVisibleEntry(array $entry): bool {
		if (!empty($entry['is_settled']) || !empty($entry['source_is_settled'])) {
			return false;
		}

		if (!empty($entry['is_locked'])) {
			$creatorId = trim((string)($entry['source_created_by'] ?? ''));
			$ownerId = trim((string)($entry['project_owner_id'] ?? ''));

			return ($creatorId !== '' && $creatorId === (string)$this->userId)
				|| ($ownerId !== '' && $ownerId === (string)$this->userId);
		}

		if ((string)($entry['entry_kind'] ?? 'personal') === 'shared') {
			return $this->canDeleteSharedEntry($entry);
		}

		return (string)($entry['user_id'] ?? '') === (string)$this->userId;
	}

	private function canDeleteSharedEntry(array $entry): bool {
		$creatorId = trim((string)($entry['created_by'] ?? ''));
		if ($creatorId === '') {
			$creatorId = trim((string)($entry['user_id'] ?? ''));
		}
		if ($creatorId !== '' && $creatorId === (string)$this->userId) {
			return true;
		}

		$projectId = (int)($entry['project_id'] ?? 0);

		return $projectId > 0 && $this->projectOwnerInActiveWorkspace($projectId);
	}

	private function fetchEntryAttachments(int $entryId, int $workspaceId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from('cobudget_entry_attachments')
			->where($qb->expr()->eq('entry_id', $qb->createNamedParameter($entryId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)))
			->orderBy('created_at', 'DESC')
			->addOrderBy('id', 'DESC');
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();

		return array_map(fn(array $row): array => $this->normalizeAttachmentRow($row), $rows);
	}

	private function fetchEntryAttachmentsForEntries(array $entryIds): array {
		$attachments = [];
		foreach (array_chunk($this->positiveEntryIds($entryIds), self::EXPORT_ATTACHMENT_CHUNK_SIZE) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')
				->from('cobudget_entry_attachments')
				->where($qb->expr()->in('entry_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->orderBy('created_at', 'DESC')
				->addOrderBy('id', 'DESC');
			$result = $qb->executeQuery();
			foreach ($result->fetchAll() as $row) {
				$attachments[] = $row;
			}
			$result->closeCursor();
		}

		return $attachments;
	}

	private function deleteEntryAttachmentRowsForEntries(array $entryIds): void {
		foreach (array_chunk($this->positiveEntryIds($entryIds), self::EXPORT_ATTACHMENT_CHUNK_SIZE) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete('cobudget_entry_attachments')
				->where($qb->expr()->in('entry_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			$qb->executeStatement();
		}
	}

	private function deleteEntryHistoryForEntries(array $entryIds): void {
		foreach (array_chunk($this->positiveEntryIds($entryIds), self::ENTRY_HISTORY_CHUNK_SIZE) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete('cobudget_entry_history')
				->where($qb->expr()->in('entry_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			$qb->executeStatement();
		}
	}

	private function deleteEntryRowsByIds(array $entryIds): int {
		$deleted = 0;
		foreach (array_chunk($this->positiveEntryIds($entryIds), 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete('cobudget_entries')
				->where($qb->expr()->in('id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
			$deleted += $qb->executeStatement();
		}

		return $deleted;
	}

	private function positiveEntryIds(array $entryIds): array {
		return array_values(array_unique(array_filter(
			array_map('intval', $entryIds),
			static fn(int $entryId): bool => $entryId > 0
		)));
	}

	private function receiptsEnabled(): bool {
		return $this->config->getUserValue((string)$this->userId, 'cobudget', 'enable_receipts', 'yes') === 'yes';
	}

	private function attachmentMutationError(array $entry): ?DataResponse {
		if (!empty($entry['is_locked'])) {
			return $this->errorResponse(
				'This receipt is controlled by an open shared payment.',
				Http::STATUS_CONFLICT
			);
		}
		if ((string)($entry['entry_kind'] ?? '') === 'shared' && !empty($entry['is_settled'])) {
			return $this->errorResponse(
				'Receipts of settled shared payments cannot be changed.',
				Http::STATUS_FORBIDDEN
			);
		}

		return null;
	}

	private function fetchEntryAttachment(int $attachmentId, int $entryId, int $workspaceId): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from('cobudget_entry_attachments')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($attachmentId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->eq('entry_id', $qb->createNamedParameter($entryId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)))
			->setMaxResults(1);
		$row = $qb->executeQuery()->fetch();

		return $row ?: null;
	}

	private function normalizeAttachmentRow(array $row): array {
		return [
			'id' => (int)$row['id'],
			'entry_id' => (int)$row['entry_id'],
			'file_name' => (string)$row['file_name'],
			'mime_type' => (string)($row['mime_type'] ?? ''),
			'file_size' => (int)($row['file_size'] ?? 0),
			'created_at' => (int)($row['created_at'] ?? 0),
			'owner_user_id' => (string)($row['owner_user_id'] ?? ''),
			'file_path' => (string)($row['file_path'] ?? ''),
		];
	}

	private function attachmentFolderPath(int $entryDate): string {
		$baseFolder = $this->normalizedReceiptStorageFolder(
			$this->config->getUserValue((string)$this->userId, 'cobudget', 'receipt_storage_folder', 'CoBudget/Belege')
		);
		$grouping = $this->config->getUserValue((string)$this->userId, 'cobudget', 'receipt_folder_grouping', 'year');
		$timestamp = $entryDate > 0 ? $entryDate : time();

		if ($grouping === 'year_month') {
			return trim($baseFolder . '/' . date('Y', $timestamp) . '/' . date('m', $timestamp), '/');
		}
		if ($grouping === 'year') {
			return trim($baseFolder . '/' . date('Y', $timestamp), '/');
		}

		return $baseFolder;
	}

	private function normalizedReceiptStorageFolder(string $folder): string {
		$folder = trim($folder);
		$folder = trim($folder, '/');

		if ($folder === '' || str_contains($folder, '\\') || preg_match('~(^|/)\.\.(/|$)~', $folder) === 1) {
			return 'CoBudget/Belege';
		}

		return $folder;
	}

	private function ensureFolderPath(Folder $root, string $relativePath): Folder {
		$current = $root;
		$segments = array_values(array_filter(explode('/', trim($relativePath, '/')), static fn(string $segment): bool => $segment !== ''));

		foreach ($segments as $segment) {
			if (!$current->nodeExists($segment)) {
				$current = $current->newFolder($segment);
				continue;
			}

			$node = $current->get($segment);
			if (!$node instanceof Folder) {
				throw new \RuntimeException('Receipt folder could not be created.');
			}
			$current = $node;
		}

		return $current;
	}

	private function sanitizeAttachmentFileName(string $fileName): string {
		$fileName = trim($fileName);
		$fileName = preg_replace('/[^\pL\pN._ -]+/u', '_', $fileName) ?? '';
		$fileName = trim($fileName, " ._\t\n\r\0\x0B");

		if ($fileName === '') {
			return 'beleg';
		}

		return mb_substr($fileName, 0, 120);
	}

	private function validateUploadedAttachment(array $upload): array {
		if (($upload['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
			return [
				'error' => $this->errorResponse('File could not be uploaded', Http::STATUS_BAD_REQUEST),
				'mimeType' => null,
			];
		}

		$tmpPath = (string)($upload['tmp_name'] ?? '');
		if ($tmpPath === '' || (!is_uploaded_file($tmpPath) && !is_file($tmpPath))) {
			return [
				'error' => $this->errorResponse('File could not be read', Http::STATUS_BAD_REQUEST),
				'mimeType' => null,
			];
		}

		$fileSize = (int)($upload['size'] ?? 0);
		if ($fileSize <= 0 && is_file($tmpPath)) {
			$actualSize = filesize($tmpPath);
			if ($actualSize !== false) {
				$fileSize = (int)$actualSize;
			}
		}

		if ($fileSize <= 0) {
			return [
				'error' => $this->errorResponse('File is empty', Http::STATUS_BAD_REQUEST),
				'mimeType' => null,
			];
		}

		if ($fileSize > $this->attachmentMaxSizeBytes()) {
			return [
				'error' => $this->errorResponse('File is too large', self::HTTP_PAYLOAD_TOO_LARGE),
				'mimeType' => null,
			];
		}

		$mimeType = $this->detectUploadedAttachmentMimeType($upload);
		$allowedMimeTypes = $this->allowedAttachmentMimeTypes();
		if (!array_key_exists($mimeType, $allowedMimeTypes)) {
			return [
				'error' => $this->errorResponse('File type is not allowed', self::HTTP_UNSUPPORTED_MEDIA_TYPE),
				'mimeType' => null,
			];
		}

		$extension = strtolower(pathinfo((string)($upload['name'] ?? ''), PATHINFO_EXTENSION));
		if ($extension === '' || !in_array($extension, $allowedMimeTypes[$mimeType], true)) {
			return [
				'error' => $this->errorResponse('File type is not allowed', self::HTTP_UNSUPPORTED_MEDIA_TYPE),
				'mimeType' => null,
			];
		}

		return [
			'error' => null,
			'mimeType' => $mimeType,
		];
	}

	private function attachmentMaxSizeBytes(): int {
		$value = $this->config->getSystemValue(self::ATTACHMENT_MAX_SIZE_CONFIG_KEY, self::DEFAULT_ATTACHMENT_MAX_SIZE_BYTES);
		$parsed = $this->parseByteSize($value);

		return $parsed > 0 ? $parsed : self::DEFAULT_ATTACHMENT_MAX_SIZE_BYTES;
	}

	private function parseByteSize(mixed $value): int {
		if (is_int($value)) {
			return $value;
		}
		if (is_float($value)) {
			return (int)$value;
		}
		if (!is_string($value)) {
			return 0;
		}

		$value = trim($value);
		if ($value === '') {
			return 0;
		}
		if (is_numeric($value)) {
			return (int)$value;
		}
		if (preg_match('/^(\d+(?:\.\d+)?)\s*([kmgt])b?$/i', $value, $matches) !== 1) {
			return 0;
		}

		$size = (float)$matches[1];
		$unit = strtolower($matches[2]);
		$multipliers = [
			'k' => 1024,
			'm' => 1024 ** 2,
			'g' => 1024 ** 3,
			't' => 1024 ** 4,
		];

		return (int)round($size * ($multipliers[$unit] ?? 1));
	}

	private function allowedAttachmentMimeTypes(): array {
		$configuredTypes = $this->config->getSystemValue(self::ATTACHMENT_ALLOWED_TYPES_CONFIG_KEY, null);
		$typeMap = $this->configuredAttachmentTypeMap($configuredTypes);
		if ($typeMap !== []) {
			return $typeMap;
		}

		$allowedMimeTypes = self::DEFAULT_ATTACHMENT_MIME_TYPES;
		$mimeFilter = $this->configList($this->config->getSystemValue(self::ATTACHMENT_ALLOWED_MIME_TYPES_CONFIG_KEY, null));
		if ($mimeFilter !== null) {
			$mimeFilter = array_values(array_filter(
				$mimeFilter,
				fn(string $mimeType): bool => $this->isSafeAttachmentMimeType($mimeType)
			));
			$allowedMimeTypes = array_intersect_key($allowedMimeTypes, array_flip($mimeFilter));
		}

		$extensionFilter = $this->configList($this->config->getSystemValue(self::ATTACHMENT_ALLOWED_EXTENSIONS_CONFIG_KEY, null));
		if ($extensionFilter !== null) {
			$extensionLookup = array_flip($extensionFilter);
			$allowedMimeTypes = array_map(
				static fn(array $extensions): array => array_values(array_filter(
					$extensions,
					static fn(string $extension): bool => isset($extensionLookup[$extension])
				)),
				$allowedMimeTypes
			);
			$allowedMimeTypes = array_filter($allowedMimeTypes, static fn(array $extensions): bool => $extensions !== []);
		}

		return $allowedMimeTypes !== [] ? $allowedMimeTypes : self::DEFAULT_ATTACHMENT_MIME_TYPES;
	}

	private function configuredAttachmentTypeMap(mixed $configuredTypes): array {
		if (!is_array($configuredTypes)) {
			return [];
		}

		$types = [];
		foreach ($configuredTypes as $mimeType => $extensions) {
			$mimeType = strtolower(trim((string)$mimeType));
			if (!$this->isSafeAttachmentMimeType($mimeType)) {
				continue;
			}

			$normalizedExtensions = $this->normalizeAttachmentExtensions($extensions);
			if ($normalizedExtensions === []) {
				continue;
			}

			$types[$mimeType] = $normalizedExtensions;
		}

		return $types;
	}

	private function configList(mixed $value): ?array {
		if ($value === null) {
			return null;
		}

		if (is_string($value)) {
			$value = preg_split('/[,\s]+/', $value) ?: [];
		}
		if (!is_array($value)) {
			return [];
		}

		$items = [];
		foreach ($value as $item) {
			$item = strtolower(trim((string)$item));
			if ($item !== '') {
				$items[] = ltrim($item, '.');
			}
		}

		return array_values(array_unique($items));
	}

	private function normalizeAttachmentExtensions(mixed $extensions): array {
		$extensions = $this->configList($extensions);
		if ($extensions === null) {
			return [];
		}

		return array_values(array_unique(array_filter(
			$extensions,
			static fn(string $extension): bool => preg_match('/^[a-z0-9]+$/', $extension) === 1
		)));
	}

	private function isValidMimeType(string $mimeType): bool {
		return preg_match('/^[a-z0-9.+-]+\/[a-z0-9.+-]+$/', $mimeType) === 1;
	}

	private function isSafeAttachmentMimeType(string $mimeType): bool {
		return $this->isValidMimeType($mimeType)
			&& !in_array($mimeType, self::BLOCKED_ATTACHMENT_MIME_TYPES, true);
	}

	private function detectUploadedAttachmentMimeType(array $upload): string {
		$tmpPath = (string)($upload['tmp_name'] ?? '');
		if ($tmpPath !== '' && is_file($tmpPath) && function_exists('finfo_open')) {
			$fileInfo = finfo_open(FILEINFO_MIME_TYPE);
			if ($fileInfo !== false) {
				$detected = finfo_file($fileInfo, $tmpPath);
				finfo_close($fileInfo);
				if (is_string($detected) && $detected !== '') {
					return strtolower($detected);
				}
			}
		}

		return strtolower(trim((string)($upload['type'] ?? 'application/octet-stream')));
	}

	private function uniqueAttachmentFileName(string $fileName, int $entryId): string {
		$timestamp = date('Ymd-His');
		$extension = '';
		$baseName = $fileName;
		$dotPos = strrpos($fileName, '.');
		if ($dotPos !== false && $dotPos > 0) {
			$baseName = substr($fileName, 0, $dotPos);
			$extension = substr($fileName, $dotPos);
		}

		return 'eintrag-' . $entryId . '-' . $timestamp . '-' . $baseName . $extension;
	}

	private function resolveUniqueNameInFolder(Folder $folder, string $fileName): string {
		if (!$folder->nodeExists($fileName)) {
			return $fileName;
		}

		$extension = '';
		$baseName = $fileName;
		$dotPos = strrpos($fileName, '.');
		if ($dotPos !== false && $dotPos > 0) {
			$baseName = substr($fileName, 0, $dotPos);
			$extension = substr($fileName, $dotPos);
		}

		for ($i = 2; $i < 1000; $i++) {
			$candidate = $baseName . '-' . $i . $extension;
			if (!$folder->nodeExists($candidate)) {
				return $candidate;
			}
		}

		return $baseName . '-' . time() . $extension;
	}

	private function attachmentOwnerUserId(array $attachment): ?string {
		$ownerUserId = trim((string)($attachment['owner_user_id'] ?? ''));

		return $ownerUserId !== '' ? $ownerUserId : null;
	}

	private function ownerWantsAttachmentFileDeletedWithEntry(array $attachment): bool {
		$ownerUserId = $this->attachmentOwnerUserId($attachment);
		if ($ownerUserId === null) {
			return false;
		}

		return $this->config->getUserValue($ownerUserId, 'cobudget', 'delete_receipts_with_entry', 'no') === 'yes';
	}

	private function deleteAttachmentRow(int $attachmentId, int $entryId, int $workspaceId, string $ownerUserId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('cobudget_entry_attachments')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($attachmentId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->eq('entry_id', $qb->createNamedParameter($entryId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->eq('owner_user_id', $qb->createNamedParameter($ownerUserId)));
		return $qb->executeStatement();
	}

	private function deleteEntryAttachmentRows(int $entryId, int $workspaceId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('cobudget_entry_attachments')
			->where($qb->expr()->eq('entry_id', $qb->createNamedParameter($entryId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)));
		$qb->executeStatement();
	}

	private function deleteAttachmentFileAfterCommit(array $attachment): void {
		try {
			ReceiptFile::delete($this->rootFolder, $attachment);
		} catch (\Throwable $e) {
			$this->logInternalException($e, 'Failed to remove receipt file after database commit');
		}
	}

	private function deleteEntryAttachmentFilesAfterCommit(array $attachments): void {
		foreach ($attachments as $attachment) {
			if ($this->ownerWantsAttachmentFileDeletedWithEntry($attachment)) {
				$this->deleteAttachmentFileAfterCommit($attachment);
			}
		}
	}

	private function recordEntryHistory(
		int $entryId,
		int $workspaceId,
		?int $projectId,
		array $oldEntry,
		array $newEntry,
		?array $context = null
	): void {
		$changes = [];
		foreach (self::ENTRY_HISTORY_FIELDS as $field) {
			$oldValue = $this->historyComparableValue($field, $oldEntry[$field] ?? null);
			$newValue = $this->historyComparableValue($field, $newEntry[$field] ?? null);
			if ($oldValue === $newValue) {
				continue;
			}

			$changes[] = [
				'field' => $field,
				'old_value' => $oldValue,
				'new_value' => $newValue,
				'old_display' => $this->historyDisplayValue($field, $oldValue, $oldEntry),
				'new_display' => $this->historyDisplayValue($field, $newValue, $newEntry),
			];
		}

		if ($changes === []) {
			return;
		}

		$context ??= $this->newEntryHistoryContext();

		foreach ($changes as $change) {
			$qb = $this->db->getQueryBuilder();
			$qb->insert('cobudget_entry_history')
				->values([
					'entry_id' => $qb->createNamedParameter($entryId, \PDO::PARAM_INT),
					'workspace_id' => $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT),
					'project_id' => $qb->createNamedParameter($projectId, $projectId === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
					'changed_by' => $qb->createNamedParameter($context['changed_by']),
					'changed_by_display_name' => $qb->createNamedParameter($context['changed_by_display_name']),
					'changed_at' => $qb->createNamedParameter($context['changed_at'], \PDO::PARAM_INT),
					'change_group' => $qb->createNamedParameter($context['change_group']),
					'field' => $qb->createNamedParameter($change['field']),
					'old_value' => $qb->createNamedParameter($change['old_value'], $change['old_value'] === null ? \PDO::PARAM_NULL : \PDO::PARAM_STR),
					'new_value' => $qb->createNamedParameter($change['new_value'], $change['new_value'] === null ? \PDO::PARAM_NULL : \PDO::PARAM_STR),
					'old_display' => $qb->createNamedParameter($change['old_display']),
					'new_display' => $qb->createNamedParameter($change['new_display']),
				]);
			$qb->executeStatement();
		}
	}

	/** @return array{changed_by: string, changed_by_display_name: string, changed_at: int, change_group: string} */
	private function newEntryHistoryContext(): array {
		try {
			$changeGroup = bin2hex(random_bytes(8));
		} catch (\Throwable $e) {
			$changeGroup = str_replace('.', '', uniqid('', true));
		}

		$changedBy = (string)$this->userId;

		return [
			'changed_by' => $changedBy,
			'changed_by_display_name' => $this->displayNameForUserId($changedBy),
			'changed_at' => time(),
			'change_group' => $changeGroup,
		];
	}

	private function recordPersonalProjectionHistories(array $before, array $after, array $context): void {
		foreach ($after as $userId => $newEntry) {
			$oldEntry = $before[$userId] ?? null;
			if ($oldEntry === null) {
				$oldEntry = $newEntry;
				$oldEntry['amount'] = '0.00';
				$oldEntry['amount_cents'] = 0;
			}

			$this->recordEntryHistory(
				(int)$newEntry['id'],
				(int)$newEntry['workspace_id'],
				empty($newEntry['project_id']) ? null : (int)$newEntry['project_id'],
				$oldEntry,
				$newEntry,
				$context
			);
		}
	}

	private function normalizeEntryHistoryRow(array $row): array {
		$changedAt = (int)($row['changed_at'] ?? 0);

		return [
			'id' => (int)($row['id'] ?? 0),
			'entry_id' => (int)($row['entry_id'] ?? 0),
			'workspace_id' => (int)($row['workspace_id'] ?? 0),
			'project_id' => empty($row['project_id']) ? null : (int)$row['project_id'],
			'changed_by' => (string)($row['changed_by'] ?? ''),
			'changed_by_display_name' => (string)($row['changed_by_display_name'] ?? $row['changed_by'] ?? ''),
			'changed_at' => $changedAt,
			'changed_at_display' => $changedAt > 0 ? date('d.m.Y H:i', $changedAt) : '-',
			'change_group' => (string)($row['change_group'] ?? ''),
			'field' => (string)($row['field'] ?? ''),
			'field_label' => $this->historyFieldLabel((string)($row['field'] ?? '')),
			'old_value' => $row['old_value'] ?? null,
			'new_value' => $row['new_value'] ?? null,
			'old_display' => (string)($row['old_display'] ?? '-'),
			'new_display' => (string)($row['new_display'] ?? '-'),
		];
	}

	private function deleteEntryHistory(int $entryId, int $workspaceId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('cobudget_entry_history')
			->where($qb->expr()->eq('entry_id', $qb->createNamedParameter($entryId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)));
		$qb->executeStatement();
	}

	private function historyComparableValue(string $field, $value): ?string {
		if (in_array($field, self::ENTRY_HISTORY_BOOLEAN_FIELDS, true)) {
			return $this->dbBool($value) ? '1' : '0';
		}

		if ($value === null || $value === '') {
			return null;
		}

		if (in_array($field, self::ENTRY_HISTORY_INTEGER_FIELDS, true)) {
			$intValue = (int)$value;
			return $intValue > 0 || $field === 'amount_cents' || $field === 'recurrence_multiplier' ? (string)$intValue : null;
		}

		if (in_array($field, self::ENTRY_HISTORY_STRING_FIELDS, true)) {
			$stringValue = trim((string)$value);
			return $stringValue === '' ? null : $stringValue;
		}

		return (string)$value;
	}

	private function historyDisplayValue(string $field, ?string $value, array $entry): string {
		if ($value === null || $value === '') {
			return '-';
		}

		if ($field === 'amount_cents') {
			$currency = trim((string)($entry['currency'] ?? 'EUR')) ?: 'EUR';
			return number_format(((int)$value) / 100, 2, ',', '.') . ' ' . $currency;
		}
		if ($field === 'type') {
			return match ($value) {
				'income' => $this->l10n->t('Income'),
				'transfer' => $this->l10n->t('Internal payment'),
				default => $this->l10n->t('Expense'),
			};
		}
		if ($field === 'split_mode') {
			return $this->normalizeSplitMode($value) === 'single_user'
				? $this->l10n->t('Assigned fully to the selected user')
				: $this->l10n->t('By area split');
		}
		if (in_array($field, self::ENTRY_HISTORY_BOOLEAN_FIELDS, true)) {
			return $value === '1' ? $this->l10n->t('Yes') : $this->l10n->t('No');
		}
		if (in_array($field, ['date', 'recurrence_end_date'], true)) {
			return $this->formatHistoryTimestamp($value);
		}
		if (in_array($field, ['recurrence_next_date', 'reminder_date'], true)) {
			return $this->formatHistoryTimestamp($value, true);
		}
		if ($field === 'category_id') {
			return $this->lookupHistoryName('cobudget_categories', (int)$value) ?? ('#' . $value);
		}
		if ($field === 'payment_partner_id') {
			return $this->lookupHistoryName('cobudget_payment_partners', (int)$value) ?? ('#' . $value);
		}
		if ($field === 'project_id') {
			return $this->lookupHistoryName('cobudget_projects', (int)$value) ?? ('#' . $value);
		}
		if ($field === 'user_id') {
			return $this->displayNameForUserId($value);
		}
		if ($field === 'split_user_id') {
			return $this->displayNameForUserId($value);
		}

		return $value;
	}

	private function historyFieldLabel(string $field): string {
		return match ($field) {
			'type' => $this->l10n->t('Type'),
			'amount_cents' => $this->l10n->t('Amount'),
			'currency' => $this->l10n->t('Currency'),
			'date' => $this->l10n->t('Date'),
			'category_id' => $this->l10n->t('Category'),
			'payment_partner_id' => $this->l10n->t('Payment partner'),
			'description' => $this->l10n->t('Description'),
			'project_id' => $this->l10n->t('Area'),
			'user_id' => $this->l10n->t('Paid/received by'),
			'split_mode' => $this->l10n->t('Split'),
			'split_user_id' => $this->l10n->t('Split target'),
			'recurrence_interval' => $this->l10n->t('Recurrence'),
			'recurrence_multiplier' => $this->l10n->t('Recurrence count'),
			'recurrence_next_date' => $this->l10n->t('Next recurrence'),
			'recurrence_end_date' => $this->l10n->t('Recurs until'),
			'is_subscription' => $this->l10n->t('Subscription'),
			'is_fixed_cost' => $this->l10n->t('Fixed costs'),
			'is_child_related' => $this->l10n->t('Children'),
			'is_important' => $this->l10n->t('Important'),
			'needs_review' => $this->l10n->t('Review'),
			'is_tax_relevant' => $this->l10n->t('Tax-relevant'),
			'is_insurance' => $this->l10n->t('Insurance'),
			'reminder_date' => $this->l10n->t('Reminder'),
			'reminder_text' => $this->l10n->t('Reminder text'),
			default => $field,
		};
	}

	private function displayNameForUserId(string $userId): string {
		$userId = trim($userId);
		if ($userId === '') {
			return '-';
		}

		return $this->participantService->displayName($userId);
	}

	private function lookupHistoryName(string $table, int $id): ?string {
		if ($id <= 0) {
			return null;
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('name')
			->from($table)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \PDO::PARAM_INT)))
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$name = $result->fetchOne();
		$result->closeCursor();

		return is_string($name) && $name !== '' ? $name : null;
	}

	private function formatHistoryTimestamp(?string $value, bool $includeTime = false): string {
		$timestamp = (int)($value ?? 0);
		if ($timestamp <= 0) {
			return '-';
		}

		return date($includeTime ? 'd.m.Y H:i' : 'd.m.Y', $timestamp);
	}

	private function setEntryRecurrenceSeriesId(int $entryId, int $seriesId, int $workspaceId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('cobudget_entries')
			->set('recurrence_series_id', $qb->createNamedParameter($seriesId, \PDO::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($entryId, \PDO::PARAM_INT)))
			->andWhere($qb->expr()->eq('workspace_id', $qb->createNamedParameter($workspaceId, \PDO::PARAM_INT)));
		$qb->executeStatement();
	}

	private function validateEntryUserId(?int $projectId, ?string &$entryUserId, ?string $currentEntryUserId = null): ?DataResponse {
		$entryUserId = trim((string)($entryUserId ?: $this->userId));
		if ($entryUserId === '') {
			return $this->errorResponse('User could not be determined', Http::STATUS_BAD_REQUEST);
		}

		if ($projectId === null) {
			$entryUserId = $this->userId;
			return null;
		}

		if (!$this->projectUserMemberInActiveWorkspace($projectId, $entryUserId)) {
			return $this->errorResponse('User is not a member of this area', Http::STATUS_FORBIDDEN);
		}
		if (!$this->participantService->isActive($entryUserId) && trim((string)$currentEntryUserId) !== $entryUserId) {
			return $this->errorResponse('A former or inactive member cannot be selected for a new payment.', Http::STATUS_BAD_REQUEST);
		}

		return null;
	}

	private function validateActiveSplitTarget(
		?int $projectId,
		string $splitMode,
		?string $splitUserId,
		?string $currentSplitUserId = null
	): ?DataResponse {
		if ($projectId === null || $this->normalizeSplitMode($splitMode) !== 'single_user') {
			return null;
		}

		$splitUserId = $this->normalizeSplitUserId($splitUserId);
		if ($splitUserId === null) {
			return null;
		}
		if (!$this->participantService->isActive($splitUserId) && $this->normalizeSplitUserId($currentSplitUserId) !== $splitUserId) {
			return $this->errorResponse('A former or inactive member cannot receive a new payment allocation.', Http::STATUS_BAD_REQUEST);
		}

		return null;
	}

	private function activeProjectMemberCount(?int $projectId): int {
		if ($projectId === null || $projectId <= 0) {
			return 0;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('user_id')
			->from('cobudget_members')
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, \PDO::PARAM_INT)));
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();

		$activeCount = 0;
		foreach ($rows as $row) {
			$memberId = trim((string)($row['user_id'] ?? ''));
			if ($memberId !== '' && $this->participantService->isActive($memberId)) {
				$activeCount++;
			}
		}

		return $activeCount;
	}
}
