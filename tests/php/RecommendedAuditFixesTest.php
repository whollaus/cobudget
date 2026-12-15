<?php

declare(strict_types=1);

namespace Sabre\VObject\Component {
	if (!class_exists(VCalendar::class, false)) {
		final class VCalendar {
			public function add(string $name, array $properties = []): object {
				return new class {
					public function add(string $name, array $properties = []): void {
					}
				};
			}

			public function serialize(): string {
				return "BEGIN:VCALENDAR\r\nEND:VCALENDAR\r\n";
			}
		}
	}
}

namespace CoBudget\Tests {

	require_once __DIR__ . '/ApiV1Test.php';
	require_once __DIR__ . '/BackgroundJobServiceTest.php';
	require_once __DIR__ . '/BulkImportContractTest.php';
	require_once __DIR__ . '/MasterDataControllerTest.php';
	require_once dirname(__DIR__, 2) . '/lib/Service/BackupService.php';
	require_once dirname(__DIR__, 2) . '/lib/Service/ReminderCalendarMerge.php';
	require_once dirname(__DIR__, 2) . '/lib/Service/ReminderCalendarBackend.php';
	require_once dirname(__DIR__, 2) . '/lib/Service/UserDeletionService.php';

	use CoBudget\Tests\Support\TestRunner;
	use OCA\CoBudget\Controller\EntryController;
	use OCA\CoBudget\Service\AppDataLock;
	use OCA\CoBudget\Service\BackupService;
	use OCA\CoBudget\Service\CalendarReminderService;
	use OCA\CoBudget\Service\ParticipantService;
	use OCA\CoBudget\Service\ReminderCalendarBackend;
	use OCA\CoBudget\Service\ReminderService;
	use OCA\CoBudget\Service\UserDeletionService;
	use OCP\AppFramework\Http;
	use OCP\Files\IRootFolder;
	use OCP\IURLGenerator;
	use OCP\Lock\ILockingProvider;

	function ensureAuditFixTables(BulkImportTestDatabase $db): void {
		$db->pdo->exec('CREATE TABLE IF NOT EXISTS cobudget_entry_history (id INTEGER PRIMARY KEY AUTOINCREMENT, entry_id INTEGER, workspace_id INTEGER, project_id INTEGER, changed_by TEXT, changed_by_display_name TEXT, changed_at INTEGER, change_group TEXT, field TEXT, old_value TEXT, new_value TEXT, old_display TEXT, new_display TEXT)');
		$db->pdo->exec("CREATE TABLE IF NOT EXISTS cobudget_reminders (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id TEXT, entry_id INTEGER, title TEXT, description TEXT DEFAULT '', remind_at INTEGER, due_date TEXT, labels TEXT DEFAULT '[]', keep_open INTEGER DEFAULT 0, completed_at INTEGER, archived_at INTEGER, dismissed INTEGER DEFAULT 0, notified INTEGER DEFAULT 0, email_notified INTEGER DEFAULT 0, entry_signature TEXT DEFAULT '', revision INTEGER DEFAULT 1)");
		$db->pdo->exec("CREATE TABLE IF NOT EXISTS cobudget_calendar_links (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id TEXT, entry_id INTEGER, reminder_id INTEGER, calendar_id TEXT, object_uri TEXT, event_uid TEXT, fingerprint TEXT DEFAULT '', sync_state TEXT)");
		$db->pdo->exec('CREATE TABLE IF NOT EXISTS preferences (userid TEXT NOT NULL, appid TEXT NOT NULL, configkey TEXT NOT NULL, configvalue TEXT, PRIMARY KEY (userid, appid, configkey))');
	}

