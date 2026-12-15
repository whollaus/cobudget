<?php

declare(strict_types=1);

namespace CoBudget\Tests;

use CoBudget\Tests\Support\TestRunner;
use OCA\CoBudget\Service\AutoImportRules;
use OCP\AppFramework\Http;
use OCP\Lock\ILockingProvider;

function makeAutoImportRulesHarness(): array {
	require_once __DIR__ . '/ApiV1Test.php';
	require_once __DIR__ . '/BulkImportContractTest.php';
	require_once dirname(__DIR__, 2) . '/lib/Service/AutoImportResult.php';
	require_once dirname(__DIR__, 2) . '/lib/Service/AutoImportRules.php';
	$db = new BulkImportTestDatabase();
	$db->pdo->exec('CREATE TABLE IF NOT EXISTS preferences (userid TEXT NOT NULL, appid TEXT NOT NULL, configkey TEXT NOT NULL, configvalue TEXT, PRIMARY KEY (userid, appid, configkey))');
	$db->pdo->exec("CREATE TABLE IF NOT EXISTS cobudget_import_rules (
		id INTEGER PRIMARY KEY AUTOINCREMENT,
		user_id TEXT NOT NULL,
		workspace_id INTEGER NOT NULL,
		project_id INTEGER,
		folder TEXT DEFAULT '',
		folder_id INTEGER DEFAULT 0,
		active_folder_id INTEGER UNIQUE,
		timezone TEXT DEFAULT 'UTC',
		interval_minutes INTEGER DEFAULT 5,
		notify_mode TEXT DEFAULT 'none',
		enabled INTEGER DEFAULT 0,
		last_message TEXT,
		last_error INTEGER,
		last_run INTEGER DEFAULT 0,
		next_run INTEGER DEFAULT 0,
		scan_from TEXT,
		report_after INTEGER DEFAULT 0,
		report_etag TEXT,
		scan_batch TEXT
	)");
	$db->pdo->exec('CREATE TABLE IF NOT EXISTS cobudget_import_files (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id TEXT, workspace_id INTEGER, project_id INTEGER, rule_id INTEGER, state TEXT, wait_message TEXT)');
	$db->pdo->exec("INSERT INTO cobudget_workspaces (id, user_id, name, is_default, is_hidden, created_at) VALUES (1, 'alice', 'Basis', 1, 0, 1000), (2, 'alice', 'Second', 0, 0, 1000), (3, 'bob', 'Basis', 1, 0, 1000), (4, 'carol', 'Basis', 1, 0, 1000)");
	$db->pdo->exec("INSERT INTO cobudget_projects (id, name, owner_id, workspace_id, is_archived, created_at) VALUES (10, 'ActiveArea', 'alice', 1, 0, 1000), (11, 'ArchivedArea', 'alice', 1, 1, 1000)");

	$locks = new class implements ILockingProvider {
		public function acquireLock(string $path, int $type): void {
		}

		public function changeLock(string $path, int $type): void {
		}

		public function releaseLock(string $path, int $type): void {
		}
	};

	$rules = new AutoImportRules($db, new BulkImportTestRootFolder(), $locks);
	return [$rules, $db];
}

function insertImportRule(
	BulkImportTestDatabase $db,
	string $userId,
	int $workspaceId,
	?int $projectId,
	bool $enabled,
	int $nextRun,
	int $folderSeq = 0,
): int {
	$stmt = $db->pdo->prepare("INSERT INTO cobudget_import_rules (user_id, workspace_id, project_id, folder, folder_id, active_folder_id, timezone, interval_minutes, notify_mode, enabled, next_run) VALUES (:uid, :ws, :pid, :folder, :fid, :afid, 'UTC', 5, 'none', :en, :nr)");
	$folder = $folderSeq > 0 ? 'Inbox-' . $folderSeq : '';
	$afid = $folderSeq > 0 ? $folderSeq : null;
	$stmt->bindValue(':uid', $userId, \PDO::PARAM_STR);
	$stmt->bindValue(':ws', $workspaceId, \PDO::PARAM_INT);
	$stmt->bindValue(':pid', $projectId, $projectId === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT);
	$stmt->bindValue(':folder', $folder, \PDO::PARAM_STR);
	$stmt->bindValue(':fid', $folderSeq, \PDO::PARAM_INT);
	$stmt->bindValue(':afid', $afid, $afid === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT);
	$stmt->bindValue(':en', $enabled ? 1 : 0, \PDO::PARAM_INT);
	$stmt->bindValue(':nr', $nextRun, \PDO::PARAM_INT);
	$stmt->execute();

	return (int)$db->pdo->lastInsertId();
}

