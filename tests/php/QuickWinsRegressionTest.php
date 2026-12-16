<?php

declare(strict_types=1);

namespace CoBudget\Tests;

require_once __DIR__ . '/ApiV1Test.php';
require_once __DIR__ . '/BackgroundJobServiceTest.php';
require_once __DIR__ . '/BulkImportContractTest.php';
require_once dirname(__DIR__, 2) . '/lib/Service/BackupService.php';
require_once dirname(__DIR__, 2) . '/lib/Service/AutoImportRules.php';
require_once dirname(__DIR__, 2) . '/lib/Controller/ProjectController.php';
require_once dirname(__DIR__, 2) . '/lib/Controller/UserController.php';

use CoBudget\Tests\Support\TestRunner;
use OCA\CoBudget\Controller\ProjectController;
use OCA\CoBudget\Controller\UserController;
use OCA\CoBudget\Middleware\AppDataLockMiddleware;
use OCA\CoBudget\Service\ApiTokenService;
use OCA\CoBudget\Service\AppDataLock;
use OCA\CoBudget\Service\AutoImportRules;
use OCA\CoBudget\Service\BackupService;
use OCA\CoBudget\Service\DataChangeService;
use OCA\CoBudget\Service\EntryAttachmentProjectionService;
use OCA\CoBudget\Service\EntryProjectionService;
use OCA\CoBudget\Service\EntryShareService;
use OCA\CoBudget\Service\HashtagService;
use OCA\CoBudget\Service\ParticipantService;
use OCP\AppFramework\Http;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;