	/** @return array{ReminderService, BulkImportTestDatabase, BulkImportTestConfig, BulkImportTestLogger, ParticipantService} */
	function makeReminderFixHarness(): array {
		$db = new BulkImportTestDatabase();
		ensureAuditFixTables($db);
		$db->pdo->exec("INSERT INTO cobudget_workspaces (id, user_id, name, is_default, is_hidden, created_at) VALUES (1, 'alice', 'Basis', 1, 0, 1000), (2, 'bob', 'Basis', 1, 0, 1000)");
		$db->pdo->exec("INSERT INTO cobudget_projects (id, name, owner_id, workspace_id, is_archived, created_at) VALUES (10, 'Household', 'alice', 1, 0, 1000)");
		$db->pdo->exec("INSERT INTO cobudget_members (project_id, user_id, share_basis_points, personal_workspace_id) VALUES (10, 'alice', 5000, 1), (10, 'bob', 5000, 2)");

		$config = new BulkImportTestConfig();
		$userManager = new BulkImportTestUserManager();
		$userManager->users['alice'] = new BulkImportTestUser('alice', 'Alice');
		$userManager->users['bob'] = new BulkImportTestUser('bob', 'Bob');
		$participants = new ParticipantService($db, $userManager);
		$locks = new BulkImportTestLock();
		$reminders = new ReminderService($db, $participants, $locks);
		$logger = new BulkImportTestLogger();

		return [$reminders, $db, $config, $logger, $participants];
	}

