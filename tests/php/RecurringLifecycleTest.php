<?php

declare(strict_types=1);

namespace CoBudget\Tests;

require_once __DIR__ . '/ApiV1Test.php';
require_once __DIR__ . '/BulkImportContractTest.php';
require_once dirname(__DIR__, 2) . '/lib/Service/AutoImportRules.php';
require_once dirname(__DIR__, 2) . '/lib/Service/RecurringPaymentService.php';
require_once dirname(__DIR__, 2) . '/lib/Controller/ProjectController.php';

use CoBudget\Tests\Support\TestRunner;
use OCA\CoBudget\Controller\ProjectController;
use OCA\CoBudget\Service\ApiTokenService;
use OCA\CoBudget\Service\AutoImportRules;
use OCA\CoBudget\Service\DataChangeService;
use OCA\CoBudget\Service\EntryAttachmentProjectionService;
use OCA\CoBudget\Service\EntryProjectionService;
use OCA\CoBudget\Service\EntryShareService;
use OCA\CoBudget\Service\HashtagService;
use OCA\CoBudget\Service\ParticipantService;
use OCA\CoBudget\Service\RecurringPaymentService;
use OCP\AppFramework\Http;

/** @return array{RecurringPaymentService, BulkImportTestDatabase, BulkImportTestLogger} */
function makeRecurringHarness(): array {
	$db = new BulkImportTestDatabase();
	$db->pdo->exec("INSERT INTO cobudget_workspaces (id, user_id, name, is_default, is_hidden, created_at) VALUES (1, 'alice', 'Basis', 1, 0, 1000), (2, 'bob', 'Basis', 1, 0, 1000)");
	$db->pdo->exec("INSERT INTO cobudget_projects (id, name, owner_id, workspace_id, is_archived, created_at) VALUES (10, 'Household', 'alice', 1, 0, 1000), (11, 'ArchivedShared', 'alice', 1, 1, 1000), (13, 'ArchivedSolo', 'alice', 1, 1, 1000)");
	$db->pdo->exec("INSERT INTO cobudget_members (project_id, user_id, share_basis_points, personal_workspace_id) VALUES (10, 'alice', 6000, 1), (10, 'bob', 4000, 2), (11, 'alice', 6000, 1), (11, 'bob', 4000, 2), (13, 'alice', 10000, 1)");

	$config = new BulkImportTestConfig();
	$userManager = new BulkImportTestUserManager();
	$userManager->users['alice'] = new BulkImportTestUser('alice', 'Alice');
	$userManager->users['bob'] = new BulkImportTestUser('bob', 'Bob');
	$userManager->users['carol'] = new BulkImportTestUser('carol', 'Carol');

	$hashtags = new HashtagService($db);
	$shares = new EntryShareService($db);
	$participants = new ParticipantService($db, $userManager);
	$attachments = new EntryAttachmentProjectionService($db, new BulkImportTestRootFolder(), $config, $participants);
	$projection = new EntryProjectionService($db, $shares, $hashtags, $attachments);
	$logger = new BulkImportTestLogger();
	$dataChange = new DataChangeService($db, $config, $logger, new BulkImportTestCalendarReminders());

	$service = new RecurringPaymentService($db, $logger, $hashtags, $projection, $shares, $dataChange);

	return [$service, $db, $logger];
}

