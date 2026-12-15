<?php

declare(strict_types=1);

namespace CoBudget\Tests;

require_once __DIR__ . '/ApiV1Test.php';
require_once __DIR__ . '/BulkImportContractTest.php';
require_once dirname(__DIR__, 2) . '/lib/Service/AutoImportRules.php';
require_once dirname(__DIR__, 2) . '/lib/Service/ApiTokenService.php';
require_once dirname(__DIR__, 2) . '/lib/Service/RecurringPaymentService.php';
require_once dirname(__DIR__, 2) . '/lib/Controller/ProjectController.php';
require_once dirname(__DIR__, 2) . '/lib/Service/ProjectionGraphValidator.php';
require_once dirname(__DIR__, 2) . '/lib/Service/BackupService.php';
require_once dirname(__DIR__, 2) . '/lib/Service/UserResetService.php';

use CoBudget\Tests\Support\TestRunner;
use OCA\CoBudget\Exception\ApiV1HttpException;
use OCA\CoBudget\Controller\EntryController;
use OCA\CoBudget\Controller\ProjectController;
use OCA\CoBudget\Service\ApiTokenService;
use OCA\CoBudget\Service\ApiV1EntriesService;
use OCA\CoBudget\Service\AutoImportRules;
use OCA\CoBudget\Service\BackupService;
use OCA\CoBudget\Service\CalendarReminderService;
use OCA\CoBudget\Service\DataChangeService;
use OCA\CoBudget\Service\EmailNotificationService;
use OCA\CoBudget\Service\EntryAttachmentProjectionService;
use OCA\CoBudget\Service\EntryProjectionService;
use OCA\CoBudget\Service\EntryShareService;
use OCA\CoBudget\Service\HashtagService;
use OCA\CoBudget\Service\ParticipantService;
use OCA\CoBudget\Service\ProjectNotificationService;
use OCA\CoBudget\Service\ProjectionGraphValidator;
use OCA\CoBudget\Service\RecurringPaymentService;
use OCA\CoBudget\Service\ReminderService;
use OCA\CoBudget\Service\TalkNotificationService;
use OCA\CoBudget\Service\UserResetService;
use OCP\AppFramework\Http;

/**
 * @return array{
 *   db: BulkImportTestDatabase,
 *   config: BulkImportTestConfig,
 *   notifier: BulkImportTestNotificationSpy,
 *   entryController: \Closure,
 *   projectController: \Closure,
 *   notificationService: ProjectNotificationService,
 *   recurringService: RecurringPaymentService
 * }
 */