return [
	'EntryController::create rejects archived shared areas with HTTP 409' => function (TestRunner $t): void {
		[$bob, $db] = makeBulkImportHarness('bob');
		$db->pdo->exec('UPDATE cobudget_projects SET is_archived = 1 WHERE id = 10');

		$response = $bob->create(
			type: 'expense',
			amount: 25.00,
			description: 'Archived attempt',
			date: 1760832000,
			currency: 'EUR',
			projectId: 10,
		);

		$t->assertSame(Http::STATUS_CONFLICT, $response->getStatus(), 'Archived shared area entry creation should return HTTP 409; got ' . json_encode($response->getData()));
		$t->assertSame('Archived areas cannot accept new payments.', (string)($response->getData()['error'] ?? ''), 'Error message matches archived area guard');
		$t->assertSame(0, (int)$db->pdo->query('SELECT COUNT(*) FROM cobudget_entries')->fetchColumn(), 'Blocked create inserts zero rows');
	},

	'BackupService::normalizeUserSettings validates backup_schedule and backup_retention_count' => function (TestRunner $t): void {
		$service = (new \ReflectionClass(BackupService::class))->newInstanceWithoutConstructor();
		$method = new \ReflectionMethod(BackupService::class, 'normalizeUserSettings');

		$valid = $method->invoke($service, [
			'backup_schedule' => 'daily',
			'backup_retention_count' => '14',
		]);
		$t->assertSame('daily', $valid['backup_schedule'], 'Valid backup_schedule is preserved');
		$t->assertSame('14', $valid['backup_retention_count'], 'Valid backup_retention_count is preserved');

		$defaults = $method->invoke($service, []);
		$t->assertSame('none', $defaults['backup_schedule'], 'Missing backup_schedule defaults to none');
		$t->assertSame('7', $defaults['backup_retention_count'], 'Missing backup_retention_count defaults to 7');

		foreach (['invalid', 'hourly', ''] as $badSchedule) {
			$threw = false;
			try {
				$method->invoke($service, ['backup_schedule' => $badSchedule]);
			} catch (\InvalidArgumentException) {
				$threw = true;
			}
			$t->assertTrue($threw, 'Invalid backup_schedule throws InvalidArgumentException: ' . json_encode($badSchedule));
		}

		foreach (['0', '-1', '101', '10abc', ''] as $badRetention) {
			$threw = false;
			try {
				$method->invoke($service, ['backup_retention_count' => $badRetention]);
			} catch (\InvalidArgumentException) {
				$threw = true;
			}
			$t->assertTrue($threw, 'Invalid backup_retention_count throws InvalidArgumentException: ' . json_encode($badRetention));
		}
	},

	'BackupJob::run isolates per-user schedule errors and continues scheduled backups for other users' => function (TestRunner $t): void {
		$root = dirname(__DIR__, 2);
		$script = <<<'PHP'
<?php
declare(strict_types=1);

namespace {
	$root = getenv('COBUDGET_ROOT');
	require_once $root . '/tests/php/ApiV1Test.php';
	require_once $root . '/tests/php/BulkImportContractTest.php';
}

namespace OCP {
	if (!class_exists(Server::class, false)) {
		final class Server {
			public static \Closure $resolver;
			public static function get(string $service): mixed {
				return (self::$resolver)($service);
			}
		}
	}
}
namespace OCP\AppFramework\Utility {
	if (!interface_exists(ITimeFactory::class, false)) {
		interface ITimeFactory {}
	}
}
namespace OCP\BackgroundJob {
	if (!interface_exists(IJob::class, false)) {
		interface IJob {}
	}
	if (!class_exists(TimedJob::class, false)) {
		abstract class TimedJob implements IJob {
			public function __construct(mixed $time = null) {}
			protected function setInterval(int $interval): void {}
			public function getInterval(): int { return 300; }
		}
	}
}
namespace CoBudget\Tests {
	require_once getenv('COBUDGET_ROOT') . '/lib/Service/BackupService.php';
	require_once getenv('COBUDGET_ROOT') . '/lib/Cron/BackupJob.php';

	$rawDb = new BulkImportTestDatabase();
	$rawDb->pdo->exec('CREATE TABLE IF NOT EXISTS preferences (userid TEXT, appid TEXT, configkey TEXT, configvalue TEXT)');
	$rawDb->pdo->exec("INSERT INTO preferences VALUES ('alice', 'cobudget', 'backup_schedule', 'invalid'), ('bob', 'cobudget', 'backup_schedule', 'daily')");
	$db = new class($rawDb) implements \OCP\IDBConnection {
		public function __construct(private BulkImportTestDatabase $inner) {}
		public function getQueryBuilder(): \OCP\DB\QueryBuilder\IQueryBuilder {
			return new class($this->inner->getQueryBuilder()) implements \OCP\DB\QueryBuilder\IQueryBuilder {
				public function __construct(private BulkImportTestQueryBuilder $qb) {}
				public function selectDistinct(string ...$columns): self {
					$this->qb->select(...array_map(static fn(string $c): string => 'DISTINCT ' . $c, $columns));
					return $this;
				}
				public function executeQuery(): mixed {
					$res = $this->qb->executeQuery();
					return new class($res) {
						public function __construct(private mixed $res) {}
						public function fetchAll(int $mode = \PDO::FETCH_ASSOC): array {
							$rows = $this->res->fetchAll();
							if ($mode === \PDO::FETCH_COLUMN) {
								return array_map(static fn(array $row): mixed => reset($row), $rows);
							}
							return $rows;
						}
						public function __call(string $name, array $args): mixed {
							return $this->res->$name(...$args);
						}
					};
				}
				public function __call(string $name, array $args): mixed {
					$res = $this->qb->$name(...$args);
					return $res === $this->qb ? $this : $res;
				}
			};
		}
		public function __call(string $name, array $args): mixed {
			return $this->inner->$name(...$args);
		}
	};

	$config = new class implements \OCP\IConfig {
		public array $userValues = ['alice:backup_last_auto_at' => '0', 'bob:backup_last_auto_at' => '0'];
		public function getAppValue(string $appName, string $key, string $default = ''): string { return $default; }
		public function setAppValue(string $appName, string $key, string $value): void {}
		public function getUserValue(string $userId, string $appName, string $key, string $default = ''): string {
			return $this->userValues[$userId . ':' . $key] ?? $default;
		}
		public function setUserValue(string $userId, string $appName, string $key, string $value): void {
			$this->userValues[$userId . ':' . $key] = $value;
		}
		public function getSystemValue(string $key, mixed $default = null): mixed { return $default; }
		public function getSystemValueBool(string $key, bool $default = false): bool { return $default; }
		public function getSystemValueInt(string $key, int $default = 0): int { return $default; }
		public function getSystemValueString(string $key, string $default = ''): string { return $default; }
	};

	$createdFor = [];
	$backupService = new class($createdFor) extends \OCA\CoBudget\Service\BackupService {
		private array $createdFor;
		public function __construct(array &$createdFor) { $this->createdFor = &$createdFor; }
		public function getFullBackupSettings(): array { return ['schedule' => 'none']; }
		public function getBackupSchedule(string $userId): string {
			if ($userId === 'alice') {
				throw new \InvalidArgumentException('Ungültiger Backup-Zeitraum');
			}
			return 'daily';
		}
		public function createBackup(string $userId, ?string $folderOverride = null, ?int $retentionOverride = null): array {
			$this->createdFor[] = $userId;
			return ['name' => 'cobudget-personal-export-test.zip'];
		}
	};

	$logger = new BulkImportTestLogger();
	$lockConfig = new class implements \OCP\IConfig {
		public function getAppValue(string $appName, string $key, string $default = ''): string { return $default; }
		public function getSystemValueBool(string $key, bool $default = false): bool { return true; }
	};
	$locks = new class implements \OCP\Lock\ILockingProvider {
		public function isLocked(string $path, int $type): bool { return false; }
		public function acquireLock(string $path, int $type): void {}
		public function changeLock(string $path, int $type): void {}
		public function releaseLock(string $path, int $type): void {}
		public function releaseAll(): void {}
	};
	$appDataLock = new \OCA\CoBudget\Service\AppDataLock($locks, $lockConfig);
	\OCP\Server::$resolver = static fn(string $service): mixed => $service === \OCA\CoBudget\Service\AppDataLock::class ? $appDataLock : null;

	$job = new \OCA\CoBudget\Cron\BackupJob(
		new class implements \OCP\AppFramework\Utility\ITimeFactory {},
		$db,
		$config,
		$backupService,
		$logger
	);
	$run = new \ReflectionMethod(\OCA\CoBudget\Cron\BackupJob::class, 'run');
	$run->invoke($job, null);

	echo json_encode([
		'createdFor' => $createdFor,
		'bobLastRun' => (int)$config->userValues['bob:backup_last_auto_at'],
		'errorCount' => count($logger->errors),
	], JSON_THROW_ON_ERROR);
}
PHP;
		$descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
		$env = array_merge($_ENV, ['COBUDGET_ROOT' => $root]);
		$proc = proc_open([PHP_BINARY], $descriptors, $pipes, $root, $env);
		$t->assertTrue(is_resource($proc), 'Isolated PHP subprocess should start');
		fwrite($pipes[0], $script);
		fclose($pipes[0]);
		$stdout = stream_get_contents($pipes[1]);
		$stderr = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		$exitCode = proc_close($proc);

		$t->assertSame(0, $exitCode, 'BackupJob subprocess exited cleanly; stdout=' . $stdout . ' stderr=' . $stderr);
		$result = json_decode((string)$stdout, true, 16, JSON_THROW_ON_ERROR);
		$t->assertSame(['bob'], $result['createdFor'], 'Invalid schedule for alice must not abort scheduled backup for bob');
		$t->assertTrue($result['bobLastRun'] > 0, 'Bob backup completion timestamp is updated');
		$t->assertTrue($result['errorCount'] >= 1, 'Alice invalid schedule error is logged');
	},

	'AppDataLockMiddleware enters exclusive mode for UserController::resetAll' => function (TestRunner $t): void {
		$acquiredModes = [];
		$locks = new class($acquiredModes) implements ILockingProvider {
			/** @var list<int> */
			private array $acquiredModes;

			/** @param list<int> $acquiredModes */
			public function __construct(array &$acquiredModes) {
				$this->acquiredModes = &$acquiredModes;
			}

			public function isLocked(string $path, int $type): bool { return false; }
			public function acquireLock(string $path, int $type): void { $this->acquiredModes[] = $type; }
			public function changeLock(string $path, int $type): void { $this->acquiredModes[] = $type; }
			public function releaseLock(string $path, int $type): void {}
			public function releaseAll(): void {}
		};
		$config = new class implements IConfig {
			public function getAppValue(string $appName, string $key, string $default = ''): string { return $default; }
			public function getSystemValueBool(string $key, bool $default = false): bool { return true; }
		};

		$controller = new class extends UserController {
			public function __construct() {}
			public function refreshWorkspaceContext(): void {}
		};

		$middlewareExclusive = new AppDataLockMiddleware(new AppDataLock($locks, $config), new ApiV1TestL10n());
		$middlewareExclusive->beforeController($controller, 'resetAll');
		$t->assertTrue(in_array(ILockingProvider::LOCK_EXCLUSIVE, $acquiredModes, true), 'UserController::resetAll acquires LOCK_EXCLUSIVE');

		$acquiredModes = [];
		$middlewareShared = new AppDataLockMiddleware(new AppDataLock($locks, $config), new ApiV1TestL10n());
		$middlewareShared->beforeController($controller, 'resetPreview');
		$t->assertSame([ILockingProvider::LOCK_SHARED], $acquiredModes, 'UserController::resetPreview acquires only LOCK_SHARED');
	},

	'ProjectController::index attaches recent 6-month user/workspace area usage counts only when includeUsage is true' => function (TestRunner $t): void {
		$db = new BulkImportTestDatabase();
		$db->pdo->exec("INSERT INTO cobudget_workspaces (id, user_id, name, is_default, is_hidden, created_at) VALUES (1, 'alice', 'Basis', 1, 0, 1000), (2, 'alice', 'Work', 0, 0, 1001), (3, 'bob', 'Basis', 1, 0, 1000)");
		$db->pdo->exec("INSERT INTO cobudget_projects (id, name, owner_id, workspace_id, is_archived, created_at) VALUES (10, 'Alpha', 'alice', 1, 0, 1000), (11, 'Beta', 'alice', 1, 0, 1000), (12, 'Unused', 'alice', 1, 0, 1000), (13, 'OtherWorkspace', 'alice', 2, 0, 1000)");
		$db->pdo->exec("INSERT INTO cobudget_members (project_id, user_id, share_basis_points, personal_workspace_id) VALUES (10, 'alice', 5000, 1), (10, 'bob', 5000, 3), (11, 'alice', 10000, 1), (12, 'alice', 10000, 1), (13, 'alice', 10000, 2)");

		$now = time();
		$recent1 = $now - 86400;
		$recent2 = $now - 2 * 86400;
		$olderThanSixMonths = (new \DateTimeImmutable())->modify('-7 months')->getTimestamp();
		$futureDate = $now + 10 * 86400;
		$stmt = $db->pdo->prepare('INSERT INTO cobudget_entries (user_id, created_by, project_id, entry_kind, type, amount, amount_cents, currency, date, workspace_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
		// Two recent personal projections in area 10 (e.g. shared area projections) + 1 shared source row that must NOT double-count
		$stmt->execute(['alice', 'alice', 10, 'personal', 'expense', '10.00', 1000, 'EUR', $recent1, 1]);
		$stmt->execute(['alice', 'bob', 10, 'personal', 'expense', '12.00', 1200, 'EUR', $recent2, 1]);
		$stmt->execute(['alice', 'alice', 10, 'shared', 'expense', '20.00', 2000, 'EUR', $recent1, 1]);
		// One recent personal entry in area 11
		$stmt->execute(['alice', 'alice', 11, 'personal', 'expense', '5.00', 500, 'EUR', $recent1, 1]);
		// Ignored entries: other user, other workspace, older than 6 months, future date, and personal without area
		$stmt->execute(['bob', 'bob', 10, 'personal', 'expense', '15.00', 1500, 'EUR', $recent1, 3]);
		$stmt->execute(['alice', 'alice', 11, 'personal', 'expense', '15.00', 1500, 'EUR', $recent1, 2]);
		$stmt->execute(['alice', 'alice', 11, 'personal', 'expense', '15.00', 1500, 'EUR', $olderThanSixMonths, 1]);
		$stmt->execute(['alice', 'alice', 11, 'personal', 'expense', '15.00', 1500, 'EUR', $futureDate, 1]);
		$stmt->execute(['alice', 'alice', null, 'personal', 'expense', '15.00', 1500, 'EUR', $recent1, 1]);

		$config = new BulkImportTestConfig();
		$config->userValues['alice'] = ['active_workspace_id' => '1'];
		$userManager = new BulkImportTestUserManager();
		$userManager->users['alice'] = new BulkImportTestUser('alice', 'Alice');
		$userManager->users['bob'] = new BulkImportTestUser('bob', 'Bob');
		$session = new BulkImportTestUserSession($userManager->users['alice']);
		$hashtags = new HashtagService($db);
		$shares = new EntryShareService($db);
		$participants = new ParticipantService($db, $userManager);
		$rootFolder = new BulkImportTestRootFolder();
		$attachments = new EntryAttachmentProjectionService($db, $rootFolder, $config, $participants);
		$projection = new EntryProjectionService($db, $shares, $hashtags, $attachments);
		$dataChange = new DataChangeService($db, $config, new BulkImportTestLogger(), new BulkImportTestCalendarReminders());
		$notifier = new BulkImportTestNotificationSpy();
		$autoImportRules = new AutoImportRules($db, $rootFolder, new BulkImportTestLock());
		$apiTokenService = (new \ReflectionClass(ApiTokenService::class))->newInstanceWithoutConstructor();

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
			new BulkImportTestL10n(),
			$autoImportRules,
			$apiTokenService,
		);

		$defaultResp = $controller->index();
		$t->assertSame(Http::STATUS_OK, $defaultResp->getStatus(), 'ProjectController::index() without includeUsage succeeds');
		$defaultById = array_column($defaultResp->getData(), null, 'id');
		$t->assertTrue(!array_key_exists('recent_usage_count', $defaultById[10]), 'Default index omits recent_usage_count to avoid extra query load');

		$withUsageResp = $controller->index(includeUsage: true);
		$t->assertSame(Http::STATUS_OK, $withUsageResp->getStatus(), 'ProjectController::index(includeUsage: true) succeeds');
		$usageById = array_column($withUsageResp->getData(), null, 'id');
		$t->assertSame(2, $usageById[10]['recent_usage_count'], 'Counts only current-user, current-workspace, recent personal rows (shared source ignored)');
		$t->assertSame(1, $usageById[11]['recent_usage_count'], 'Excludes other workspace, >6 month old, and future entries');
		$t->assertSame(0, $usageById[12]['recent_usage_count'], 'Unused area reports 0 recent_usage_count');
		$t->assertTrue(!isset($usageById[13]), 'Other workspace area stays excluded');
	},

	'ProjectController::updatePaymentFormVisibility toggles visibility strictly for the caller without syncing calendars' => function (TestRunner $t): void {
		$db = new BulkImportTestDatabase();
		$db->pdo->exec("INSERT INTO cobudget_workspaces (id, user_id, name, is_default, is_hidden, created_at) VALUES (1, 'alice', 'Basis', 1, 0, 1000), (2, 'bob', 'Basis', 1, 0, 1000), (3, 'bob', 'Other', 0, 0, 1001)");
		$db->pdo->exec("INSERT INTO cobudget_projects (id, name, owner_id, workspace_id, is_archived, created_at) VALUES (10, 'Shared', 'alice', 1, 0, 1000), (11, 'Archived', 'alice', 1, 1, 1000), (12, 'AliceOnly', 'alice', 1, 0, 1000)");
		$db->pdo->exec("INSERT INTO cobudget_members (project_id, user_id, share_basis_points, personal_workspace_id, show_in_payment_form) VALUES (10, 'alice', 5000, 1, 1), (10, 'bob', 5000, 2, 1), (11, 'bob', 5000, 2, 1), (12, 'alice', 10000, 1, 1)");
		// Open shared payment in area 10 must not block personal payment-form visibility toggle.
		$db->pdo->exec("INSERT INTO cobudget_entries (user_id, created_by, project_id, entry_kind, type, amount, amount_cents, currency, date, is_settled, workspace_id) VALUES ('alice', 'alice', 10, 'shared', 'expense', '20.00', 2000, 'EUR', 1760832000, 0, 1)");

		$config = new BulkImportTestConfig();
		$config->userValues['bob'] = ['active_workspace_id' => '2'];
		$config->userValues['alice'] = ['active_workspace_id' => '1'];
		$userManager = new BulkImportTestUserManager();
		$userManager->users['alice'] = new BulkImportTestUser('alice', 'Alice');
		$userManager->users['bob'] = new BulkImportTestUser('bob', 'Bob');
		$hashtags = new HashtagService($db);
		$shares = new EntryShareService($db);
		$participants = new ParticipantService($db, $userManager);
		$rootFolder = new BulkImportTestRootFolder();
		$attachments = new EntryAttachmentProjectionService($db, $rootFolder, $config, $participants);
		$projection = new EntryProjectionService($db, $shares, $hashtags, $attachments);
		$calendarSyncCalls = [];
		$calendarSpy = new class($calendarSyncCalls) extends \OCA\CoBudget\Service\CalendarReminderService {
			public function __construct(private array &$calls) {}
			public function syncUser(string $userId): void { $this->calls[] = $userId; }
		};
		$dataChange = new DataChangeService($db, $config, new BulkImportTestLogger(), $calendarSpy);
		$autoImportRules = new AutoImportRules($db, $rootFolder, new BulkImportTestLock());
		$apiTokenService = (new \ReflectionClass(ApiTokenService::class))->newInstanceWithoutConstructor();

		$makeController = static function (?string $uid, array $headers = []) use ($db, $userManager, $config, $shares, $projection, $dataChange, $participants, $autoImportRules, $apiTokenService): ProjectController {
			$session = new BulkImportTestUserSession($uid !== null ? ($userManager->users[$uid] ?? null) : null);
			return new ProjectController(
				'cobudget',
				new BulkImportTestRequest($headers),
				$db,
				$session,
				$userManager,
				$config,
				$shares,
				$projection,
				$dataChange,
				new BulkImportTestNotificationSpy(),
				$participants,
				new BulkImportTestL10n(),
				$autoImportRules,
				$apiTokenService,
			);
		};

		$t->assertSame(Http::STATUS_UNAUTHORIZED, $makeController(null)->updatePaymentFormVisibility(10, false)->getStatus(), 'Anonymous caller is rejected with 401');

		$bob = $makeController('bob', ['X-Workspace-Id' => '2']);
		$t->assertSame(Http::STATUS_BAD_REQUEST, $bob->updatePaymentFormVisibility(0, false)->getStatus(), 'Non-positive area ID returns 400');
		$t->assertSame(Http::STATUS_FORBIDDEN, $bob->updatePaymentFormVisibility(12, false)->getStatus(), 'Non-member area returns 403');
		$t->assertSame(Http::STATUS_CONFLICT, $bob->updatePaymentFormVisibility(11, false)->getStatus(), 'Archived area returns 409');

		$bobOtherWs = $makeController('bob', ['X-Workspace-Id' => '3']);
		$t->assertSame(Http::STATUS_FORBIDDEN, $bobOtherWs->updatePaymentFormVisibility(10, false)->getStatus(), 'Wrong personal workspace cannot toggle area visibility');

		$hideResp = $bob->updatePaymentFormVisibility(10, false);
		$t->assertSame(Http::STATUS_OK, $hideResp->getStatus(), 'Passive non-owner member can hide shared area even with open payments');
		$t->assertSame(false, $hideResp->getData()['show_in_payment_form'], 'Response confirms hidden state');
		$t->assertSame([], $calendarSyncCalls, 'Toggling payment-form visibility must not trigger calendar sync');

		$bobProjects = array_column($bob->index()->getData(), null, 'id');
		$t->assertSame(false, $bobProjects[10]['show_in_payment_form'], 'Bob index reflects show_in_payment_form = false');

		$alice = $makeController('alice', ['X-Workspace-Id' => '1']);
		$aliceProjects = array_column($alice->index()->getData(), null, 'id');
		$t->assertSame(true, $aliceProjects[10]['show_in_payment_form'], 'Alice visibility stays true when Bob hides area 10');

		$showResp = $bob->updatePaymentFormVisibility(10, true);
		$t->assertSame(Http::STATUS_OK, $showResp->getStatus(), 'Member can unhide area again');
		$t->assertSame(true, array_column($bob->index()->getData(), null, 'id')[10]['show_in_payment_form'], 'Bob index reflects restored show_in_payment_form = true');
	},

	'BackupService includes and defaults cobudget_members.show_in_payment_form cleanly' => function (TestRunner $t): void {
		$tablesReflection = new \ReflectionClassConstant(BackupService::class, 'BACKUP_TABLE_COLUMNS');
		$backupTables = $tablesReflection->getValue();
		$t->assertTrue(in_array('show_in_payment_form', $backupTables['cobudget_members'] ?? [], true), 'BACKUP_TABLE_COLUMNS includes cobudget_members.show_in_payment_form');

		$db = new BulkImportTestDatabase();
		$service = (new \ReflectionClass(BackupService::class))->newInstanceWithoutConstructor();
		$dbProp = new \ReflectionProperty(BackupService::class, 'db');
		$dbProp->setValue($service, $db);
		$insertRow = new \ReflectionMethod(BackupService::class, 'insertRow');
		$insertRow->invoke($service, 'cobudget_members', [
			'id' => 1,
			'project_id' => 10,
			'user_id' => 'alice',
			'share_basis_points' => 10000,
			'personal_workspace_id' => 1,
		]);
		$insertRow->invoke($service, 'cobudget_members', [
			'id' => 2,
			'project_id' => 11,
			'user_id' => 'bob',
			'share_basis_points' => 5000,
			'personal_workspace_id' => 2,
			'show_in_payment_form' => false,
		]);
		$rows = $db->pdo->query('SELECT project_id, show_in_payment_form FROM cobudget_members ORDER BY project_id ASC')->fetchAll(\PDO::FETCH_ASSOC);
		$t->assertSame(1, (int)$rows[0]['show_in_payment_form'], 'Legacy archive rows without show_in_payment_form default to 1 (visible)');
		$t->assertSame(0, (int)$rows[1]['show_in_payment_form'], 'Explicit show_in_payment_form = false is preserved on restore');
	},
];