	function insertReminderEntryRow(BulkImportTestDatabase $db, array $overrides = []): int {
		$defaults = [
			'user_id' => 'alice',
			'created_by' => 'alice',
			'project_id' => 10,
			'entry_kind' => 'shared',
			'source_entry_id' => null,
			'is_locked' => 0,
			'type' => 'expense',
			'amount' => '50.00',
			'amount_cents' => 5000,
			'currency' => 'EUR',
			'date' => 1760832000,
			'category_id' => null,
			'description' => 'Shared bill',
			'payment_partner_id' => null,
			'split_mode' => 'project_shares',
			'split_user_id' => null,
			'is_settled' => 0,
			'settled_at' => null,
			'settlement_id' => null,
			'reminder_date' => null,
			'reminder_text' => null,
			'reminder_notified' => 0,
			'workspace_id' => 1,
		];
		$row = array_merge($defaults, $overrides);
		$cols = array_keys($row);
		$placeholders = array_map(static fn (string $c): string => ':' . $c, $cols);
		$stmt = $db->pdo->prepare('INSERT INTO cobudget_entries (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $placeholders) . ')');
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
		'EntryController::stopRecurrence returns HTTP 409 on locked personal projections without writing history' => function (TestRunner $t): void {
			[$alice, $db] = makeBulkImportHarness('alice');
			ensureAuditFixTables($db);
			$stmt = $db->pdo->prepare("INSERT INTO cobudget_entries (user_id, created_by, project_id, entry_kind, source_entry_id, is_locked, type, amount, amount_cents, currency, date, description, is_settled, recurrence_interval, recurrence_multiplier, recurrence_next_date, workspace_id) VALUES ('alice', 'alice', 10, 'personal', 999, 1, 'expense', '50.00', 5000, 'EUR', 1760832000, 'Locked projection', 0, 'month', 1, 1763510400, 1)");
			$stmt->execute();
			$lockedId = (int)$db->pdo->lastInsertId();

			$response = $alice->stopRecurrence($lockedId);
			$t->assertSame(Http::STATUS_CONFLICT, $response->getStatus(), 'Locked personal projection stopRecurrence returns HTTP 409');

			$row = $db->pdo->query('SELECT recurrence_interval, recurrence_next_date FROM cobudget_entries WHERE id = ' . $lockedId)->fetch(\PDO::FETCH_ASSOC);
			$t->assertSame('month', $row['recurrence_interval'], 'Blocked stopRecurrence leaves recurrence_interval unchanged');
			$t->assertSame(1763510400, (int)$row['recurrence_next_date'], 'Blocked stopRecurrence leaves recurrence_next_date unchanged');
			$t->assertSame(0, (int)$db->pdo->query('SELECT COUNT(*) FROM cobudget_entry_history')->fetchColumn(), 'Blocked stopRecurrence writes zero history rows');
		},

		'EntryController::stopRecurrence still allows stopping settled shared series in active areas' => function (TestRunner $t): void {
			[$alice, $db] = makeBulkImportHarness('alice');
			ensureAuditFixTables($db);
			$stmt = $db->pdo->prepare("INSERT INTO cobudget_entries (user_id, created_by, project_id, entry_kind, source_entry_id, is_locked, type, amount, amount_cents, currency, date, description, is_settled, recurrence_interval, recurrence_multiplier, recurrence_next_date, workspace_id) VALUES ('alice', 'alice', 10, 'shared', NULL, 0, 'expense', '100.00', 10000, 'EUR', 1760832000, 'Monthly rent', 1, 'month', 1, 1763510400, 1)");
			$stmt->execute();
			$settledSharedId = (int)$db->pdo->lastInsertId();

			$response = $alice->stopRecurrence($settledSharedId);
			$t->assertSame(Http::STATUS_OK, $response->getStatus(), 'Settled active shared series can still be stopped');

			$row = $db->pdo->query('SELECT recurrence_interval, recurrence_next_date FROM cobudget_entries WHERE id = ' . $settledSharedId)->fetch(\PDO::FETCH_ASSOC);
			$t->assertSame(null, $row['recurrence_interval'], 'Settled shared series recurrence_interval cleared');
			$t->assertSame(null, $row['recurrence_next_date'], 'Settled shared series recurrence_next_date cleared');
		},

		'BackupService::restoreBackup and restoreFullBackup do not acquire restore lock before archive validation fails' => function (TestRunner $t): void {
			$db = new BulkImportTestDatabase();
			ensureAuditFixTables($db);
			$userManager = new BulkImportTestUserManager();
			$userManager->users['alice'] = new BulkImportTestUser('alice', 'Alice');
			$userManager->users['emptyuser'] = new BulkImportTestUser('emptyuser', 'Empty');
			$groupManager = new MasterDataTestGroupManager(true);

			$lockConfig = new class implements \OCP\IConfig {
				public function getAppValue(string $appName, string $key, string $default = ''): string {
					return $default;
				}

				public function getSystemValueBool(string $key, bool $default = false): bool {
					return false;
				}
			};
			$appDataLock = new AppDataLock(new BulkImportTestLock(), $lockConfig);

			$service = (new \ReflectionClass(BackupService::class))->newInstanceWithoutConstructor();
			$assign = static function (string $prop, mixed $value) use ($service): void {
				$rp = new \ReflectionProperty(BackupService::class, $prop);
				$rp->setValue($service, $value);
			};
			$assign('db', $db);
			$assign('config', new BulkImportTestConfig());
			$assign('userManager', $userManager);
			$assign('groupManager', $groupManager);
			$assign('rootFolder', new class implements IRootFolder {
				public function getUserFolder(string $userId = ''): mixed {
					throw new \RuntimeException('Missing export file for pre-lock check');
				}
			});

			$prevResolver = \OCP\Server::$resolver ?? null;
			\OCP\Server::$resolver = static fn (string $cls): mixed => $cls === AppDataLock::class ? $appDataLock : null;
			try {
				// 1. Personal restore with non-empty target user (alice has row in cobudget_entries)
				$db->pdo->exec("INSERT INTO cobudget_entries (user_id, entry_kind, type, amount, amount_cents, currency, date, description, workspace_id) VALUES ('alice', 'personal', 'expense', '10.00', 1000, 'EUR', 1760832000, 'Existing', 1)");
				$threwNonEmpty = false;
				try {
					$service->restoreBackup('alice', 'cobudget-personal-export-20261210-120000.zip');
				} catch (\RuntimeException $e) {
					$threwNonEmpty = true;
				}
				$t->assertTrue($threwNonEmpty, 'Non-empty target user fails fast in restoreBackup');
				$t->assertSame(0, (int)$db->pdo->query('SELECT COUNT(*) FROM preferences')->fetchColumn(), 'No global restore lock created for non-empty target error');

				// 2. Personal restore with empty user failing while opening/reading archive
				$threwRead = false;
				try {
					$service->restoreBackup('emptyuser', 'cobudget-personal-export-20261210-120000.zip');
				} catch (\Throwable $e) {
					$threwRead = true;
				}
				$t->assertTrue($threwRead, 'Empty user archive read failure throws');
				$t->assertSame(0, (int)$db->pdo->query('SELECT COUNT(*) FROM preferences')->fetchColumn(), 'No global restore lock acquired before archive read completes');

				// 3. Full restore failing while opening/reading archive
				$threwFull = false;
				try {
					$service->restoreFullBackup('alice', 'cobudget-full-backup-20261210-120000.zip');
				} catch (\Throwable $e) {
					$threwFull = true;
				}
				$t->assertTrue($threwFull, 'Full backup archive read failure throws');
				$t->assertSame(0, (int)$db->pdo->query('SELECT COUNT(*) FROM preferences')->fetchColumn(), 'No global restore lock acquired before full archive validation completes');

				// 4. Direct acquireRestoreLock / releaseRestoreLock tracks active lock for shutdown recovery
				$acquire = new \ReflectionMethod(BackupService::class, 'acquireRestoreLock');
				$release = new \ReflectionMethod(BackupService::class, 'releaseRestoreLock');
				$activeProp = new \ReflectionProperty(BackupService::class, 'activeRestoreLock');
				$lockValue = $acquire->invoke($service);
				$t->assertTrue(is_string($lockValue) && $lockValue !== '', 'acquireRestoreLock inserts lock row');
				$t->assertSame($lockValue, $activeProp->getValue($service), 'acquireRestoreLock records activeRestoreLock for shutdown cleanup');
				$t->assertSame(1, (int)$db->pdo->query('SELECT COUNT(*) FROM preferences')->fetchColumn(), 'preferences holds active restore lock');
				$release->invoke($service, $lockValue);
				$t->assertSame(null, $activeProp->getValue($service), 'releaseRestoreLock clears activeRestoreLock');
				$t->assertSame(0, (int)$db->pdo->query('SELECT COUNT(*) FROM preferences')->fetchColumn(), 'releaseRestoreLock deletes preferences lock row');
			} finally {
				if ($prevResolver !== null) {
					\OCP\Server::$resolver = $prevResolver;
				}
			}
		},

		'ReminderService::paymentChoices excludes settled shared entries while keeping open shared and personal entries' => function (TestRunner $t): void {
			[$reminders, $db] = makeReminderFixHarness();
			$settledShared = insertReminderEntryRow($db, ['description' => 'Settled Shared', 'is_settled' => 1]);
			$openShared = insertReminderEntryRow($db, ['description' => 'Open Shared', 'is_settled' => 0]);
			$personalEntry = insertReminderEntryRow($db, ['project_id' => null, 'entry_kind' => 'personal', 'description' => 'Personal Expense', 'is_settled' => 0]);

			$choices = $reminders->paymentChoices('alice');
			$ids = array_map(static fn (array $row): int => (int)$row['id'], $choices);
			$t->assertFalse(in_array($settledShared, $ids, true), 'Settled shared payment excluded from new reminder paymentChoices');
			$t->assertTrue(in_array($openShared, $ids, true), 'Open shared payment remains selectable');
			$t->assertTrue(in_array($personalEntry, $ids, true), 'Personal payment remains selectable');
		},

		'ReminderService rejects creating a new reminder on a settled shared payment' => function (TestRunner $t): void {
			[$reminders, $db] = makeReminderFixHarness();
			$entryId = insertReminderEntryRow($db, [
				'user_id' => 'alice',
				'entry_kind' => 'shared',
				'is_settled' => 1,
				'settled_at' => 1760900000,
				'settlement_id' => 5,
			]);
			$future = time() + 86400;

			$threw = false;
			try {
				$reminders->save('bob', null, [
					'entry_id' => $entryId,
					'title' => 'Mutate settled entry',
					'remind_at' => $future,
					'labels' => [],
				]);
			} catch (\DomainException $e) {
				$threw = true;
			}
			$t->assertTrue($threw, 'Creating a reminder on a settled shared payment throws DomainException');

			$entry = $db->pdo->query('SELECT reminder_date, reminder_text FROM cobudget_entries WHERE id = ' . $entryId)->fetch(\PDO::FETCH_ASSOC);
			$t->assertSame(null, $entry['reminder_date'], 'Settled entry reminder_date remains null');
			$t->assertSame(null, $entry['reminder_text'], 'Settled entry reminder_text remains null');
			$t->assertSame(0, (int)$db->pdo->query('SELECT COUNT(*) FROM cobudget_entry_history')->fetchColumn(), 'Zero history rows written');
			$t->assertSame(0, (int)$db->pdo->query('SELECT COUNT(*) FROM cobudget_reminders')->fetchColumn(), 'Zero reminder rows created');
		},

		'ReminderService blocks editing remind_at or title on settled shared payment reminders while preserving personal completion and dismissal' => function (TestRunner $t): void {
			[$reminders, $db] = makeReminderFixHarness();
			$origDate = time() + 86400;
			$origTitle = 'Cancel Gym';
			$entryId = insertReminderEntryRow($db, [
				'user_id' => 'alice',
				'entry_kind' => 'shared',
				'is_settled' => 0,
				'reminder_date' => $origDate,
				'reminder_text' => $origTitle,
			]);

			// Adopt reminder for alice and bob before settlement.
			$aliceRow = array_values($reminders->rows('alice'))[0];
			$bobRow = array_values($reminders->rows('bob'))[0];

			// Settle the shared payment.
			$db->pdo->exec('UPDATE cobudget_entries SET is_settled = 1, settled_at = ' . time() . ' WHERE id = ' . $entryId);

			$bobLoaded = $reminders->rows('bob')[(int)$bobRow['id']] ?? null;
			$t->assertTrue($bobLoaded !== null && $bobLoaded['entry_settled'] === true, 'Existing pre-settlement reminder remains visible with entry_settled = true');

			// Attempt to postpone -> rejected
			$postponeThrew = false;
			try {
				$reminders->postpone('bob', (int)$bobLoaded['id'], (int)$bobLoaded['revision'], $origDate + 7200);
			} catch (\DomainException $e) {
				$postponeThrew = true;
			}
			$t->assertTrue($postponeThrew, 'Postponing settled shared reminder throws DomainException');

			// Attempt to change title via save() -> rejected
			$titleThrew = false;
			try {
				$reminders->save('bob', (int)$bobLoaded['id'], [
					'revision' => (int)$bobLoaded['revision'],
					'title' => 'Altered Shared Title',
					'description' => 'Note',
					'remind_at' => $origDate,
					'labels' => [],
				]);
			} catch (\DomainException $e) {
				$titleThrew = true;
			}
			$t->assertTrue($titleThrew, 'Changing title on settled shared reminder throws DomainException');

			// Attempt to create duplicate personal details update via savePaymentDetails() -> rejected
			$detailsThrew = false;
			try {
				$reminders->savePaymentDetails('bob', $entryId, ['description' => 'X'], null);
			} catch (\DomainException $e) {
				$detailsThrew = true;
			}
			$t->assertTrue($detailsThrew, 'savePaymentDetails rejects settled shared entries');

			// Personal-only save (unchanged remind_at and title) -> allowed without mutating cobudget_entries or history
			$updatedBob = $reminders->save('bob', (int)$bobLoaded['id'], [
				'revision' => (int)$bobLoaded['revision'],
				'title' => $origTitle,
				'description' => 'My personal follow-up note',
				'remind_at' => $origDate,
				'labels' => ['review'],
			]);
			$t->assertSame('My personal follow-up note', $updatedBob['description'], 'Personal note can still be saved on pre-settlement settled reminder');
			$t->assertSame(0, (int)$db->pdo->query('SELECT COUNT(*) FROM cobudget_entry_history')->fetchColumn(), 'Personal-only save writes zero cobudget_entry_history rows');

			// Completing and dismissing -> allowed
			$reminders->setStatus('bob', (int)$updatedBob['id'], 'completed', (int)$updatedBob['revision']);
			$afterComplete = $reminders->rows('bob')[(int)$updatedBob['id']];
			$t->assertSame('completed', $afterComplete['status'], 'Settled pre-existing reminder can still be marked completed');

			$reminders->remove('bob', (int)$afterComplete['id'], (int)$afterComplete['revision']);
			$t->assertFalse(isset($reminders->rows('bob')[(int)$afterComplete['id']]), 'Settled pre-existing reminder can still be dismissed');

			$entryAfter = $db->pdo->query('SELECT reminder_date, reminder_text FROM cobudget_entries WHERE id = ' . $entryId)->fetch(\PDO::FETCH_ASSOC);
			$t->assertSame($origDate, (int)$entryAfter['reminder_date'], 'Settled entry reminder_date untouched');
			$t->assertSame($origTitle, $entryAfter['reminder_text'], 'Settled entry reminder_text untouched');

			$aliceAfter = $reminders->rows('alice')[(int)$aliceRow['id']];
			$t->assertSame($origTitle, $aliceAfter['title'], 'Peer reminder untouched');
			$t->assertSame('active', $aliceAfter['status'], 'Peer reminder remains active');
		},

		'CalendarReminderService keeps settled shared title and remind_at canonical while allowing personal description sync' => function (TestRunner $t): void {
			[$reminders, $db, $config, $logger, $participants] = makeReminderFixHarness();
			$origDate = time() + 86400;
			$origTitle = 'Shared Annual Renewal';
			$entryId = insertReminderEntryRow($db, [
				'user_id' => 'alice',
				'entry_kind' => 'shared',
				'is_settled' => 0,
				'reminder_date' => $origDate,
				'reminder_text' => $origTitle,
			]);

			$bobRow = array_values($reminders->rows('bob'))[0];
			$db->pdo->exec('UPDATE cobudget_entries SET is_settled = 1, settled_at = ' . time() . ' WHERE id = ' . $entryId);

			// importCalendar directly with altered title -> must still reject
			$importThrew = false;
			try {
				$reminders->importCalendar('bob', $reminders->rows('bob')[(int)$bobRow['id']], [
					'title' => 'Hijacked Title',
					'description' => '',
					'remind_at' => $origDate + 3600,
					'due_date' => '',
				]);
			} catch (\DomainException $e) {
				$importThrew = true;
			}
			$t->assertTrue($importThrew, 'Direct importCalendar mutation on settled shared payment throws DomainException');

			// Calendar sync receiving remote change to title, remind_at AND personal description
			$backend = new class extends ReminderCalendarBackend {
				public array $puts = [];

				public function __construct() {
				}

				public function choices(string $userId): array {
					return [['id' => 'cal1', 'label' => 'Personal', 'shared' => false]];
				}

				public function read(string $userId, array $link): array {
					return [
						'missing' => false,
						'personal' => true,
						'etag' => '"etag-2"',
						'normalize' => false,
						'fields' => [
							'title' => 'Remote Edited Title',
							'description' => 'Updated personal note from CalDAV',
							'remind_at' => 1893456000,
							'due_date' => '',
						],
					];
				}

				public function put(string $userId, array $link, string $ics, bool $dirty): void {
					$this->puts[] = ['dirty' => $dirty, 'ics' => $ics];
				}

				public function remove(string $userId, array $link): void {
				}
			};

			$urls = new class implements IURLGenerator {
				public function linkToRouteAbsolute(string $routeName, array $arguments = []): string {
					return 'https://nextcloud.test/apps/cobudget/';
				}
			};
			$l10nFactory = new class implements \OCP\L10N\IFactory {
				public function get(string $appId, string $languageCode) {
					return new BulkImportTestL10n();
				}
			};

			$calendarService = new CalendarReminderService(
				$db,
				$config,
				$backend,
				$participants,
				$urls,
				$l10nFactory,
				new BulkImportTestLock(),
				$logger,
				$reminders,
			);

			$config->setUserValue('bob', 'cobudget', CalendarReminderService::ENABLED, 'yes');
			$config->setUserValue('bob', 'cobudget', CalendarReminderService::TARGET, 'cal1');
			$baseState = json_encode(['base' => ['title' => $origTitle, 'description' => '', 'remind_at' => $origDate]], JSON_THROW_ON_ERROR);
			$stmtLink = $db->pdo->prepare("INSERT INTO cobudget_calendar_links (user_id, entry_id, reminder_id, calendar_id, object_uri, event_uid, fingerprint, sync_state) VALUES ('bob', :eid, :rid, 'cal1', 'ev.ics', 'uid-1@cobudget', '', :state)");
			$stmtLink->execute([':eid' => $entryId, ':rid' => (int)$bobRow['id'], ':state' => $baseState]);
			$link = $db->pdo->query("SELECT * FROM cobudget_calendar_links WHERE user_id = 'bob'")->fetch(\PDO::FETCH_ASSOC);

			$prevResolver = \OCP\Server::$resolver ?? null;
			$dataChange = new \OCA\CoBudget\Service\DataChangeService($db, $config, $logger, $calendarService);
			\OCP\Server::$resolver = static fn (string $cls): mixed => $cls === \OCA\CoBudget\Service\DataChangeService::class ? $dataChange : null;
			try {
				$syncMethod = new \ReflectionMethod(CalendarReminderService::class, 'syncEntry');
				$ok = $syncMethod->invoke($calendarService, 'bob', (int)$bobRow['id'], $link, null);
				$t->assertTrue($ok === true, 'Calendar sync succeeds cleanly without rejecting or failing on remote settled field drift');
			} finally {
				if ($prevResolver !== null) {
					\OCP\Server::$resolver = $prevResolver;
				}
			}

			$afterBob = $reminders->rows('bob')[(int)$bobRow['id']];
			$t->assertSame($origTitle, $afterBob['title'], 'Canonical settled title preserved against remote calendar edit');
			$t->assertSame($origDate, (int)$afterBob['remind_at'], 'Canonical settled remind_at preserved against remote calendar edit');
			$t->assertSame('Updated personal note from CalDAV', $afterBob['description'], 'Personal description change from CalDAV is still imported');
			$t->assertSame(0, (int)$db->pdo->query('SELECT COUNT(*) FROM cobudget_entry_history')->fetchColumn(), 'Zero cobudget_entry_history rows written during calendar sync');
			$t->assertTrue(count($backend->puts) === 1 && $backend->puts[0]['dirty'] === true, 'Calendar backend pushes canonical event back when remote settled title/time drifted');
		},

		'UserDeletionService::hasUserReferences detects reminders, import rules, and import files' => function (TestRunner $t): void {
			$hasReferences = new \ReflectionMethod(UserDeletionService::class, 'hasUserReferences');
			$buildDeletionService = static function () use ($hasReferences): array {
				$db = new BulkImportTestDatabase();
				ensureAuditFixTables($db);
				$db->pdo->exec('CREATE TABLE IF NOT EXISTS cobudget_api_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id TEXT)');
				$db->pdo->exec('CREATE TABLE IF NOT EXISTS cobudget_settlements (id INTEGER PRIMARY KEY AUTOINCREMENT, created_by TEXT)');
				$db->pdo->exec('CREATE TABLE IF NOT EXISTS cobudget_settlement_balances (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id TEXT)');
				$db->pdo->exec('CREATE TABLE IF NOT EXISTS cobudget_settlement_transfers (id INTEGER PRIMARY KEY AUTOINCREMENT, from_user_id TEXT, to_user_id TEXT)');
				$db->pdo->exec('CREATE TABLE IF NOT EXISTS cobudget_budget_goals (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id TEXT)');
				$db->pdo->exec('CREATE TABLE IF NOT EXISTS cobudget_budget_snapshots (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id TEXT)');
				$db->pdo->exec('CREATE TABLE IF NOT EXISTS cobudget_import_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id TEXT)');
				$db->pdo->exec('CREATE TABLE IF NOT EXISTS cobudget_import_files (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id TEXT)');
				try {
					$db->pdo->exec('ALTER TABLE cobudget_entry_attachments ADD COLUMN owner_user_id TEXT');
				} catch (\Throwable) {
				}

				$service = (new \ReflectionClass(UserDeletionService::class))->newInstanceWithoutConstructor();
				$dbProp = new \ReflectionProperty(UserDeletionService::class, 'db');
				$dbProp->setValue($service, $db);
				return [$service, $db, $hasReferences];
			};

			[$emptyService, $emptyDb, $fn] = $buildDeletionService();
			$t->assertFalse($fn->invoke($emptyService, 'dora'), 'User with no rows returns false');

			foreach ([
				'cobudget_reminders' => "INSERT INTO cobudget_reminders (user_id, title, remind_at) VALUES ('dora', 'Note', 1760832000)",
				'cobudget_import_rules' => "INSERT INTO cobudget_import_rules (user_id) VALUES ('dora')",
				'cobudget_import_files' => "INSERT INTO cobudget_import_files (user_id) VALUES ('dora')",
			] as $table => $sql) {
				[$svc, $db, $method] = $buildDeletionService();
				$db->pdo->exec($sql);
				$t->assertTrue($method->invoke($svc, 'dora'), 'hasUserReferences detects standalone rows in ' . $table);
			}
		},

		'EntryController::applyEntrySearch escapes LIKE wildcards, caps length, and isSafeAttachmentMimeType blocks HTML' => function (TestRunner $t): void {
			[$alice, $db] = makeBulkImportHarness('alice');
			$applySearch = new \ReflectionMethod(EntryController::class, 'applyEntrySearch');
			$qb = $db->getQueryBuilder();
			$qb->select('e.id')->from('cobudget_entries', 'e');
			$rawSearch = str_repeat('a', 253) . '%_ZZZZ';
			$applySearch->invoke($alice, $qb, '  ' . $rawSearch . '  ');

			$paramsProp = new \ReflectionProperty(BulkImportTestQueryBuilder::class, 'params');
			$params = $paramsProp->getValue($qb);
			$boundValue = (string)array_values($params)[0][0];
			$expected = '%' . str_repeat('a', 253) . '\\%\\_%';
			$t->assertSame($expected, $boundValue, 'applyEntrySearch trims, caps to 255 characters, and escapes LIKE wildcards');

			$isSafeMime = new \ReflectionMethod(EntryController::class, 'isSafeAttachmentMimeType');
			$t->assertTrue($isSafeMime->invoke($alice, 'application/pdf'), 'PDF stays safe for inline attachment preview');
			$t->assertTrue($isSafeMime->invoke($alice, 'image/png'), 'PNG stays safe for inline attachment preview');
			$t->assertFalse($isSafeMime->invoke($alice, 'text/html'), 'HTML is rejected as inline attachment MIME');
			$t->assertFalse($isSafeMime->invoke($alice, 'image/svg+xml'), 'SVG is rejected as inline attachment MIME');
		},
	];
}