function makeInternalTransferHarness(): array {
	$db = new BulkImportTestDatabase();
	$db->pdo->exec('CREATE TABLE IF NOT EXISTS cobudget_entry_history (id INTEGER PRIMARY KEY AUTOINCREMENT, entry_id INTEGER, workspace_id INTEGER, project_id INTEGER, changed_by TEXT, changed_by_display_name TEXT, changed_at INTEGER, change_group TEXT, field TEXT, old_value TEXT, new_value TEXT, old_display TEXT, new_display TEXT)');
	$db->pdo->exec('CREATE TABLE IF NOT EXISTS cobudget_settlements (id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER, workspace_id INTEGER, created_by TEXT, created_at INTEGER, currency TEXT)');
	$db->pdo->exec('CREATE TABLE IF NOT EXISTS cobudget_settlement_balances (id INTEGER PRIMARY KEY AUTOINCREMENT, settlement_id INTEGER, user_id TEXT, display_name TEXT, paid_cents INTEGER, share_cents INTEGER, received_cents INTEGER, income_share_cents INTEGER, transfer_sent_cents INTEGER NOT NULL DEFAULT 0, transfer_received_cents INTEGER NOT NULL DEFAULT 0, balance_cents INTEGER, share_basis_points INTEGER)');
	$db->pdo->exec('CREATE TABLE IF NOT EXISTS cobudget_settlement_transfers (id INTEGER PRIMARY KEY AUTOINCREMENT, settlement_id INTEGER, from_user_id TEXT, from_display_name TEXT, to_user_id TEXT, to_display_name TEXT, amount_cents INTEGER)');
	$db->pdo->exec('CREATE TABLE IF NOT EXISTS cobudget_budget_goals (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id TEXT, workspace_id INTEGER, name TEXT, amount_cents INTEGER, period TEXT, mode TEXT, criteria_json TEXT)');
	$db->pdo->exec('CREATE TABLE IF NOT EXISTS cobudget_api_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id TEXT, project_mode TEXT, project_ids_json TEXT, allow_personal INTEGER, scopes_json TEXT, is_active INTEGER)');
	$db->pdo->exec("CREATE TABLE IF NOT EXISTS cobudget_import_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id TEXT, workspace_id INTEGER, project_id INTEGER, folder TEXT DEFAULT '', folder_id INTEGER DEFAULT 0, active_folder_id INTEGER, timezone TEXT DEFAULT 'UTC', interval_minutes INTEGER DEFAULT 5, notify_mode TEXT DEFAULT 'none', enabled INTEGER DEFAULT 0, last_message TEXT, last_error INTEGER, last_run INTEGER DEFAULT 0, next_run INTEGER DEFAULT 0, scan_from TEXT, report_after INTEGER DEFAULT 0, report_etag TEXT, scan_batch TEXT)");
	$db->pdo->exec('CREATE TABLE IF NOT EXISTS cobudget_import_files (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id TEXT, workspace_id INTEGER, project_id INTEGER, rule_id INTEGER, state TEXT, wait_message TEXT)');

	// Upgrade attachment table columns used by exportCsv if needed.
	foreach (['file_name TEXT', 'file_path TEXT', 'created_at INTEGER DEFAULT 0'] as $columnDef) {
		try {
			$db->pdo->exec('ALTER TABLE cobudget_entry_attachments ADD COLUMN ' . $columnDef);
		} catch (\Throwable) {
		}
	}

	$db->pdo->exec("INSERT INTO cobudget_workspaces (id, user_id, name, is_default, is_hidden, created_at) VALUES
		(1, 'alice', 'Basis', 1, 0, 1000),
		(2, 'bob', 'Basis', 1, 0, 1000),
		(3, 'carol', 'Basis', 1, 0, 1000)");
	// 10 = shared WG (alice, bob, carol), 11 = solo (alice only), 12 = archived shared (alice, bob), 13 = shared with former member (alice active, former:dave)
	$db->pdo->exec("INSERT INTO cobudget_projects (id, name, owner_id, workspace_id, is_archived, created_at) VALUES
		(10, 'WG', 'alice', 1, 0, 1000),
		(11, 'Solo', 'alice', 1, 0, 1000),
		(12, 'ArchivedWG', 'alice', 1, 1, 1000),
		(13, 'FormerWG', 'alice', 1, 0, 1000)");
	$db->pdo->exec("INSERT INTO cobudget_members (project_id, user_id, share_basis_points, personal_workspace_id) VALUES
		(10, 'alice', 3334, 1),
		(10, 'bob', 3333, 2),
		(10, 'carol', 3333, 3),
		(11, 'alice', 10000, 1),
		(12, 'alice', 5000, 1),
		(12, 'bob', 5000, 2),
		(13, 'alice', 5000, 1),
		(13, 'bob', 2500, 2),
		(13, 'former:dave', 2500, NULL)");
	$db->pdo->exec("INSERT INTO cobudget_deleted_users (tombstone_id, display_name) VALUES ('former:dave', 'Dave (ehemalig)')");
	$db->pdo->exec("INSERT INTO cobudget_categories (id, name, type, is_global, is_hidden, user_id, workspace_id, project_id) VALUES (50, 'Miete', 'expense', 0, 0, 'alice', 1, 10)");
	$db->pdo->exec("INSERT INTO cobudget_payment_partners (id, name, type, is_global, is_hidden, user_id, workspace_id, project_id) VALUES (60, 'Vermieter', 'expense', 0, 0, 'alice', 1, 10)");

	$config = new BulkImportTestConfig();
	foreach (['alice' => 1, 'bob' => 2, 'carol' => 3] as $uid => $wsId) {
		$config->userValues[$uid] = [
			'active_workspace_id' => (string)$wsId,
			'currency' => 'EUR',
			'timezone' => 'Europe/Berlin',
			'enable_projects' => 'yes',
			'enable_shared_projects' => 'yes',
			'enable_incomes' => 'yes',
			'enable_future_payments' => 'yes',
			'enable_important_payments' => 'yes',
			'enable_review_payments' => 'yes',
			'enable_fixed_costs' => 'yes',
			'enable_child_related' => 'yes',
			'enable_subscriptions' => 'yes',
			'enable_tax_relevant' => 'yes',
			'enable_insurance' => 'yes',
			'enable_reminders' => 'yes',
		];
	}

	$userManager = new BulkImportTestUserManager();
	$userManager->users['alice'] = new BulkImportTestUser('alice', 'Alice');
	$userManager->users['bob'] = new BulkImportTestUser('bob', 'Bob');
	$userManager->users['carol'] = new BulkImportTestUser('carol', 'Carol');

	$hashtags = new HashtagService($db);
	$shares = new EntryShareService($db);
	$participants = new ParticipantService($db, $userManager);
	$rootFolder = new BulkImportTestRootFolder();
	$attachments = new EntryAttachmentProjectionService($db, $rootFolder, $config, $participants);
	$projection = new EntryProjectionService($db, $shares, $hashtags, $attachments);
	$logger = new BulkImportTestLogger();
	$dataChange = new DataChangeService($db, $config, $logger, new BulkImportTestCalendarReminders());
	$notifier = new class extends ProjectNotificationService {
		/** @var array<int, array<int, mixed>> */
		public array $calls = [];
		public function __construct() {
		}
		public function notifyEntryCreated(
			int $projectId,
			int $workspaceId,
			int $entryId,
			string $actorUserId,
			string $entryUserId,
			string $type,
			int $amountCents,
			string $currency,
			string $description = '',
			string $transferRecipientUserId = '',
		): void {
			$this->calls[] = [$projectId, $workspaceId, $entryId, $actorUserId, $entryUserId, $type, $amountCents, $currency, $description, $transferRecipientUserId];
		}
		public function prepareSettlementNotifications(int $projectId, int $workspaceId, string $actorUserId): array {
			return [];
		}
		public function sendPreparedNotifications(array $payloads): void {
		}
	};
	$l10n = new BulkImportTestL10n();
	$reminderService = new BulkImportTestReminderService();
	$autoImportRules = new AutoImportRules($db, $rootFolder, new BulkImportTestLock());
	$apiTokens = new ApiTokenService($db, $config, $l10n, null, $logger);

	$ref = new \ReflectionClass(ProjectNotificationService::class);
	/** @var ProjectNotificationService $realNotificationService */
	$realNotificationService = $ref->newInstanceWithoutConstructor();
	foreach ([
		'db' => $db,
		'config' => $config,
		'entryShareService' => $shares,
		'participantService' => $participants,
		'logger' => $logger,
	] as $prop => $val) {
		$rp = $ref->getProperty($prop);
		$rp->setValue($realNotificationService, $val);
	}

	$entryController = static function (string $activeUserId = 'alice') use ($db, $userManager, $config, $hashtags, $shares, $projection, $attachments, $dataChange, $notifier, $participants, $rootFolder, $l10n, $reminderService): EntryController {
		$session = new BulkImportTestUserSession($userManager->users[$activeUserId] ?? null);
		return new EntryController(
			'cobudget',
			new BulkImportTestRequest(),
			$db,
			$session,
			$config,
			$hashtags,
			$shares,
			$projection,
			$attachments,
			$dataChange,
			$notifier,
			$participants,
			$rootFolder,
			$l10n,
			$reminderService,
		);
	};

	$projectController = static function (string $activeUserId = 'alice') use ($db, $userManager, $config, $shares, $projection, $dataChange, $notifier, $participants, $l10n, $autoImportRules, $apiTokens): ProjectController {
		$session = new BulkImportTestUserSession($userManager->users[$activeUserId] ?? null);
		return new ProjectController(
			'cobudget',
			new BulkImportTestRequest(),
			$db,
			$session,
			$userManager,
			$config,
			$shares,
			$projection,
			$dataChange,
			$notifier,
			$participants,
			$l10n,
			$autoImportRules,
			$apiTokens,
		);
	};

	$recurringService = new RecurringPaymentService($db, $logger, $hashtags, $projection, $shares, $dataChange);

	return [
		'db' => $db,
		'config' => $config,
		'notifier' => $notifier,
		'entryController' => $entryController,
		'projectController' => $projectController,
		'notificationService' => $realNotificationService,
		'recurringService' => $recurringService,
	];
}

return [
	'Internal transfer creation and update in shared area clears metadata, skips shares/projections and notifies recipient' => function (TestRunner $t): void {
		$h = makeInternalTransferHarness();
		$db = $h['db'];
		$aliceEntries = ($h['entryController'])('alice');

		$res = $aliceEntries->create(
			type: 'transfer',
			amount: 100.0,
			description: 'Monatliche Pauschale #ausgleich',
			date: 1765792800,
			currency: 'EUR',
			projectId: 10,
			categoryId: 50,
			paymentPartnerId: 60,
			recurrenceInterval: 'month',
			recurrenceMultiplier: 1,
			recurrenceNextDate: 1768456800,
			recurrenceEndDate: null,
			isSubscription: true,
			isFixedCost: true,
			isChildRelated: true,
			isImportant: true,
			needsReview: true,
			isTaxRelevant: true,
			reminderDate: 1766000000,
			reminderNotified: false,
			reminderText: 'Prüfen',
			recurrenceParentId: null,
			userId: 'bob',
			splitMode: 'project_shares',
			splitUserId: 'alice',
			isInsurance: true,
		);
		$t->assertSame(Http::STATUS_OK, $res->getStatus(), 'Shared transfer creation must succeed');
		$transferId = (int)($res->getData()['id'] ?? 0);
		$t->assertTrue($transferId > 0, 'Created transfer id must be positive');

		$row = $db->pdo->query("SELECT * FROM cobudget_entries WHERE id = {$transferId}")->fetch(\PDO::FETCH_ASSOC);
		$t->assertSame('shared', (string)$row['entry_kind'], 'Internal transfer is stored as a shared source entry');
		$t->assertSame('transfer', (string)$row['type'], 'Entry type must be transfer');
		$t->assertSame('bob', (string)$row['user_id'], 'Transfer sender must be bob');
		$t->assertSame('alice', (string)$row['split_user_id'], 'Transfer recipient must be alice');
		$t->assertSame('single_user', (string)$row['split_mode'], 'Transfer split_mode must be single_user');
		$t->assertSame(10000, (int)$row['amount_cents'], 'Transfer amount cents must be 10000');
		$t->assertSame(null, $row['category_id'], 'Category must be cleared on transfer');
		$t->assertSame(null, $row['payment_partner_id'], 'Payment partner must be cleared on transfer');
		$t->assertSame('month', (string)$row['recurrence_interval'], 'Recurrence schedule is preserved');
		$t->assertSame(1766000000, (int)$row['reminder_date'], 'Reminder date is preserved');
		foreach (['is_subscription', 'is_fixed_cost', 'is_child_related', 'is_important', 'needs_review', 'is_tax_relevant', 'is_insurance'] as $flag) {
			$t->assertSame(0, (int)$row[$flag], "Label {$flag} must be false on transfer");
		}

		$shareCount = (int)$db->pdo->query("SELECT COUNT(*) FROM cobudget_entry_shares WHERE entry_id = {$transferId}")->fetchColumn();
		$t->assertSame(0, $shareCount, 'Internal transfer must create zero cobudget_entry_shares rows');
		$projectionCount = (int)$db->pdo->query("SELECT COUNT(*) FROM cobudget_entries WHERE source_entry_id = {$transferId}")->fetchColumn();
		$t->assertSame(0, $projectionCount, 'Internal transfer must create zero personal projections');
		$hashtagCount = (int)$db->pdo->query("SELECT COUNT(*) FROM cobudget_entry_hashtags WHERE entry_id = {$transferId}")->fetchColumn();
		$t->assertSame(0, $hashtagCount, 'Internal transfer must not store hashtags');

		$t->assertSame(1, count($h['notifier']->calls), 'Project entry notification should fire once');
		$t->assertSame('alice', $h['notifier']->calls[0][9] ?? '', 'Notification receives recipient user ID');

		// Update transfer: keep description/participants editable without leaking metadata or projections.
		$updateRes = $aliceEntries->update(
			id: $transferId,
			type: 'transfer',
			amount: 120.0,
			description: 'Aktualisierte Pauschale',
			date: 1765792800,
			currency: 'EUR',
			projectId: 10,
			categoryId: 50,
			paymentPartnerId: 60,
			userId: 'carol',
			splitUserId: 'alice',
			isImportant: true,
		);
		$t->assertSame(Http::STATUS_OK, $updateRes->getStatus(), 'Updating a transfer must succeed');
		$updatedRow = $db->pdo->query("SELECT * FROM cobudget_entries WHERE id = {$transferId}")->fetch(\PDO::FETCH_ASSOC);
		$t->assertSame('carol', (string)$updatedRow['user_id'], 'Updated sender must be carol');
		$t->assertSame('alice', (string)$updatedRow['split_user_id'], 'Updated recipient must be alice');
		$t->assertSame(12000, (int)$updatedRow['amount_cents'], 'Updated amount cents must be 12000');
		$t->assertSame(null, $updatedRow['category_id'], 'Updated transfer keeps category null');
		$t->assertSame(0, (int)$updatedRow['is_important'], 'Updated transfer keeps labels false');
		$t->assertSame(0, (int)$db->pdo->query("SELECT COUNT(*) FROM cobudget_entry_shares WHERE entry_id = {$transferId}")->fetchColumn(), 'Updated transfer has 0 shares');
		$t->assertSame(0, (int)$db->pdo->query("SELECT COUNT(*) FROM cobudget_entries WHERE source_entry_id = {$transferId}")->fetchColumn(), 'Updated transfer has 0 projections');
	},

	'Internal transfer rejects invalid scopes, participants and type switching' => function (TestRunner $t): void {
		$h = makeInternalTransferHarness();
		$entries = ($h['entryController'])('alice');

		$personal = $entries->create(type: 'transfer', amount: 50.0, description: 'Bad', date: 1765792800, projectId: null, userId: 'alice', splitUserId: 'bob');
		$t->assertSame(Http::STATUS_BAD_REQUEST, $personal->getStatus(), 'Personal transfer must be rejected');

		$solo = $entries->create(type: 'transfer', amount: 50.0, description: 'Bad', date: 1765792800, projectId: 11, userId: 'alice', splitUserId: 'bob');
		$t->assertSame(Http::STATUS_BAD_REQUEST, $solo->getStatus(), 'Solo area transfer must be rejected');

		$sameUser = $entries->create(type: 'transfer', amount: 50.0, description: 'Bad', date: 1765792800, projectId: 10, userId: 'alice', splitUserId: 'alice');
		$t->assertSame(Http::STATUS_BAD_REQUEST, $sameUser->getStatus(), 'Same sender and recipient must be rejected');

		$nonMember = $entries->create(type: 'transfer', amount: 50.0, description: 'Bad', date: 1765792800, projectId: 10, userId: 'alice', splitUserId: 'stranger');
		$t->assertSame(Http::STATUS_FORBIDDEN, $nonMember->getStatus(), 'Non-member recipient must be rejected');

		$formerBlocked = $entries->create(type: 'transfer', amount: 50.0, description: 'Bad', date: 1765792800, projectId: 13, userId: 'alice', splitUserId: 'bob');
		$t->assertSame(Http::STATUS_CONFLICT, $formerBlocked->getStatus(), 'Area with former participant must block new transfer');

		$formerTarget = $entries->create(type: 'transfer', amount: 50.0, description: 'Bad', date: 1765792800, projectId: 13, userId: 'alice', splitUserId: 'former:dave');
		$t->assertSame(Http::STATUS_BAD_REQUEST, $formerTarget->getStatus(), 'Former participant cannot be selected as transfer recipient');

		$archived = $entries->create(type: 'transfer', amount: 50.0, description: 'Bad', date: 1765792800, projectId: 12, userId: 'alice', splitUserId: 'bob');
		$t->assertSame(Http::STATUS_CONFLICT, $archived->getStatus(), 'Archived area must block new transfer');

		// Type switch checks: expense -> transfer and transfer -> expense must be blocked.
		$expRes = $entries->create(type: 'expense', amount: 30.0, description: 'Groceries', date: 1765792800, projectId: 10, userId: 'alice', splitMode: 'project_shares');
		$expId = (int)$expRes->getData()['id'];
		$switchToTransfer = $entries->update(id: $expId, type: 'transfer', amount: 30.0, description: 'Groceries', date: 1765792800, projectId: 10, userId: 'alice', splitUserId: 'bob');
		$t->assertSame(Http::STATUS_BAD_REQUEST, $switchToTransfer->getStatus(), 'Switching expense to transfer must fail');

		$trRes = $entries->create(type: 'transfer', amount: 30.0, description: 'Advance', date: 1765792800, projectId: 10, userId: 'bob', splitUserId: 'alice');
		$trId = (int)$trRes->getData()['id'];
		$switchToExpense = $entries->update(id: $trId, type: 'expense', amount: 30.0, description: 'Advance', date: 1765792800, projectId: 10, userId: 'bob');
		$t->assertSame(Http::STATUS_BAD_REQUEST, $switchToExpense->getStatus(), 'Switching transfer to expense must fail');
	},

	'Area balances, settlement snapshots and notification openBalances align for three-member advance scenario' => function (TestRunner $t): void {
		$h = makeInternalTransferHarness();
		$entries = ($h['entryController'])('alice');
		$projects = ($h['projectController'])('alice');

		// Alice pays 300 EUR expense (100 EUR each for Alice/Bob/Carol: +200 / -100 / -100)
		$exp = $entries->create(type: 'expense', amount: 300.0, description: 'Groceries', date: 1765792800, projectId: 10, userId: 'alice', splitMode: 'project_shares');
		$t->assertSame(Http::STATUS_OK, $exp->getStatus(), 'Expense creation must succeed');
		// Bob sends 100 EUR internal payment to Alice -> Alice +100, Bob 0, Carol -100
		$tr = $entries->create(type: 'transfer', amount: 100.0, description: 'Pauschale Bob->Alice', date: 1765792900, projectId: 10, userId: 'bob', splitUserId: 'alice');
		$t->assertSame(Http::STATUS_OK, $tr->getStatus(), 'Transfer creation must succeed');

		$membersMethod = new \ReflectionMethod($projects, 'projectMembers');
		$members = $membersMethod->invoke($projects, 10);

		$snapshotMethod = new \ReflectionMethod($projects, 'calculateBalanceSnapshotCents');
		$snapshot = $snapshotMethod->invoke($projects, 10, 1, $members);
		$byUser = array_column($snapshot, null, 'userId');
		$t->assertSame(10000, (int)$byUser['alice']['balanceCents'], 'Alice balance must drop from +200 to +100');
		$t->assertSame(0, (int)$byUser['alice']['transferSentCents'], 'Alice sent 0 internally');
		$t->assertSame(10000, (int)$byUser['alice']['transferReceivedCents'], 'Alice received 10000 cents internally');
		$t->assertSame(0, (int)$byUser['bob']['balanceCents'], 'Bob balance must move from -100 to 0');
		$t->assertSame(10000, (int)$byUser['bob']['transferSentCents'], 'Bob sent 10000 cents internally');
		$t->assertSame(0, (int)$byUser['bob']['transferReceivedCents'], 'Bob received 0 internally');
		$t->assertSame(-10000, (int)$byUser['carol']['balanceCents'], 'Carol balance remains -100');
		$t->assertSame(0, array_sum(array_column($snapshot, 'balanceCents')), 'Net area balance sum must remain zero');

		// Check ProjectController::calculatePersonalBalance and openBalances match.
		$personalBalanceMethod = new \ReflectionMethod($projects, 'calculatePersonalBalance');
		$t->assertSame(100.0, $personalBalanceMethod->invoke($projects, 10, 1, 'alice', $members), 'Personal balance for alice matches');
		$t->assertSame(0.0, $personalBalanceMethod->invoke($projects, 10, 1, 'bob', $members), 'Personal balance for bob matches');
		$t->assertSame(-100.0, $personalBalanceMethod->invoke($projects, 10, 1, 'carol', $members), 'Personal balance for carol matches');

		$openBalancesMethod = new \ReflectionMethod($h['notificationService'], 'openBalances');
		$openBalances = $openBalancesMethod->invoke($h['notificationService'], 10, 1, ['alice', 'bob', 'carol']);
		$t->assertSame(10000, (int)$openBalances['alice'], 'Notification openBalances alice matches');
		$t->assertSame(0, (int)$openBalances['bob'], 'Notification openBalances bob matches');
		$t->assertSame(-10000, (int)$openBalances['carol'], 'Notification openBalances carol matches');
		$t->assertSame(30000, (int)$openBalances['_total'], 'Notification settlement total must exclude internal transfers');

		// Open settlement summary excludes transfer from expense total while counting it in entry_count.
		$summaryMethod = new \ReflectionMethod($projects, 'openSettlementSummary');
		$summary = $summaryMethod->invoke($projects, 10, 1);
		$t->assertSame(2, (int)$summary['entryCount'], 'openSettlementSummary entryCount includes transfer');
		$t->assertSame(30000, (int)$summary['totalCents'], 'openSettlementSummary totalCents must exclude internal transfers');

		// Settle persists transfer_sent_cents and transfer_received_cents and marks transfer settled.
		$settleRes = $projects->settle(10);
		$t->assertSame(Http::STATUS_OK, $settleRes->getStatus(), 'Settle must succeed');
		$settlementId = (int)($settleRes->getData()['settlement']['id'] ?? 0);
		$t->assertTrue($settlementId > 0, 'Created settlement id must be positive');
		$trSettled = (int)$h['db']->pdo->query('SELECT is_settled FROM cobudget_entries WHERE id = ' . (int)$tr->getData()['id'])->fetchColumn();
		$t->assertSame(1, $trSettled, 'Transfer must be marked settled');

		$loadBalancesMethod = new \ReflectionMethod($projects, 'loadSettlementBalances');
		$loaded = $loadBalancesMethod->invoke($projects, $settlementId);
		$loadedByUser = array_column($loaded, null, 'userId');
		$t->assertSame(10000, (int)$loadedByUser['bob']['transferSentCents'], 'Settlement snapshot stores bob transferSentCents');
		$t->assertSame(10000, (int)$loadedByUser['alice']['transferReceivedCents'], 'Settlement snapshot stores alice transferReceivedCents');
		$t->assertSame(100.0, (float)$loadedByUser['bob']['transferSent'], 'Settlement snapshot exposes bob transferSent');
		$t->assertSame(100.0, (float)$loadedByUser['alice']['transferReceived'], 'Settlement snapshot exposes alice transferReceived');
	},

	'ProjectionGraphValidator validates open and settled transfers and flags corrupt transfer graphs' => function (TestRunner $t): void {
		$baseTables = static fn (): array => [
			'cobudget_workspaces' => [
				['id' => 1, 'user_id' => 'alice'],
				['id' => 2, 'user_id' => 'bob'],
			],
			'cobudget_projects' => [
				['id' => 10, 'owner_id' => 'alice', 'workspace_id' => 1],
			],
			'cobudget_members' => [
				['id' => 20, 'project_id' => 10, 'user_id' => 'alice', 'personal_workspace_id' => 1],
				['id' => 21, 'project_id' => 10, 'user_id' => 'bob', 'personal_workspace_id' => 2],
			],
			'cobudget_entries' => [
				['id' => 100, 'user_id' => 'bob', 'split_user_id' => 'alice', 'split_mode' => 'single_user', 'type' => 'transfer', 'project_id' => 10, 'entry_kind' => 'shared', 'source_entry_id' => null, 'is_locked' => false, 'is_settled' => false, 'workspace_id' => 1, 'amount_cents' => 5000],
			],
			'cobudget_entry_shares' => [],
		];

		$t->assertSame([], ProjectionGraphValidator::validate($baseTables()), 'Valid open internal transfer passes graph validation');

		$settled = $baseTables();
		$settled['cobudget_entries'][0]['is_settled'] = true;
		$settled['cobudget_entries'][0]['user_id'] = 'former:bob';
		$t->assertSame([], ProjectionGraphValidator::validate($settled), 'Settled internal transfer preserves former participant safely');

		$withShares = $baseTables();
		$withShares['cobudget_entry_shares'][] = ['id' => 1, 'entry_id' => 100, 'user_id' => 'alice', 'share_basis_points' => 10000, 'amount_cents' => 5000, 'personal_entry_id' => null];
		$t->assertTrue(in_array('transfer_has_shares', array_column(ProjectionGraphValidator::validate($withShares), 'code'), true), 'transfer_has_shares must be reported');

		$sameParticipants = $baseTables();
		$sameParticipants['cobudget_entries'][0]['split_user_id'] = 'bob';
		$t->assertTrue(in_array('invalid_transfer_participants', array_column(ProjectionGraphValidator::validate($sameParticipants), 'code'), true), 'invalid_transfer_participants must be reported');

		$withProjection = $baseTables();
		$withProjection['cobudget_entries'][] = ['id' => 101, 'user_id' => 'bob', 'type' => 'transfer', 'project_id' => 10, 'entry_kind' => 'personal', 'source_entry_id' => 100, 'is_locked' => true, 'is_settled' => false, 'workspace_id' => 2, 'amount_cents' => 5000];
		$t->assertTrue(in_array('invalid_projection_source', array_column(ProjectionGraphValidator::validate($withProjection), 'code'), true), 'invalid_projection_source must be reported');
	},

	'RecurringPaymentService advances recurring transfers without shares and skips if recipient leaves' => function (TestRunner $t): void {
		$h = makeInternalTransferHarness();
		$db = $h['db'];
		$entries = ($h['entryController'])('alice');
		$now = time();
		$pastDue = $now - 3600;

		$res = $entries->create(
			type: 'transfer',
			amount: 50.0,
			description: 'Monatlicher Abschlag',
			date: $pastDue - 86400 * 30,
			currency: 'EUR',
			projectId: 10,
			recurrenceInterval: 'month',
			recurrenceMultiplier: 1,
			recurrenceNextDate: $pastDue,
			userId: 'bob',
			splitUserId: 'carol',
		);
		$t->assertSame(Http::STATUS_OK, $res->getStatus(), 'Recurring transfer creation must succeed');
		$sourceId = (int)$res->getData()['id'];

		$h['recurringService']->processDue($now);
		$generated = $db->pdo->query("SELECT * FROM cobudget_entries WHERE recurrence_parent_id = {$sourceId}")->fetch(\PDO::FETCH_ASSOC);
		$t->assertTrue(is_array($generated), 'Recurring transfer must generate its due occurrence');
		$t->assertSame('transfer', (string)$generated['type'], 'Generated occurrence keeps type transfer');
		$t->assertSame('shared', (string)$generated['entry_kind'], 'Generated occurrence is shared');
		$t->assertSame('bob', (string)$generated['user_id'], 'Generated occurrence keeps sender');
		$t->assertSame('carol', (string)$generated['split_user_id'], 'Generated occurrence keeps recipient');
		$t->assertSame(0, (int)$db->pdo->query('SELECT COUNT(*) FROM cobudget_entry_shares WHERE entry_id = ' . (int)$generated['id'])->fetchColumn(), 'Generated transfer has 0 shares');
		$t->assertSame(0, (int)$db->pdo->query('SELECT COUNT(*) FROM cobudget_entries WHERE source_entry_id = ' . (int)$generated['id'])->fetchColumn(), 'Generated transfer has 0 projections');

		// Remove recipient Carol and advance next_date back to due -> recurring must skip generation.
		$db->pdo->exec("DELETE FROM cobudget_members WHERE project_id = 10 AND user_id = 'carol'");
		$db->pdo->exec('UPDATE cobudget_entries SET recurrence_next_date = ' . ($now - 60) . ' WHERE id = ' . (int)$generated['id']);
		$beforeCount = (int)$db->pdo->query('SELECT COUNT(*) FROM cobudget_entries')->fetchColumn();
		$h['recurringService']->processDue($now);
		$afterCount = (int)$db->pdo->query('SELECT COUNT(*) FROM cobudget_entries')->fetchColumn();
		$t->assertSame($beforeCount, $afterCount, 'Recurring transfer must skip when recipient is no longer a member');
	},

	'BackupService and UserResetService exclude transfers from personal computations and default legacy settlement columns' => function (TestRunner $t): void {
		$backup = (new \ReflectionClass(BackupService::class))->newInstanceWithoutConstructor();
		$personalShare = new \ReflectionMethod(BackupService::class, 'personalImportEntryShareCents');
		$t->assertSame(
			null,
			$personalShare->invoke($backup, [
				'id' => 10,
				'type' => 'transfer',
				'amount_cents' => 10000,
				'project_id' => 10,
				'user_id' => 'bob',
				'split_mode' => 'single_user',
				'split_user_id' => 'alice',
			], 'alice', [10 => ['alice' => 5000, 'bob' => 5000]]),
			'Backup personal share calculation must ignore transfers even when single_user'
		);

		$remap = new \ReflectionMethod(BackupService::class, 'remapGeneratedRowReferences');
		$remapped = $remap->invoke($backup, 'cobudget_settlement_balances', [
			'id' => 1,
			'settlement_id' => 9,
			'user_id' => 'alice',
			'balance_cents' => 0,
		], ['cobudget_settlements' => [9 => 42]]);
		$t->assertSame(42, (int)$remapped['settlement_id'], 'Settlement ID must remap');
		$t->assertSame(0, (int)$remapped['transfer_sent_cents'], 'Legacy settlement balances restore defaults transfer_sent_cents to 0');
		$t->assertSame(0, (int)$remapped['transfer_received_cents'], 'Legacy settlement balances restore defaults transfer_received_cents to 0');

		$reset = (new \ReflectionClass(UserResetService::class))->newInstanceWithoutConstructor();
		$resetShare = new \ReflectionMethod(UserResetService::class, 'personalShareCentsForEntry');
		$resetRecipients = new \ReflectionMethod(UserResetService::class, 'recipientUserIdsForEntry');
		$transferEntry = [
			'id' => 10,
			'type' => 'transfer',
			'amount_cents' => 10000,
			'project_id' => 10,
			'user_id' => 'bob',
			'split_mode' => 'single_user',
			'split_user_id' => 'alice',
		];
		$t->assertSame(0, $resetShare->invoke($reset, $transferEntry, 'alice', [10 => ['alice' => 5000, 'bob' => 5000]]), 'UserResetService ignores personal share of transfers');
		$t->assertSame([], $resetRecipients->invoke($reset, $transferEntry, [10 => ['alice' => 5000, 'bob' => 5000]], 'alice'), 'UserResetService returns empty recipients for transfers');
	},

	'Area CSV export includes internal transfers with 0 personal share and excludes them from reports and API v1' => function (TestRunner $t): void {
		$h = makeInternalTransferHarness();
		$entries = ($h['entryController'])('alice');
		$res = $entries->create(type: 'transfer', amount: 80.0, description: 'Pauschale', date: 1765792800, projectId: 10, userId: 'bob', splitUserId: 'alice');
		$transferId = (int)$res->getData()['id'];

		$csvMethod = new \ReflectionMethod($entries, 'buildEntriesCsv');
		$row = $h['db']->pdo->query("SELECT e.*, p.name AS project_name FROM cobudget_entries e LEFT JOIN cobudget_projects p ON p.id = e.project_id WHERE e.id = {$transferId}")->fetch(\PDO::FETCH_ASSOC);
		$row['user_display_name'] = 'Bob';
		$row['split_user_display_name'] = 'Alice';
		$csv = $csvMethod->invoke($entries, [$row], [10 => ['alice' => 3334, 'bob' => 3333, 'carol' => 3333]]);
		$t->assertContains('Internal payment', $csv, 'CSV export includes Internal payment label');
		$t->assertContains(';transfer;80.00;8000;0.00;0;EUR;', $csv, 'CSV export shows full transfer amount and 0.00 personal share');
		$t->assertContains('Internal payment to Alice', $csv, 'CSV export identifies transfer recipient in Split column');

		// API v1 exclusion & rejection on Shared Home (project 12 in ApiV1TestDb).
		$apiDb = new ApiV1TestDb('sqlite::memory:');
		$apiConfig = new ApiV1TestConfig();
		$l10n = (new ApiV1TestL10nFactory())->get('cobudget');
		$logger = new ApiV1TestLogger();
		$rootFolder = new ApiV1TestRootFolder();
		$userManager = new ApiV1TestUserManager();
		$participants = new ParticipantService($apiDb, $userManager);
		$shares = new EntryShareService($apiDb);
		$hashtags = new HashtagService($apiDb);
		$attachments = new EntryAttachmentProjectionService($apiDb, $rootFolder, $apiConfig, $participants);
		$projections = new EntryProjectionService($apiDb, $shares, $hashtags, $attachments);
		$calendarReminders = new class extends CalendarReminderService {
			public function __construct() {}
			public function syncUser(string $userId): void {}
		};
		$dataChanges = new DataChangeService($apiDb, $apiConfig, $logger, $calendarReminders);
		$notifications = new class extends ProjectNotificationService {
			public function __construct() {}
			public function notifyEntryCreated(int $projectId, int $workspaceId, int $entryId, string $actorUserId, string $entryUserId, string $type, int $amountCents, string $currency, string $description = '', string $transferRecipientUserId = ''): void {}
		};
		$apiEntries = new ApiV1EntriesService($apiDb, $apiConfig, $hashtags, $shares, $projections, $participants, $dataChanges, $notifications, $rootFolder, $logger);

		$apiDb->pdo->exec("INSERT INTO cobudget_entries (id, user_id, created_by, project_id, entry_kind, type, amount, amount_cents, currency, date, description, split_mode, split_user_id, workspace_id) VALUES (500, 'alice', 'alice', 12, 'shared', 'transfer', '40.00', 4000, 'EUR', 1765792800, 'Secret transfer', 'single_user', 'bob', 3)");

		$ctx = [
			'user_id' => 'alice',
			'workspace_id' => 1,
			'timezone' => new \DateTimeZone('Europe/Berlin'),
			'l10n' => $l10n,
			'active_areas_by_id' => [
				12 => ['id' => 12, 'name' => 'Shared Home', 'color' => '#2b8a3e', 'is_shared' => true, 'has_former_member' => false, 'workspace_id' => 3],
			],
			'target_permissions' => [
				'personal' => ['read', 'create', 'write', 'delete'],
				'12' => ['read', 'create', 'write', 'delete'],
			],
		];
		$listed = $apiEntries->listEntries($ctx, ['project_id' => '12']);
		$t->assertSame([], $listed['entries'] ?? [], 'API v1 entries list must exclude internal transfers');

		$notFound = false;
		try {
			$apiEntries->getEntry($ctx, 500);
		} catch (ApiV1HttpException $e) {
			$notFound = $e->getStatusCode() === 404;
		}
		$t->assertTrue($notFound, 'API v1 get entry must return 404 for internal transfers');

		$badCreate = false;
		try {
			$apiEntries->createEntry($ctx, ['type' => 'transfer', 'amountCents' => 1000, 'areaId' => 12, 'date' => '2026-12-15']);
		} catch (ApiV1HttpException $e) {
			$badCreate = $e->getStatusCode() === 400;
		}
		$t->assertTrue($badCreate, 'API v1 create must reject type transfer');

		$apiDb->pdo->exec("INSERT INTO cobudget_entries (id, user_id, created_by, project_id, entry_kind, type, amount, amount_cents, currency, date, description, split_mode, workspace_id) VALUES (501, 'alice', 'alice', 12, 'shared', 'expense', '10.00', 1000, 'EUR', 1765792800, 'Editable expense', 'project_shares', 3)");
		$badUpdate = false;
		try {
			$apiEntries->updateEntry($ctx, 501, ['type' => 'transfer']);
		} catch (ApiV1HttpException $e) {
			$badUpdate = $e->getStatusCode() === 400;
		}
		$t->assertTrue($badUpdate, 'API v1 update must reject type transfer');
	},

	'Shared entry list filterAvailability exposes hasTransfers only when internal transfers exist in that scope' => function (TestRunner $t): void {
		$h = makeInternalTransferHarness();
		$entries = ($h['entryController'])('alice');
		$exp = $entries->create(type: 'expense', amount: 40.0, description: 'Brot', date: 1765792800, projectId: 10, userId: 'alice', splitMode: 'project_shares');
		$t->assertSame(Http::STATUS_OK, $exp->getStatus(), 'Expense creation must succeed');

		$scopeProp = new \ReflectionProperty($entries, 'entryScope');
		$excludeProp = new \ReflectionProperty($entries, 'excludeTransfersInQueries');
		$hasTransfersMethod = new \ReflectionMethod($entries, 'sharedAreaHasTransfers');
		$scopeProp->setValue($entries, 'shared');
		$excludeProp->setValue($entries, false);
		$t->assertSame(false, $hasTransfersMethod->invoke($entries, 1, 10, false, false), 'hasTransfers must be false when no internal payments exist in shared area');

		$tr = $entries->create(type: 'transfer', amount: 25.0, description: 'Ausgleich', date: 1765792900, projectId: 10, userId: 'bob', splitUserId: 'alice');
		$t->assertSame(Http::STATUS_OK, $tr->getStatus(), 'Transfer creation must succeed');

		$scopeProp->setValue($entries, 'shared');
		$t->assertSame(true, $hasTransfersMethod->invoke($entries, 1, 10, false, false), 'hasTransfers must be true once an internal transfer exists in shared area');
		$t->assertSame(false, $hasTransfersMethod->invoke($entries, 1, 10, true, false), 'hasTransfers for settled view stays false while transfer is open');

		$excludeProp->setValue($entries, true);
		$t->assertSame(false, $hasTransfersMethod->invoke($entries, 1, 10, false, false), 'hasTransfers must be false when report/excluded query flag is active');
		$excludeProp->setValue($entries, false);

		$scopeProp->setValue($entries, 'personal');
		$t->assertSame(false, $hasTransfersMethod->invoke($entries, 1, null, null, false), 'hasTransfers must remain false in personal scope');
	},
];
