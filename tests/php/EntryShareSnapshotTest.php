<?php

declare(strict_types=1);

namespace CoBudget\Tests;

require_once __DIR__ . '/BulkImportContractTest.php';
require_once dirname(__DIR__, 2) . '/lib/Service/EntryShareCalculator.php';
require_once dirname(__DIR__, 2) . '/lib/Service/EntryShareService.php';

use CoBudget\Tests\Support\TestRunner;
use OCA\CoBudget\Service\EntryShareCalculator;
use OCA\CoBudget\Service\EntryShareService;

return [
	'Entry share snapshots preserve exact cents for a 50/50 split' => function (TestRunner $t): void {
		$allocations = EntryShareCalculator::calculate(
			5287,
			'project_shares',
			null,
			'user-a',
			['user-a' => 5000, 'user-b' => 5000],
		);

		$t->assertSame(2644, $allocations['user-a']['amount_cents'], 'The first deterministic member should receive the half-up remainder cent');
		$t->assertSame(2643, $allocations['user-b']['amount_cents'], 'The final member should receive the exact residual');
		$t->assertSame(5287, array_sum(array_column($allocations, 'amount_cents')), 'Stored member amounts must equal the original payment exactly');
		$t->assertSame(10000, array_sum(array_column($allocations, 'share_basis_points')), 'Stored member percentages must equal 100 percent exactly');
	},

	'Entry share snapshots normalize arbitrary member weights deterministically' => function (TestRunner $t): void {
		$allocations = EntryShareCalculator::calculate(
			100,
			'project_shares',
			null,
			'user-a',
			['user-a' => 1, 'user-b' => 1, 'user-c' => 1],
		);

		$t->assertSame([3333, 3333, 3334], array_column($allocations, 'share_basis_points'), 'Equal weights should normalize to exact basis points in stable member order');
		$t->assertSame([33, 33, 34], array_column($allocations, 'amount_cents'), 'Residual cents should be assigned without losing or inventing money');
	},

	'Cumulative rounding alternates remainder cents for equal shares' => function (TestRunner $t): void {
		$balances = ['user-a' => 0, 'user-b' => 0];
		$totals = ['user-a' => 0, 'user-b' => 0];
		for ($payment = 0; $payment < 8; $payment++) {
			$allocations = EntryShareCalculator::calculate(
				1,
				'project_shares',
				null,
				'user-a',
				['user-a' => 5000, 'user-b' => 5000],
				$balances,
			);
			foreach ($allocations as $userId => $allocation) {
				$totals[$userId] += $allocation['amount_cents'];
				$balances[$userId] += $allocation['share_basis_points'] - ($allocation['amount_cents'] * 10000);
			}
		}

		$t->assertSame(['user-a' => 4, 'user-b' => 4], $totals, 'Equal members should alternate odd remainder cents instead of always favoring the first member');
		$t->assertSame(['user-a' => 0, 'user-b' => 0], $balances, 'An even sequence of equal odd-cent payments should fully clear its rounding balance');
	},

	'Cumulative rounding converges for unequal shares' => function (TestRunner $t): void {
		$balances = ['user-a' => 0, 'user-b' => 0];
		$totals = ['user-a' => 0, 'user-b' => 0];
		for ($payment = 0; $payment < 10; $payment++) {
			$allocations = EntryShareCalculator::calculate(
				1,
				'project_shares',
				null,
				'user-a',
				['user-a' => 7000, 'user-b' => 3000],
				$balances,
			);
			foreach ($allocations as $userId => $allocation) {
				$totals[$userId] += $allocation['amount_cents'];
				$balances[$userId] += $allocation['share_basis_points'] - ($allocation['amount_cents'] * 10000);
			}
		}

		$t->assertSame(['user-a' => 7, 'user-b' => 3], $totals, 'A 70/30 split should remain exact over a sequence of small payments');
		$t->assertSame(['user-a' => 0, 'user-b' => 0], $balances, 'The exact 70/30 sequence should end without residual bias');
	},

	'Cumulative rounding rotates across more than two members' => function (TestRunner $t): void {
		$balances = ['user-a' => 0, 'user-b' => 0, 'user-c' => 0];
		$totals = ['user-a' => 0, 'user-b' => 0, 'user-c' => 0];
		for ($payment = 0; $payment < 3; $payment++) {
			$allocations = EntryShareCalculator::calculate(
				1,
				'project_shares',
				null,
				'user-a',
				['user-a' => 1, 'user-b' => 1, 'user-c' => 1],
				$balances,
			);
			foreach ($allocations as $userId => $allocation) {
				$totals[$userId] += $allocation['amount_cents'];
				$balances[$userId] += $allocation['share_basis_points'] - ($allocation['amount_cents'] * 10000);
			}
		}

		$t->assertSame(['user-a' => 1, 'user-b' => 1, 'user-c' => 1], $totals, 'Three equal members should each receive one remainder cent over three indivisible payments');
	},

	'Single-user share snapshots assign the complete payment to the selected member' => function (TestRunner $t): void {
		$allocations = EntryShareCalculator::calculate(
			12345,
			'single_user',
			'user-b',
			'user-a',
			['user-a' => 5000, 'user-b' => 5000],
		);

		$t->assertSame([
			'user-b' => [
				'share_basis_points' => 10000,
				'amount_cents' => 12345,
			],
		], $allocations, 'Single-user allocation should ignore the area default percentages');
	},

	'Zero-percent members receive no personal amount' => function (TestRunner $t): void {
		$allocations = EntryShareCalculator::calculate(
			2500,
			'project_shares',
			null,
			'user-a',
			['user-a' => 10000, 'user-b' => 0],
		);

		$t->assertSame(2500, $allocations['user-a']['amount_cents'], 'The positive member should retain the complete amount');
		$t->assertSame(0, $allocations['user-b']['amount_cents'], 'A zero-percent member should receive exactly zero cents');
		$t->assertSame(2500, array_sum(array_column($allocations, 'amount_cents')), 'Zero-percent allocations must not lose or duplicate money');
	},

	'Entry share snapshots fall back safely when member shares are missing' => function (TestRunner $t): void {
		$allocations = EntryShareCalculator::calculate(999, 'project_shares', null, 'payer', []);

		$t->assertSame(999, $allocations['payer']['amount_cents'], 'A missing member list should preserve the payment for its payer');
		$t->assertSame(10000, $allocations['payer']['share_basis_points'], 'The fallback payer should receive the complete basis-point share');
	},

	'Payment share snapshots are wired into writes, settlements, exports, and cleanup' => function (TestRunner $t): void {
		$migration = $t->read('lib/Migration/Version000001Date20260713000000.php');
		$roundingMigration = $migration;
		$entryController = $t->read('lib/Controller/EntryController.php');
		$projectController = $t->read('lib/Controller/ProjectController.php');
		$backupService = $t->read('lib/Service/BackupService.php');
		$shareService = $t->read('lib/Service/EntryShareService.php');
		$recurringJob = $t->read('lib/Service/RecurringPaymentService.php');
		$resetService = $t->read('lib/Service/UserResetService.php');
		$workspaceController = $t->read('lib/Controller/WorkspaceController.php');

		$t->assertContains("createTable('cobudget_entry_shares')", $migration, 'The migration should create the immutable payment-share table');
		$t->assertContains("addUniqueIndex(['entry_id', 'user_id']", $migration, 'Each payment/member snapshot should be unique');
		$t->assertContains("'rounding_residual_units'", $roundingMigration, 'Existing payment snapshots should be upgraded with their exact rounding residual');
		$t->assertContains("'expense_rounding_units'", $roundingMigration, 'Area members should persist separate expense rounding balances');
		$t->assertContains("'income_rounding_units'", $roundingMigration, 'Area members should persist separate income rounding balances');
		$t->assertContains('$this->entryProjectionService->syncSharedEntry($id)', $entryController, 'Shared payment creates and edits should refresh snapshots and locked personal payments together');
		$t->assertContains("array_key_exists('snapshot_share_cents'", $projectController, 'Area balances should prefer stored personal cents');
		$overviewBalance = $t->methodBody('lib/Controller/ProjectController.php', 'calculatePersonalBalance');
		$t->assertContains("'entry_kind'", $overviewBalance, 'Area overview balances must load the shared-entry marker needed to attach exact personal share snapshots');
		$t->assertContains('attachPersonalShares($entries, $userId)', $overviewBalance, 'Area overview balances must use the same stored personal share cents as area details');
		$dashboardProjects = $t->methodBody('lib/Controller/EntryController.php', 'fetchOpenSharedEntriesByProjectIds');
		$t->assertContains("'entry_kind'", $dashboardProjects, 'Dashboard area balances must load the shared-entry marker needed to attach exact personal share snapshots');
		$projectDashboard = $t->methodBody('lib/Controller/ProjectController.php', 'calculateProjectDashboard');
		$t->assertContains("'entry_kind'", $projectDashboard, 'Area dashboard metrics must load the entry kind before attaching exact personal share snapshots');
		$analyticsEntries = $t->methodBody('lib/Controller/AnalyticsController.php', 'loadSharedProjectEntries');
		$t->assertContains("'e.entry_kind'", $analyticsEntries, 'Shared analytics must load the entry kind before attaching exact personal share snapshots');
		$t->assertContains("'cobudget_entry_shares'", $backupService, 'Backup and restore should include exact share snapshots');
		$t->assertContains("'expense_rounding_units'", $backupService, 'Full backups should preserve member expense rounding balances');
		$t->assertContains("'rounding_residual_units'", $backupService, 'Full backups should preserve each payment snapshots exact residual contribution');
		$t->assertContains('$storedEntryShares[$entryId][$sourceUserId]', $backupService, 'Personal imports should use the exported exact personal amount');
		$personalShares = $t->methodBody('lib/Service/EntryShareService.php', 'personalSharesForEntries');
		$t->assertContains("groupBy('entry_id')", $personalShares, 'Snapshot existence should be loaded without transferring every member allocation');
		$t->assertContains('$shares[$entryId] = 0', $personalShares, 'A payment snapshot without the current member must resolve to an exact zero share');
		$t->assertContains("andWhere(\$qb->expr()->eq('user_id'", $personalShares, 'Only the current members amount should be loaded after snapshot existence is known');
		$t->assertContains('$allocationState[\'rounding_balances\']', $shareService, 'New allocations should account for the areas cumulative rounding balance');
		$t->assertContains('adjustRoundingBalances($projectId, $oldShareRows, -1)', $shareService, 'Editing a shared payment should first reverse its former rounding contribution');
		$t->assertContains('$this->entryProjectionService->syncSharedEntry($newEntryId)', $recurringJob, 'Generated recurring shared payments should create their own snapshots and personal payments');
		$t->assertContains('$this->entryShareService->sharesForEntries', $resetService, 'Reset transfers should preserve stored member amounts');
		$t->assertContains('$this->entryShareService->deleteForEntries($entryIds)', $workspaceController, 'Workspace cleanup should remove payment-share rows before payments');
	},

	'Changing area defaults does not rewrite existing payment snapshots' => function (TestRunner $t): void {
		$updateShares = $t->methodBody('lib/Controller/ProjectController.php', 'updateShares');

		$t->assertNotContains('syncEntry', $updateShares, 'Changing area defaults must affect only future or explicitly edited payments');
		$t->assertNotContains('cobudget_entry_shares', $updateShares, 'Area-default updates must not rewrite historical payment allocations');
		$t->assertContains('resetRoundingBalancesForProject($id)', $updateShares, 'A changed default split should begin a fresh cumulative rounding period');
	},

	'Three equal members rotate remainder cents and 33.34 percent across 100 EUR payments' => function (TestRunner $t): void {
		$shares = ['user-a' => 3334, 'user-b' => 3333, 'user-c' => 3333];
		$balances = ['user-a' => 0, 'user-b' => 0, 'user-c' => 0];
		$totals = ['user-a' => 0, 'user-b' => 0, 'user-c' => 0];
		$snapshots = [];

		for ($payment = 0; $payment < 3; $payment++) {
			$allocations = EntryShareCalculator::calculateWithResiduals(
				10000,
				'project_shares',
				null,
				'user-a',
				$shares,
				$balances,
			);
			$snapshots[] = $allocations;
			foreach ($allocations as $userId => $allocation) {
				$totals[$userId] += $allocation['amount_cents'];
				$balances[$userId] += $allocation['rounding_residual_units'];
			}
		}

		$t->assertSame([3334, 3333, 3333], array_column($snapshots[0], 'amount_cents'), 'First 100 EUR payment gives user-a 33.34 EUR');
		$t->assertSame([3334, 3333, 3333], array_column($snapshots[0], 'share_basis_points'), 'First 100 EUR payment assigns 33.34% to user-a');
		$t->assertSame([3333, 3334, 3333], array_column($snapshots[1], 'amount_cents'), 'Second 100 EUR payment rotates 33.34 EUR to user-b');
		$t->assertSame([3333, 3334, 3333], array_column($snapshots[1], 'share_basis_points'), 'Second 100 EUR payment rotates 33.34% to user-b');
		$t->assertSame([3333, 3333, 3334], array_column($snapshots[2], 'amount_cents'), 'Third 100 EUR payment rotates 33.34 EUR to user-c');
		$t->assertSame([3333, 3333, 3334], array_column($snapshots[2], 'share_basis_points'), 'Third 100 EUR payment rotates 33.34% to user-c');
		$t->assertSame(['user-a' => 10000, 'user-b' => 10000, 'user-c' => 10000], $totals, 'Three 100 EUR payments total exactly 100.00 EUR per member');
		$t->assertSame(['user-a' => 0, 'user-b' => 0, 'user-c' => 0], $balances, 'Three equal payments return cumulative rounding balances to zero');
	},

	'Three equal members keep mixed-amount payments within 1 cent and converge exactly' => function (TestRunner $t): void {
		$shares = ['user-a' => 3334, 'user-b' => 3333, 'user-c' => 3333];
		$balances = ['user-a' => 0, 'user-b' => 0, 'user-c' => 0];
		$totals = ['user-a' => 0, 'user-b' => 0, 'user-c' => 0];
		$amounts = [100000, 1000, 1000];
		$firstAllocation = null;

		foreach ($amounts as $index => $amountCents) {
			$allocations = EntryShareCalculator::calculateWithResiduals(
				$amountCents,
				'project_shares',
				null,
				'user-a',
				$shares,
				$balances,
			);
			if ($index === 0) {
				$firstAllocation = $allocations;
			}
			foreach ($allocations as $userId => $allocation) {
				$totals[$userId] += $allocation['amount_cents'];
				$balances[$userId] += $allocation['rounding_residual_units'];
			}
		}

		$t->assertSame([33334, 33333, 33333], array_column($firstAllocation, 'amount_cents'), '1000 EUR payment only differs by 1 cent instead of 10 cents');
		$t->assertSame(['user-a' => 34000, 'user-b' => 34000, 'user-c' => 34000], $totals, '1020 EUR across mixed payments splits to exactly 340 EUR each');
		$t->assertSame(['user-a' => 0, 'user-b' => 0, 'user-c' => 0], $balances, 'Mixed payments summing to a multiple of 3 cents balance to zero');
	},

	'Equal active subset with zero-percent member rotates only among positive members' => function (TestRunner $t): void {
		$shares = ['user-a' => 3334, 'user-b' => 3333, 'user-c' => 3333, 'user-d' => 0];
		$balances = ['user-a' => 0, 'user-b' => 0, 'user-c' => 0, 'user-d' => 0];
		$totals = ['user-a' => 0, 'user-b' => 0, 'user-c' => 0, 'user-d' => 0];

		for ($payment = 0; $payment < 3; $payment++) {
			$allocations = EntryShareCalculator::calculateWithResiduals(
				10000,
				'project_shares',
				null,
				'user-a',
				$shares,
				$balances,
			);
			$t->assertSame(0, $allocations['user-d']['amount_cents'], 'Zero-percent member receives 0 cents');
			$t->assertSame(0, $allocations['user-d']['share_basis_points'], 'Zero-percent member retains 0 basis points');
			foreach ($allocations as $userId => $allocation) {
				$totals[$userId] += $allocation['amount_cents'];
				$balances[$userId] += $allocation['rounding_residual_units'];
			}
		}

		$t->assertSame(['user-a' => 10000, 'user-b' => 10000, 'user-c' => 10000, 'user-d' => 0], $totals, 'Positive subset splits equally while zero member stays at 0');
	},

	'Legacy whole-percent and custom fractional splits preserve exact configured percentages' => function (TestRunner $t): void {
		$legacy = EntryShareCalculator::calculateWithResiduals(
			10000,
			'project_shares',
			null,
			'user-a',
			['user-a' => 3400, 'user-b' => 3300, 'user-c' => 3300],
		);
		$t->assertSame([3400, 3300, 3300], array_column($legacy, 'amount_cents'), 'Explicit legacy 34/33/33 split keeps its configured percentages');
		$t->assertSame([3400, 3300, 3300], array_column($legacy, 'share_basis_points'), 'Explicit legacy 34/33/33 split does not override basis points');

		$custom = EntryShareCalculator::calculateWithResiduals(
			10000,
			'project_shares',
			null,
			'user-a',
			['user-a' => 5058, 'user-b' => 4942],
		);
		$t->assertSame([5058, 4942], array_column($custom, 'amount_cents'), 'Custom fractional split preserves exact 50.58% / 49.42% amounts');
		$t->assertSame([5058, 4942], array_column($custom, 'share_basis_points'), 'Custom fractional split preserves exact basis points');
	},

	'EntryShareService persists rotating 33.34 percent snapshots and reverses residuals on delete' => function (TestRunner $t): void {
		$db = new BulkImportTestDatabase();
		$db->pdo->exec("INSERT INTO cobudget_projects (id, name, owner_id, workspace_id) VALUES (10, 'WG', 'alice', 1)");
		$db->pdo->exec("INSERT INTO cobudget_members (project_id, user_id, share_basis_points, personal_workspace_id) VALUES (10, 'alice', 3334, 1), (10, 'bob', 3333, 2), (10, 'carol', 3333, 3)");
		$db->pdo->exec("INSERT INTO cobudget_entries (id, user_id, project_id, entry_kind, type, amount, amount_cents, date, split_mode, workspace_id) VALUES
			(1, 'alice', 10, 'shared', 'expense', '100.00', 10000, 1700000000, 'project_shares', 1),
			(2, 'bob', 10, 'shared', 'expense', '100.00', 10000, 1700000100, 'project_shares', 1),
			(3, 'carol', 10, 'shared', 'income', '100.00', 10000, 1700000200, 'project_shares', 1),
			(4, 'carol', 10, 'shared', 'expense', '100.00', 10000, 1700000300, 'project_shares', 1)");

		$service = new EntryShareService($db);
		$service->syncEntry(1);
		$service->syncEntry(2);
		$service->syncEntry(3);

		$sharesFor = static function (int $entryId) use ($db): array {
			$stmt = $db->pdo->prepare('SELECT user_id, share_basis_points, amount_cents FROM cobudget_entry_shares WHERE entry_id = ? ORDER BY id ASC');
			$stmt->execute([$entryId]);
			$out = [];
			foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
				$out[$row['user_id']] = [
					'share_basis_points' => (int)$row['share_basis_points'],
					'amount_cents' => (int)$row['amount_cents'],
				];
			}
			return $out;
		};

		$t->assertSame([
			'alice' => ['share_basis_points' => 3334, 'amount_cents' => 3334],
			'bob' => ['share_basis_points' => 3333, 'amount_cents' => 3333],
			'carol' => ['share_basis_points' => 3333, 'amount_cents' => 3333],
		], $sharesFor(1), 'First expense gives alice 33.34% and 33.34 EUR');
		$t->assertSame([
			'alice' => ['share_basis_points' => 3333, 'amount_cents' => 3333],
			'bob' => ['share_basis_points' => 3334, 'amount_cents' => 3334],
			'carol' => ['share_basis_points' => 3333, 'amount_cents' => 3333],
		], $sharesFor(2), 'Second expense rotates 33.34% and 33.34 EUR to bob');
		$t->assertSame([
			'alice' => ['share_basis_points' => 3334, 'amount_cents' => 3334],
			'bob' => ['share_basis_points' => 3333, 'amount_cents' => 3333],
			'carol' => ['share_basis_points' => 3333, 'amount_cents' => 3333],
		], $sharesFor(3), 'Income bucket starts independently from expense rotation');

		$service->deleteForEntry(2);
		$service->syncEntry(4);
		$t->assertSame([
			'alice' => ['share_basis_points' => 3333, 'amount_cents' => 3333],
			'bob' => ['share_basis_points' => 3334, 'amount_cents' => 3334],
			'carol' => ['share_basis_points' => 3333, 'amount_cents' => 3333],
		], $sharesFor(4), 'Deleting entry 2 restores the rounding balance so entry 4 gives bob 33.34%');

		$service->syncEntry(2);
		$t->assertSame([
			'alice' => ['share_basis_points' => 3333, 'amount_cents' => 3333],
			'bob' => ['share_basis_points' => 3333, 'amount_cents' => 3333],
			'carol' => ['share_basis_points' => 3334, 'amount_cents' => 3334],
		], $sharesFor(2), 'Adding the third expense completes the cycle on carol with 33.34%');

		$units = $db->pdo->query('SELECT user_id, expense_rounding_units, income_rounding_units FROM cobudget_members WHERE project_id = 10 ORDER BY id ASC')->fetchAll(\PDO::FETCH_ASSOC);
		$t->assertSame([
			['user_id' => 'alice', 'expense_rounding_units' => 0, 'income_rounding_units' => -2],
			['user_id' => 'bob', 'expense_rounding_units' => 0, 'income_rounding_units' => 1],
			['user_id' => 'carol', 'expense_rounding_units' => 0, 'income_rounding_units' => 1],
		], array_map(static fn (array $r): array => [
			'user_id' => $r['user_id'],
			'expense_rounding_units' => (int)$r['expense_rounding_units'],
			'income_rounding_units' => (int)$r['income_rounding_units'],
		], $units), 'Three expenses return expense rounding units to zero while keeping income units isolated');
	},
];
