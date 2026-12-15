<?php

declare(strict_types=1);

namespace CoBudget\Tests;

require_once __DIR__ . '/ApiV1Test.php';
require_once __DIR__ . '/BackgroundJobServiceTest.php';
require_once __DIR__ . '/BulkImportContractTest.php';
require_once dirname(__DIR__, 2) . '/lib/Service/BackupService.php';
require_once dirname(__DIR__, 2) . '/lib/Controller/UserController.php';

use CoBudget\Tests\Support\TestRunner;
use OCA\CoBudget\Controller\UserController;
use OCA\CoBudget\Middleware\AppDataLockMiddleware;
use OCA\CoBudget\Service\AppDataLock;
use OCA\CoBudget\Service\BackupService;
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
];