/** @return array{ProjectController, BulkImportTestDatabase, BulkImportTestConfig} */
function makeProjectRemoveHarness(string $activeUserId = 'alice'): array {
	$db = new BulkImportTestDatabase();
	$db->pdo->exec('CREATE TABLE IF NOT EXISTS cobudget_api_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id TEXT, project_mode TEXT, project_ids_json TEXT, allow_personal INTEGER, scopes_json TEXT, is_active INTEGER)');
	$db->pdo->exec("CREATE TABLE IF NOT EXISTS cobudget_import_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id TEXT, workspace_id INTEGER, project_id INTEGER, folder TEXT DEFAULT '', folder_id INTEGER DEFAULT 0, active_folder_id INTEGER, timezone TEXT DEFAULT 'UTC', interval_minutes INTEGER DEFAULT 5, notify_mode TEXT DEFAULT 'none', enabled INTEGER DEFAULT 0, last_message TEXT, last_error INTEGER, last_run INTEGER DEFAULT 0, next_run INTEGER DEFAULT 0, scan_from TEXT, report_after INTEGER DEFAULT 0, report_etag TEXT, scan_batch TEXT)");
	$db->pdo->exec('CREATE TABLE IF NOT EXISTS cobudget_import_files (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id TEXT, workspace_id INTEGER, project_id INTEGER, rule_id INTEGER, state TEXT, wait_message TEXT)');
	$db->pdo->exec("INSERT INTO cobudget_workspaces (id, user_id, name, is_default, is_hidden, created_at) VALUES (1, 'alice', 'Basis', 1, 0, 1000), (2, 'bob', 'Basis', 1, 0, 1000)");
	$db->pdo->exec("INSERT INTO cobudget_projects (id, name, owner_id, workspace_id, is_archived, created_at) VALUES (10, 'Household', 'alice', 1, 0, 1000), (20, 'OtherShared', 'alice', 1, 0, 1000)");
	$db->pdo->exec("INSERT INTO cobudget_members (project_id, user_id, share_basis_points, personal_workspace_id) VALUES (10, 'alice', 6000, 1), (10, 'bob', 4000, 2), (20, 'alice', 5000, 1), (20, 'bob', 5000, 2)");

	$config = new BulkImportTestConfig();
	$config->userValues['alice'] = ['active_workspace_id' => '1'];
	$config->userValues['bob'] = ['active_workspace_id' => '2'];

	$userManager = new BulkImportTestUserManager();
	$userManager->users['alice'] = new BulkImportTestUser('alice', 'Alice');
	$userManager->users['bob'] = new BulkImportTestUser('bob', 'Bob');
	$session = new BulkImportTestUserSession($userManager->users[$activeUserId] ?? null);

	$hashtags = new HashtagService($db);
	$shares = new EntryShareService($db);
	$participants = new ParticipantService($db, $userManager);
	$rootFolder = new BulkImportTestRootFolder();
	$attachments = new EntryAttachmentProjectionService($db, $rootFolder, $config, $participants);
	$projection = new EntryProjectionService($db, $shares, $hashtags, $attachments);
	$logger = new BulkImportTestLogger();
	$dataChange = new DataChangeService($db, $config, $logger, new BulkImportTestCalendarReminders());
	$l10n = new BulkImportTestL10n();
	$notifier = new BulkImportTestNotificationSpy();
	$autoImportRules = new AutoImportRules($db, $rootFolder, new BulkImportTestLock());
	$apiTokens = new ApiTokenService($db, $config, $l10n, null, $logger);

	$controller = new ProjectController(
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

	return [$controller, $db, $config];
}

function insertRecurringEntry(
	BulkImportTestDatabase $db,
	array $overrides = [],
): int {
	$defaults = [
		'user_id' => 'alice',
		'created_by' => 'alice',
		'project_id' => 10,
		'entry_kind' => 'shared',
		'source_entry_id' => null,
		'is_locked' => 0,
		'type' => 'expense',
		'amount' => '100.00',
		'amount_cents' => 10000,
		'currency' => 'EUR',
		'date' => RecurringPaymentService::normalizeToRecurrenceTime(1758240000),
		'category_id' => null,
		'description' => 'Monthly rent',
		'payment_partner_id' => null,
		'split_mode' => 'project_shares',
		'split_user_id' => null,
		'is_settled' => 0,
		'recurrence_interval' => 'month',
		'recurrence_multiplier' => 1,
		'recurrence_next_date' => RecurringPaymentService::normalizeToRecurrenceTime(1760832000),
		'recurrence_end_date' => null,
		'workspace_id' => 1,
	];
	$row = array_merge($defaults, $overrides);
	$columns = array_keys($row);
	$placeholders = array_map(static fn (string $c): string => ':' . $c, $columns);
	$stmt = $db->pdo->prepare('INSERT INTO cobudget_entries (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $placeholders) . ')');
	foreach ($row as $col => $val) {
		$type = \PDO::PARAM_STR;
		if ($val === null) {
			$type = \PDO::PARAM_NULL;
		} elseif (is_int($val)) {
			$type = \PDO::PARAM_INT;
		}
		$stmt->bindValue(':' . $col, $val, $type);
	}
	$stmt->execute();

	return (int)$db->pdo->lastInsertId();
}

return [
	'Settled shared recurring entry in an active area keeps advancing' => function (TestRunner $t): void {
		[$service, $db, $logger] = makeRecurringHarness();
		$dueAt = RecurringPaymentService::normalizeToRecurrenceTime(1760832000);
		$headId = insertRecurringEntry($db, [
			'user_id' => 'alice',
			'project_id' => 10,
			'entry_kind' => 'shared',
			'is_settled' => 1,
			'settled_at' => $dueAt - 86400,
			'settlement_id' => 7,
			'recurrence_next_date' => $dueAt,
		]);

		$service->processDue($dueAt + 3600);
		$t->assertSame([], $logger->errors, 'Settled active series runs without logger errors');

		$oldHead = $db->pdo->query('SELECT * FROM cobudget_entries WHERE id = ' . $headId)->fetch(\PDO::FETCH_ASSOC);
		$t->assertSame(null, $oldHead['recurrence_interval'], 'Old settled head clears recurrence_interval after advancing');
		$t->assertSame(null, $oldHead['recurrence_next_date'], 'Old settled head clears recurrence_next_date after advancing');

		$newShared = $db->pdo->query("SELECT * FROM cobudget_entries WHERE entry_kind = 'shared' AND recurrence_parent_id = " . $headId)->fetch(\PDO::FETCH_ASSOC);
		$t->assertTrue($newShared !== false, 'New unsettled shared entry generated for active settled series');
		$t->assertSame(0, (int)$newShared['is_settled'], 'Newly generated shared occurrence starts unsettled');
		$t->assertSame('month', $newShared['recurrence_interval'], 'New head preserves recurrence_interval');

		$projections = $db->pdo->query('SELECT user_id, amount_cents, is_locked FROM cobudget_entries WHERE source_entry_id = ' . (int)$newShared['id'] . ' ORDER BY user_id ASC')->fetchAll(\PDO::FETCH_ASSOC);
		$t->assertSame(2, count($projections), 'New occurrence materializes locked personal projections for active members');
		$t->assertSame('alice', $projections[0]['user_id'], 'Alice receives projection');
		$t->assertSame('bob', $projections[1]['user_id'], 'Bob receives projection');
	},

	'Archived shared area skips due recurrences without erasing schedule metadata' => function (TestRunner $t): void {
		[$service, $db, $logger] = makeRecurringHarness();
		$dueAt = RecurringPaymentService::normalizeToRecurrenceTime(1760832000);
		$headId = insertRecurringEntry($db, [
			'project_id' => 11,
			'entry_kind' => 'shared',
			'is_settled' => 1,
			'recurrence_next_date' => $dueAt,
		]);

		$service->processDue($dueAt + 3600);
		$t->assertSame([], $logger->errors, 'Archived area skip emits no errors');
		$t->assertSame(1, (int)$db->pdo->query('SELECT COUNT(*) FROM cobudget_entries')->fetchColumn(), 'No new entries or projections inserted for archived shared area');

		$head = $db->pdo->query('SELECT recurrence_interval, recurrence_next_date FROM cobudget_entries WHERE id = ' . $headId)->fetch(\PDO::FETCH_ASSOC);
		$t->assertSame('month', $head['recurrence_interval'], 'Archived shared series keeps recurrence_interval intact');
		$t->assertSame($dueAt, (int)$head['recurrence_next_date'], 'Archived shared series keeps recurrence_next_date intact');
	},

	'Archived solo area skips personal recurrences while standalone personal series still advance' => function (TestRunner $t): void {
		[$service, $db, $logger] = makeRecurringHarness();
		$dueAt = RecurringPaymentService::normalizeToRecurrenceTime(1760832000);
		$archivedSoloId = insertRecurringEntry($db, [
			'project_id' => 13,
			'entry_kind' => 'personal',
			'description' => 'Solo archived',
			'recurrence_next_date' => $dueAt,
		]);
		$standaloneId = insertRecurringEntry($db, [
			'project_id' => null,
			'entry_kind' => 'personal',
			'description' => 'Standalone personal',
			'recurrence_next_date' => $dueAt,
		]);

		$service->processDue($dueAt + 3600);
		$t->assertSame([], $logger->errors, 'Personal recurrence run emits no errors');

		$archivedCount = (int)$db->pdo->query('SELECT COUNT(*) FROM cobudget_entries WHERE recurrence_parent_id = ' . $archivedSoloId)->fetchColumn();
		$t->assertSame(0, $archivedCount, 'Archived solo area entry does not advance');
		$standaloneChild = $db->pdo->query('SELECT * FROM cobudget_entries WHERE recurrence_parent_id = ' . $standaloneId)->fetch(\PDO::FETCH_ASSOC);
		$t->assertTrue($standaloneChild !== false, 'Standalone personal entry with NULL project_id still advances');
	},

	'Shared recurring entry with removed payer in cobudget_members is skipped' => function (TestRunner $t): void {
		[$service, $db, $logger] = makeRecurringHarness();
		$dueAt = RecurringPaymentService::normalizeToRecurrenceTime(1760832000);
		$headId = insertRecurringEntry($db, [
			'user_id' => 'carol',
			'created_by' => 'carol',
			'project_id' => 10,
			'entry_kind' => 'shared',
			'is_settled' => 1,
			'recurrence_next_date' => $dueAt,
		]);

		$service->processDue($dueAt + 3600);
		$t->assertSame([], $logger->errors, 'Non-member payer skip emits no errors');
		$t->assertSame(1, (int)$db->pdo->query('SELECT COUNT(*) FROM cobudget_entries')->fetchColumn(), 'No child entry or projection created when payer left the area');
		$head = $db->pdo->query('SELECT recurrence_interval FROM cobudget_entries WHERE id = ' . $headId)->fetch(\PDO::FETCH_ASSOC);
		$t->assertSame('month', $head['recurrence_interval'], 'Skipped head was not mutated');
	},

	'Shared recurring entry with single_user split targeting removed member is skipped' => function (TestRunner $t): void {
		[$service, $db, $logger] = makeRecurringHarness();
		$dueAt = RecurringPaymentService::normalizeToRecurrenceTime(1760832000);
		$headId = insertRecurringEntry($db, [
			'user_id' => 'alice',
			'project_id' => 10,
			'entry_kind' => 'shared',
			'split_mode' => 'single_user',
			'split_user_id' => 'carol',
			'is_settled' => 1,
			'recurrence_next_date' => $dueAt,
		]);

		$service->processDue($dueAt + 3600);
		$t->assertSame([], $logger->errors, 'Non-member split target skip emits no errors');
		$t->assertSame(1, (int)$db->pdo->query('SELECT COUNT(*) FROM cobudget_entries')->fetchColumn(), 'No child entry or locked projection created when single_user split target is not a member');
		$head = $db->pdo->query('SELECT recurrence_interval FROM cobudget_entries WHERE id = ' . $headId)->fetch(\PDO::FETCH_ASSOC);
		$t->assertSame('month', $head['recurrence_interval'], 'Skipped single_user head was not mutated');
	},

	'ProjectController::removeMember stops removed member shared recurrences without affecting other series or personal rows' => function (TestRunner $t): void {
		[$controller, $db, $config] = makeProjectRemoveHarness('alice');
		$dueAt = RecurringPaymentService::normalizeToRecurrenceTime(1760832000);

		$bobPayerShared = insertRecurringEntry($db, [
			'user_id' => 'bob',
			'project_id' => 10,
			'entry_kind' => 'shared',
			'is_settled' => 1,
			'recurrence_next_date' => $dueAt,
			'recurrence_end_date' => $dueAt + 86400 * 90,
		]);
		$bobSplitTargetShared = insertRecurringEntry($db, [
			'user_id' => 'alice',
			'project_id' => 10,
			'entry_kind' => 'shared',
			'split_mode' => 'single_user',
			'split_user_id' => 'bob',
			'is_settled' => 1,
			'recurrence_next_date' => $dueAt,
		]);
		$aliceActiveShared = insertRecurringEntry($db, [
			'user_id' => 'alice',
			'project_id' => 10,
			'entry_kind' => 'shared',
			'split_mode' => 'project_shares',
			'is_settled' => 1,
			'recurrence_next_date' => $dueAt,
		]);
		$bobDetachedPersonal = insertRecurringEntry($db, [
			'user_id' => 'bob',
			'project_id' => 10,
			'entry_kind' => 'personal',
			'is_settled' => 1,
			'is_locked' => 0,
			'recurrence_next_date' => $dueAt,
			'workspace_id' => 2,
		]);
		$bobOtherAreaShared = insertRecurringEntry($db, [
			'user_id' => 'bob',
			'project_id' => 20,
			'entry_kind' => 'shared',
			'is_settled' => 1,
			'recurrence_next_date' => $dueAt,
		]);

		$db->pdo->exec("INSERT INTO cobudget_import_rules (id, user_id, workspace_id, project_id, folder_id, active_folder_id, enabled) VALUES (1, 'bob', 2, 10, 501, 501, 1), (2, 'alice', 1, 10, 502, 502, 1), (3, 'bob', 2, 20, 503, 503, 1)");
		$db->pdo->exec("INSERT INTO cobudget_import_files (id, user_id, workspace_id, project_id, rule_id, state) VALUES (1, 'bob', 2, 10, 1, 'waiting'), (2, 'alice', 1, 10, 2, 'waiting')");

		$resp = $controller->removeMember(10, 'bob');
		$t->assertSame(Http::STATUS_OK, $resp->getStatus(), 'removeMember succeeds with HTTP 200; got ' . json_encode($resp->getData()));

		$remainingMember = $db->pdo->query("SELECT COUNT(*) FROM cobudget_members WHERE project_id = 10 AND user_id = 'bob'")->fetchColumn();
		$t->assertSame(0, (int)$remainingMember, 'Bob is removed from cobudget_members of area 10');

		foreach ([$bobPayerShared, $bobSplitTargetShared] as $stoppedId) {
			$row = $db->pdo->query('SELECT recurrence_interval, recurrence_multiplier, recurrence_next_date, recurrence_end_date FROM cobudget_entries WHERE id = ' . $stoppedId)->fetch(\PDO::FETCH_ASSOC);
			$t->assertSame(null, $row['recurrence_interval'], 'Removed member shared series #' . $stoppedId . ' clears recurrence_interval');
			$t->assertSame(null, $row['recurrence_multiplier'], 'Removed member shared series #' . $stoppedId . ' clears recurrence_multiplier');
			$t->assertSame(null, $row['recurrence_next_date'], 'Removed member shared series #' . $stoppedId . ' clears recurrence_next_date');
			$t->assertSame(null, $row['recurrence_end_date'], 'Removed member shared series #' . $stoppedId . ' clears recurrence_end_date');
		}

		$aliceRow = $db->pdo->query('SELECT recurrence_interval, recurrence_next_date FROM cobudget_entries WHERE id = ' . $aliceActiveShared)->fetch(\PDO::FETCH_ASSOC);
		$t->assertSame('month', $aliceRow['recurrence_interval'], 'Remaining owner shared recurring series stays active');
		$t->assertSame($dueAt, (int)$aliceRow['recurrence_next_date'], 'Remaining owner shared recurring next_date stays intact');

		$personalRow = $db->pdo->query('SELECT recurrence_interval, project_id FROM cobudget_entries WHERE id = ' . $bobDetachedPersonal)->fetch(\PDO::FETCH_ASSOC);
		$t->assertSame('month', $personalRow['recurrence_interval'], 'Personal recurring entry in area is untouched by stopMemberRecurrences');
		$t->assertSame(null, $personalRow['project_id'], 'Settled personal entry was detached cleanly by detachSettledMember');

		$otherAreaRow = $db->pdo->query('SELECT recurrence_interval FROM cobudget_entries WHERE id = ' . $bobOtherAreaShared)->fetch(\PDO::FETCH_ASSOC);
		$t->assertSame('month', $otherAreaRow['recurrence_interval'], 'Bob recurring series in unrelated area 20 stays active');

		$t->assertSame(0, (int)$db->pdo->query("SELECT COUNT(*) FROM cobudget_import_rules WHERE project_id = 10 AND user_id = 'bob'")->fetchColumn(), 'Removed member auto-import rule for area 10 is deleted');
		$t->assertSame(0, (int)$db->pdo->query("SELECT COUNT(*) FROM cobudget_import_files WHERE project_id = 10 AND user_id = 'bob'")->fetchColumn(), 'Removed member auto-import files for area 10 are deleted');
		$t->assertSame(1, (int)$db->pdo->query("SELECT COUNT(*) FROM cobudget_import_rules WHERE project_id = 10 AND user_id = 'alice'")->fetchColumn(), 'Owner auto-import rule for area 10 remains intact');
		$t->assertSame(1, (int)$db->pdo->query("SELECT COUNT(*) FROM cobudget_import_files WHERE project_id = 10 AND user_id = 'alice'")->fetchColumn(), 'Owner auto-import files for area 10 remain intact');
		$t->assertSame(1, (int)$db->pdo->query("SELECT COUNT(*) FROM cobudget_import_rules WHERE project_id = 20 AND user_id = 'bob'")->fetchColumn(), 'Removed member auto-import rule for unrelated area 20 remains intact');

		$t->assertTrue(($config->userValues['bob']['data_revision'] ?? '') !== '', 'Removed member receives data revision update for projects & entries refresh');
	},
];