function enableUserImports(BulkImportTestDatabase $db, string $userId, bool $enabled = true): void {
	$stmt = $db->pdo->prepare("INSERT OR REPLACE INTO preferences (userid, appid, configkey, configvalue) VALUES (:uid, 'cobudget', 'enable_payment_imports', :val)");
	$stmt->execute([':uid' => $userId, ':val' => $enabled ? 'yes' : 'no']);
}

return [
	'AutoImportRules enforces MAX_RULES_PER_USER across workspaces and archived areas while allowing updates and other users' => function (TestRunner $t): void {
		[$rules, $db] = makeAutoImportRulesHarness();
		$firstRuleId = 0;
		for ($i = 1; $i <= AutoImportRules::MAX_RULES_PER_USER; $i++) {
			$ws = $i % 2 === 0 ? 2 : 1;
			$pid = $i === 50 ? 11 : null; // Include an archived area to verify cap counts archived rows too.
			$id = insertImportRule($db, 'alice', $ws, $pid, false, 1000 + $i);
			if ($i === 1) {
				$firstRuleId = $id;
			}
		}

		$threw = false;
		$code = 0;
		try {
			$rules->save(null, 'alice', 1, null, '', 5, 'none', false, 'UTC', static function (): void {});
		} catch (\DomainException $e) {
			$threw = true;
			$code = (int)$e->getCode();
		}
		$t->assertTrue($threw, 'Creating rule #51 for the same user throws DomainException');
		$t->assertSame(Http::STATUS_CONFLICT, $code, 'Rule limit exceeded returns HTTP 409');
		$t->assertSame(AutoImportRules::MAX_RULES_PER_USER, (int)$db->pdo->query("SELECT COUNT(*) FROM cobudget_import_rules WHERE user_id = 'alice'")->fetchColumn(), 'Alice stays at MAX_RULES_PER_USER rules');

		// Updating an existing rule still succeeds at the cap.
		$updated = $rules->save($firstRuleId, 'alice', 1, null, '', 60, 'error', false, 'Europe/Berlin', static function (): void {});
		$t->assertSame(60, $updated['interval_minutes'], 'Updating existing rule succeeds even when user is at cap');
		$t->assertSame('Europe/Berlin', $updated['timezone'], 'Updated timezone persisted');

		// Another user can still create their own rules independently.
		$bobRule = $rules->save(null, 'bob', 3, null, '', 15, 'none', false, 'UTC', static function (): void {});
		$t->assertSame('bob', $bobRule['user_id'], 'Different user can create rules while Alice is at cap');
	},

	'AutoImportRules::due interleaves due rules round-robin per user to prevent cross-tenant starvation' => function (TestRunner $t): void {
		[$rules, $db] = makeAutoImportRulesHarness();
		$now = 1760832000;
		enableUserImports($db, 'alice', true);
		enableUserImports($db, 'bob', true);
		enableUserImports($db, 'carol', true);

		$seq = 100;
		for ($i = 0; $i < 25; $i++) {
			insertImportRule($db, 'alice', 1, null, true, $now - 600 + $i, $seq++);
		}
		$bob1 = insertImportRule($db, 'bob', 3, null, true, $now - 300, $seq++);
		$bob2 = insertImportRule($db, 'bob', 3, null, true, $now - 299, $seq++);
		$carol1 = insertImportRule($db, 'carol', 4, null, true, $now - 100, $seq++);

		$due = $rules->due($now);
		$t->assertSame(AutoImportRules::DUE_BATCH_LIMIT, count($due), 'Global batch fills up to 20 rules');

		// Round 0 must serve all three users before Alice takes a second slot.
		$t->assertSame('alice', $due[0]['user_id'], 'Round 0 slot 0 goes to Alice (earliest next_run)');
		$t->assertSame('bob', $due[1]['user_id'], 'Round 0 slot 1 goes to Bob');
		$t->assertSame($bob1, $due[1]['id'], 'Bob gets his earliest due rule first');
		$t->assertSame('carol', $due[2]['user_id'], 'Round 0 slot 2 goes to Carol despite Alice having 25 older due rules');
		$t->assertSame($carol1, $due[2]['id'], 'Carol gets her due rule');

		// Round 1 serves remaining users with >=2 due rules.
		$t->assertSame('alice', $due[3]['user_id'], 'Round 1 slot 0 goes to Alice');
		$t->assertSame('bob', $due[4]['user_id'], 'Round 1 slot 1 goes to Bob');
		$t->assertSame($bob2, $due[4]['id'], 'Bob gets his second due rule');

		// Remaining 15 slots are filled by Alice without wasting batch capacity.
		for ($i = 5; $i < 20; $i++) {
			$t->assertSame('alice', $due[$i]['user_id'], 'Remaining slot ' . $i . ' fills with Alice due rule');
		}
	},

	'AutoImportRules::due returns all active non-archived due rules for a single user and ignores archived or disabled rules' => function (TestRunner $t): void {
		[$rules, $db] = makeAutoImportRulesHarness();
		$now = 1760832000;
		enableUserImports($db, 'alice', true);
		enableUserImports($db, 'bob', false);

		$expectedIds = [];
		$seq = 1;
		for ($i = 0; $i < 12; $i++) {
			$expectedIds[] = insertImportRule($db, 'alice', 1, 10, true, $now - 120 + ($i * 5), $seq++);
		}
		// Disabled rule, archived-area rule, future rule, and opted-out user rule must all stay excluded.
		insertImportRule($db, 'alice', 1, 10, false, $now - 500, $seq++);
		insertImportRule($db, 'alice', 1, 11, true, $now - 500, $seq++);
		insertImportRule($db, 'alice', 1, 10, true, $now + 300, $seq++);
		insertImportRule($db, 'bob', 3, null, true, $now - 500, $seq++);

		$due = $rules->due($now);
		$t->assertSame($expectedIds, array_column($due, 'id'), 'Single user receives all 12 active non-archived due rules in order');
	},

	'AutoImportRules::due progresses fairly across consecutive ticks when more than 20 users are due' => function (TestRunner $t): void {
		[$rules, $db] = makeAutoImportRulesHarness();
		$now = 1760832000;
		for ($u = 1; $u <= 25; $u++) {
			$uid = sprintf('user%02d', $u);
			$ws = 100 + $u;
			$db->pdo->exec("INSERT INTO cobudget_workspaces (id, user_id, name, is_default, is_hidden, created_at) VALUES ({$ws}, '{$uid}', 'Basis', 1, 0, 1000)");
			enableUserImports($db, $uid, true);
			insertImportRule($db, $uid, $ws, null, true, $now - 100 + $u, $u);
		}

		$batch1 = $rules->due($now, 20);
		$t->assertSame(20, count($batch1), 'First tick picks 20 earliest due users');
		$t->assertSame('user01', $batch1[0]['user_id'], 'Earliest user served first');
		$t->assertSame('user20', $batch1[19]['user_id'], '20th due user included in first batch');

		foreach ($batch1 as $rule) {
			$rules->schedule((int)$rule['id'], $now + 300);
		}

		$batch2 = $rules->due($now, 20);
		$t->assertSame(5, count($batch2), 'Second tick picks the remaining 5 waiting users');
		$t->assertSame(['user21', 'user22', 'user23', 'user24', 'user25'], array_column($batch2, 'user_id'), 'Remaining users are served on the next tick in fairness order');
	},
];
