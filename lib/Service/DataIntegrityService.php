<?php

declare(strict_types=1);

namespace OCA\CoBudget\Service;

use OCP\IDBConnection;
use OCP\IL10N;

class DataIntegrityService {
	private const REFERENCE_CHECKS = [
		[
			'sourceTable' => 'cobudget_categories',
			'sourceLabel' => 'Subcategories',
			'column' => 'parent_category_id',
			'targetTable' => 'cobudget_categories',
			'targetLabel' => 'Main category',
			'repairAction' => 'clear',
		],
		[
			'sourceTable' => 'cobudget_payment_partners',
			'sourceLabel' => 'Payment partners',
			'column' => 'parent_payment_partner_id',
			'targetTable' => 'cobudget_payment_partners',
			'targetLabel' => 'Payment partner',
			'repairAction' => 'clear',
		],
		[
			'sourceTable' => 'cobudget_entries',
			'sourceLabel' => 'Payments',
			'column' => 'category_id',
			'targetTable' => 'cobudget_categories',
			'targetLabel' => 'Category',
			'repairAction' => 'clear',
		],
		[
			'sourceTable' => 'cobudget_entries',
			'sourceLabel' => 'Payments',
			'column' => 'payment_partner_id',
			'targetTable' => 'cobudget_payment_partners',
			'targetLabel' => 'Payment partner',
			'repairAction' => 'clear',
		],
		[
			'sourceTable' => 'cobudget_entries',
			'sourceLabel' => 'Payments',
			'column' => 'project_id',
			'targetTable' => 'cobudget_projects',
			'targetLabel' => 'Area',
			'repairAction' => 'clear',
		],
		[
			'sourceTable' => 'cobudget_entries',
			'sourceLabel' => 'Payments',
			'column' => 'source_entry_id',
			'targetTable' => 'cobudget_entries',
			'targetLabel' => 'Shared source payment',
			'repairAction' => 'clear',
		],
		[
			'sourceTable' => 'cobudget_entries',
			'sourceLabel' => 'Payments',
			'column' => 'settlement_id',
			'targetTable' => 'cobudget_settlements',
			'targetLabel' => 'Settlement',
			'repairAction' => 'clear',
		],
		[
			'sourceTable' => 'cobudget_entry_shares',
			'sourceLabel' => 'Stored payment shares',
			'column' => 'entry_id',
			'targetTable' => 'cobudget_entries',
			'targetLabel' => 'Payment',
			'repairAction' => 'delete',
		],
		[
			'sourceTable' => 'cobudget_entry_shares',
			'sourceLabel' => 'Stored payment shares',
			'column' => 'personal_entry_id',
			'targetTable' => 'cobudget_entries',
			'targetLabel' => 'Personal payment projection',
			'repairAction' => 'clear',
		],
		[
			'sourceTable' => 'cobudget_entry_attachments',
			'sourceLabel' => 'Receipt paths',
			'column' => 'entry_id',
			'targetTable' => 'cobudget_entries',
			'targetLabel' => 'Payment',
			'repairAction' => 'delete',
		],
		[
			'sourceTable' => 'cobudget_entry_attachments',
			'sourceLabel' => 'Receipt paths',
			'column' => 'workspace_id',
			'targetTable' => 'cobudget_workspaces',
			'targetLabel' => 'Workspace',
			'repairAction' => 'delete',
		],
		[
			'sourceTable' => 'cobudget_entry_history',
			'sourceLabel' => 'Payment history',
			'column' => 'entry_id',
			'targetTable' => 'cobudget_entries',
			'targetLabel' => 'Payment',
			'repairAction' => 'delete',
		],
		[
			'sourceTable' => 'cobudget_entry_history',
			'sourceLabel' => 'Payment history',
			'column' => 'workspace_id',
			'targetTable' => 'cobudget_workspaces',
			'targetLabel' => 'Workspace',
			'repairAction' => 'delete',
		],
		[
			'sourceTable' => 'cobudget_entry_history',
			'sourceLabel' => 'Payment history',
			'column' => 'project_id',
			'targetTable' => 'cobudget_projects',
			'targetLabel' => 'Area',
			'repairAction' => 'delete',
		],
		[
			'sourceTable' => 'cobudget_hashtags',
			'sourceLabel' => 'Hashtags',
			'column' => 'workspace_id',
			'targetTable' => 'cobudget_workspaces',
			'targetLabel' => 'Workspace',
			'repairAction' => 'deleteHashtag',
		],
		[
			'sourceTable' => 'cobudget_entry_hashtags',
			'sourceLabel' => 'Hashtag assignments',
			'column' => 'entry_id',
			'targetTable' => 'cobudget_entries',
			'targetLabel' => 'Payment',
			'repairAction' => 'delete',
		],
		[
			'sourceTable' => 'cobudget_entry_hashtags',
			'sourceLabel' => 'Hashtag assignments',
			'column' => 'hashtag_id',
			'targetTable' => 'cobudget_hashtags',
			'targetLabel' => 'Hashtag',
			'repairAction' => 'delete',
		],
		[
			'sourceTable' => 'cobudget_entry_hashtags',
			'sourceLabel' => 'Hashtag assignments',
			'column' => 'workspace_id',
			'targetTable' => 'cobudget_workspaces',
			'targetLabel' => 'Workspace',
			'repairAction' => 'delete',
		],
		[
			'sourceTable' => 'cobudget_members',
			'sourceLabel' => 'Area members',
			'column' => 'project_id',
			'targetTable' => 'cobudget_projects',
			'targetLabel' => 'Area',
			'repairAction' => 'delete',
		],
		[
			'sourceTable' => 'cobudget_members',
			'sourceLabel' => 'Area members',
			'column' => 'personal_workspace_id',
			'targetTable' => 'cobudget_workspaces',
			'targetLabel' => 'Personal workspace',
			'repairAction' => 'clear',
		],
		[
			'sourceTable' => 'cobudget_settlements',
			'sourceLabel' => 'Settlements',
			'column' => 'project_id',
			'targetTable' => 'cobudget_projects',
			'targetLabel' => 'Area',
			'repairAction' => 'deleteSettlement',
		],
		[
			'sourceTable' => 'cobudget_settlements',
			'sourceLabel' => 'Settlements',
			'column' => 'workspace_id',
			'targetTable' => 'cobudget_workspaces',
			'targetLabel' => 'Workspace',
			'repairAction' => 'deleteSettlement',
		],
		[
			'sourceTable' => 'cobudget_settlement_balances',
			'sourceLabel' => 'Settlement balances',
			'column' => 'settlement_id',
			'targetTable' => 'cobudget_settlements',
			'targetLabel' => 'Settlement',
			'repairAction' => 'delete',
		],
		[
			'sourceTable' => 'cobudget_settlement_transfers',
			'sourceLabel' => 'Repayments',
			'column' => 'settlement_id',
			'targetTable' => 'cobudget_settlements',
			'targetLabel' => 'Settlement',
			'repairAction' => 'delete',
		],
		[
			'sourceTable' => 'cobudget_budget_goals',
			'sourceLabel' => 'Budget goals',
			'column' => 'workspace_id',
			'targetTable' => 'cobudget_workspaces',
			'targetLabel' => 'Workspace',
			'repairAction' => 'deleteBudgetGoal',
		],
		// Budget history deliberately survives goal deletion. A missing goal (or
		// the zero reference used after restore) is not an orphan to delete.
		[
			'sourceTable' => 'cobudget_budget_snapshots',
			'sourceLabel' => 'Budget history',
			'column' => 'workspace_id',
			'targetTable' => 'cobudget_workspaces',
			'targetLabel' => 'Workspace',
			'repairAction' => 'delete',
		],
		[
			'sourceTable' => 'cobudget_api_tokens',
			'sourceLabel' => 'API keys',
			'column' => 'workspace_id',
			'targetTable' => 'cobudget_workspaces',
			'targetLabel' => 'Workspace',
			'repairAction' => 'delete',
		],
	];

	private const DUPLICATE_NAME_CHECKS = [
		[
			'table' => 'cobudget_categories',
			'label' => 'Category',
		],
		[
			'table' => 'cobudget_payment_partners',
			'label' => 'Payment partner',
		],
	];

	private const MERGE_TARGETS = [
		'category' => [
			'table' => 'cobudget_categories',
			'label' => 'Category',
			'referenceColumn' => 'category_id',
			'criteriaField' => 'categoryId',
		],
		'payment_partner' => [
			'table' => 'cobudget_payment_partners',
			'label' => 'Payment partner',
			'referenceColumn' => 'payment_partner_id',
			'criteriaField' => null,
		],
	];

	/** @var array<string, bool> */
	private array $existsCache = [];

	public function __construct(
		private IDBConnection $db,
		private IL10N $l10n,
	) {
	}

	public function inspect(): array {
		$orphanReferences = $this->orphanReferences();
		$duplicateVisibleNames = $this->duplicateVisibleNames();
		$projectionIssues = $this->projectionIssues();

		return [
			'orphanReferences' => $orphanReferences,
			'orphanReferenceCount' => $this->sumIssueCounts($orphanReferences),
			'duplicateVisibleNames' => $duplicateVisibleNames,
			'duplicateVisibleNameCount' => $this->sumIssueCounts($duplicateVisibleNames),
			'projectionIssues' => $projectionIssues,
			'projectionIssueCount' => count($projectionIssues),
			'repairedReferences' => 0,
		];
	}

	public function assertProjectionIntegrity(): void {
		ProjectionGraphValidator::assertValid($this->projectionTables());
	}

	public function repair(?array $report = null): array {
		$report ??= $this->inspect();
		$repairedReferences = 0;

		$this->db->beginTransaction();
		try {
			foreach ($report['orphanReferences'] ?? [] as $issue) {
				$ids = array_map('intval', $issue['ids'] ?? []);
				if ($ids === []) {
					continue;
				}

				$action = (string)($issue['repairAction'] ?? 'clear');
				if ($action === 'delete') {
					$repairedReferences += $this->deleteRows((string)$issue['sourceTable'], $ids);
					continue;
				}
				if ($action === 'deleteSettlement') {
					$repairedReferences += $this->deleteSettlementGroups($ids);
					continue;
				}
				if ($action === 'deleteBudgetGoal') {
					$repairedReferences += $this->deleteBudgetGoals($ids);
					continue;
				}
				if ($action === 'deleteHashtag') {
					$repairedReferences += $this->deleteHashtags($ids);
					continue;
				}

				$repairedReferences += $this->clearReference((string)$issue['sourceTable'], (string)$issue['column'], $ids);
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}

		$after = $this->inspect();
		$after['repairedReferences'] = $repairedReferences;
		$after['previousOrphanReferences'] = $report['orphanReferences'] ?? [];

		return $after;
	}

	public function mergeDuplicate(string $kind, int $keepId, array $mergeIds): array {
		if (!isset(self::MERGE_TARGETS[$kind])) {
			throw new \InvalidArgumentException('Unknown duplicate type.');
		}

		$mergeIds = array_values(array_unique(array_filter(array_map('intval', $mergeIds), static fn (int $id): bool => $id > 0)));
		if ($keepId <= 0 || $mergeIds === []) {
			throw new \InvalidArgumentException('Please specify a target ID and at least one duplicate ID.');
		}
		if (in_array($keepId, $mergeIds, true)) {
			throw new \InvalidArgumentException('The target ID cannot also be removed.');
		}

		$target = self::MERGE_TARGETS[$kind];
		$table = (string)$target['table'];
		$referenceColumn = (string)$target['referenceColumn'];
		$this->db->beginTransaction();
		try {
			// Serialize with hierarchy edits and deletes before inspecting the target and siblings.
			if ($this->db->getDatabaseProvider() !== 'sqlite') {
				$lock = $this->db->getQueryBuilder();
				$lock->select('id')->from($table)
					->where($lock->expr()->in('id', $lock->createNamedParameter([...$mergeIds, $keepId], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)))
					->orderBy('id')->forUpdate();
				$lock->executeQuery()->closeCursor();
			}
			$keepRow = $this->nameRowById($table, $keepId);
			if ($keepRow === null) {
				throw new \InvalidArgumentException('Target record not found.');
			}

			foreach ($mergeIds as $mergeId) {
				$mergeRow = $this->nameRowById($table, $mergeId);
				if ($mergeRow === null) {
					throw new \InvalidArgumentException($this->l10n->t('Duplicate record %s not found.', [$mergeId]));
				}
				$this->assertRowsCanBeMerged($keepRow, $mergeRow);
			}

			$result = [
				'kind' => $kind,
				'label' => $this->l10n->t((string)$target['label']),
				'name' => trim((string)$keepRow['name']),
				'type' => (string)($keepRow['type'] ?? ''),
				'keepId' => $keepId,
				'mergedIds' => $mergeIds,
				'entriesUpdated' => 0,
				'budgetGoalsUpdated' => 0,
				'subcategoriesUpdated' => 0,
				'areaVisibilityUpdated' => 0,
				'removedRows' => 0,
			];

			$result['entriesUpdated'] = $this->replaceReferences('cobudget_entries', $referenceColumn, $keepId, $mergeIds);
			if ($target['criteriaField'] !== null) {
				$result['budgetGoalsUpdated'] = $this->replaceBudgetCriteriaReferences((string)$target['criteriaField'], $keepId, $mergeIds);
			}
			if ($kind === 'category') {
				$result['subcategoriesUpdated'] = $this->replaceReferences('cobudget_categories', 'parent_category_id', $keepId, $mergeIds);
				$result['areaVisibilityUpdated'] = $this->replaceProjectHiddenLookupReferences('hidden_category_ids', $keepId, $mergeIds);
			}
			if ($kind === 'payment_partner') {
				$result['subpartnersUpdated'] = $this->replaceReferences('cobudget_payment_partners', 'parent_payment_partner_id', $keepId, $mergeIds);
				$result['areaVisibilityUpdated'] = $this->replaceProjectHiddenLookupReferences('hidden_payment_partner_ids', $keepId, $mergeIds);
			}
			$result['removedRows'] = $this->deleteRows($table, $mergeIds);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}

		return $result;
	}

	private function orphanReferences(): array {
		$issues = [];

		foreach (self::REFERENCE_CHECKS as $check) {
			$ids = $this->sourceIdsWithInvalidReference((string)$check['sourceTable'], (string)$check['column'], (string)$check['targetTable']);
			if ($ids === []) {
				continue;
			}

			$issues[] = [
				'sourceTable' => (string)$check['sourceTable'],
				'sourceLabel' => $this->l10n->t((string)$check['sourceLabel']),
				'column' => (string)$check['column'],
				'targetTable' => (string)$check['targetTable'],
				'targetLabel' => $this->l10n->t((string)$check['targetLabel']),
				'ids' => $ids,
				'count' => count($ids),
				'repairable' => true,
				'repairAction' => (string)($check['repairAction'] ?? 'clear'),
			];
		}

		return $issues;
	}

	/** @return list<int> IDs with a missing, nested or incompatible root. */
	public function invalidLookupParentIds(array $rows, string $parentColumn): array {
		$byId = array_column($rows, null, 'id');
		$invalid = [];
		foreach ($byId as $id => $row) {
			if (!isset($row[$parentColumn])) {
				continue;
			}
			$parent = $byId[(int)$row[$parentColumn]] ?? null;
			if ($parent === null || isset($parent[$parentColumn]) || ($parent['type'] ?? '') !== ($row['type'] ?? '')) {
				$invalid[] = (int)$id;
				continue;
			}
			if ($this->boolValue($parent['is_global'] ?? false)) {
				continue;
			}
			$workspace = $this->nullableId($row['workspace_id'] ?? null);
			$project = $this->nullableId($row['project_id'] ?? null);
			if ($this->boolValue($row['is_global'] ?? false) || $workspace === null
				|| $workspace !== $this->nullableId($parent['workspace_id'] ?? null)
				|| $project !== $this->nullableId($parent['project_id'] ?? null)
				|| ($project === null && (string)($row['user_id'] ?? '') !== (string)($parent['user_id'] ?? ''))) {
				$invalid[] = (int)$id;
			}
		}
		return $invalid;
	}

	private function sourceIdsWithInvalidReference(string $sourceTable, string $column, string $targetTable): array {
		if ($sourceTable === $targetTable && in_array($column, ['parent_category_id', 'parent_payment_partner_id'], true)) {
			return $this->invalidLookupParentIds($this->nameRows($sourceTable), $column);
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', $column)
			->from($sourceTable)
			->where($qb->expr()->isNotNull($column));

		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();

		$ids = [];
		foreach ($rows as $row) {
			$sourceId = (int)($row['id'] ?? 0);
			$targetId = (int)($row[$column] ?? 0);
			if ($sourceId <= 0) {
				continue;
			}
			if ($targetId <= 0 || !$this->rowExists($targetTable, $targetId)) {
				$ids[] = $sourceId;
			}
		}

		return $ids;
	}

	private function duplicateVisibleNames(): array {
		$issues = [];

		foreach (self::DUPLICATE_NAME_CHECKS as $check) {
			$table = (string)$check['table'];
			$groups = [];
			foreach ($this->nameRows($table) as $row) {
				$name = trim((string)($row['name'] ?? ''));
				if ($name === '') {
					continue;
				}

				if (!$this->isVisibleNameRow($row)) {
					continue;
				}

				$key = implode('|', [
					(string)($row['type'] ?? ''),
					$this->normalizeVisibleName($name),
					$this->duplicateScopeKey($row),
					(int)($row['parent_category_id'] ?? $row['parent_payment_partner_id'] ?? 0),
				]);
				if (!isset($groups[$key])) {
					$groups[$key] = [
						'table' => $table,
						'label' => $this->l10n->t((string)$check['label']),
						'name' => $name,
						'type' => (string)($row['type'] ?? ''),
						'scope' => $this->duplicateScopeDescription($row),
						'ids' => [],
					];
				}
				$groups[$key]['ids'][] = (int)($row['id'] ?? 0);
			}

			foreach ($groups as $group) {
				$ids = array_values(array_filter(array_unique($group['ids']), static fn (int $id): bool => $id > 0));
				if (count($ids) < 2) {
					continue;
				}

				$issues[] = [
					'table' => $group['table'],
					'label' => $group['label'],
					'name' => $group['name'],
					'type' => $group['type'],
					'scope' => $group['scope'],
					'ids' => $ids,
					'count' => count($ids),
					'repairable' => false,
				];
			}
		}

		return $issues;
	}

	private function nameRows(string $table): array {
		$columns = ['id', 'name', 'type', 'user_id', 'is_global', 'is_hidden', 'workspace_id', 'project_id'];
		if ($table === 'cobudget_categories') {
			$columns[] = 'parent_category_id';
		} else {
			$columns[] = 'parent_payment_partner_id';
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select(...$columns)
			->from($table);

		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();

		return $rows;
	}

	private function nameRowById(string $table, int $id): ?array {
		$columns = ['id', 'name', 'type', 'user_id', 'is_global', 'is_hidden', 'workspace_id', 'project_id'];
		if ($table === 'cobudget_categories') {
			$columns[] = 'parent_category_id';
		} else {
			$columns[] = 'parent_payment_partner_id';
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select(...$columns)
			->from($table)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \PDO::PARAM_INT)))
			->setMaxResults(1);

		$result = $qb->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();

		return is_array($row) ? $row : null;
	}

	private function assertRowsCanBeMerged(array $keepRow, array $mergeRow): void {
		if ((string)($keepRow['type'] ?? '') !== (string)($mergeRow['type'] ?? '')) {
			throw new \InvalidArgumentException('Duplicates can only be merged if they have the same type.');
		}

		$keepName = $this->normalizeVisibleName((string)($keepRow['name'] ?? ''));
		$mergeName = $this->normalizeVisibleName((string)($mergeRow['name'] ?? ''));
		if ($keepName === '' || $keepName !== $mergeName) {
			throw new \InvalidArgumentException('Duplicates can only be merged if they have the same display name.');
		}

		if (!$this->rowsHaveSameDuplicateScope($keepRow, $mergeRow)) {
			throw new \InvalidArgumentException('Duplicates can only be merged within the same user, workspace and area.');
		}
		$parentColumn = array_key_exists('parent_category_id', $keepRow) ? 'parent_category_id' : 'parent_payment_partner_id';
		if ($this->nullableId($keepRow[$parentColumn] ?? null) !== $this->nullableId($mergeRow[$parentColumn] ?? null)) {
			throw new \InvalidArgumentException('Duplicates can only be merged within the same parent.');
		}
	}

	private function nullableId(mixed $value): ?int {
		if ($value === null || $value === '' || !is_numeric($value)) {
			return null;
		}

		$id = (int)$value;
		return $id > 0 ? $id : null;
	}

	private function rowsHaveSameDuplicateScope(array $keepRow, array $mergeRow): bool {
		return $this->duplicateScopeKey($keepRow) === $this->duplicateScopeKey($mergeRow);
	}

	private function duplicateScopeKey(array $row): string {
		return implode('|', [
			'user:' . $this->scopeValue($row['user_id'] ?? null),
			'workspace:' . $this->scopeValue($row['workspace_id'] ?? null),
			'project:' . $this->scopeValue($row['project_id'] ?? null),
			'global:' . ($this->boolValue($row['is_global'] ?? false) ? '1' : '0'),
		]);
	}

	private function duplicateScopeDescription(array $row): string {
		if ($this->boolValue($row['is_global'] ?? false)) {
			return 'global';
		}

		$parts = [];
		$userId = trim((string)($row['user_id'] ?? ''));
		if ($userId !== '') {
			$parts[] = 'user=' . $userId;
		}
		if (($row['workspace_id'] ?? null) !== null && $row['workspace_id'] !== '') {
			$parts[] = 'workspace=' . (int)$row['workspace_id'];
		}
		if (($row['project_id'] ?? null) !== null && $row['project_id'] !== '') {
			$parts[] = 'area=' . (int)$row['project_id'];
		}

		return $parts === [] ? 'personal' : implode(', ', $parts);
	}

	private function scopeValue(mixed $value): string {
		if ($value === null || $value === '') {
			return 'null';
		}

		return (string)$value;
	}

	private function isVisibleNameRow(array $row): bool {
		return !$this->boolValue($row['is_hidden'] ?? false);
	}

	private function boolValue(mixed $value): bool {
		if (is_bool($value)) {
			return $value;
		}
		if (is_int($value)) {
			return $value !== 0;
		}

		$value = strtolower(trim((string)$value));
		return in_array($value, ['1', 'true', 'yes', 'on'], true);
	}

	private function replaceReferences(string $sourceTable, string $column, int $keepId, array $mergeIds): int {
		$updated = 0;
		foreach ($mergeIds as $mergeId) {
			$qb = $this->db->getQueryBuilder();
			$qb->update($sourceTable)
				->set($column, $qb->createNamedParameter($keepId, \PDO::PARAM_INT))
				->where($qb->expr()->eq($column, $qb->createNamedParameter($mergeId, \PDO::PARAM_INT)));
			$updated += $qb->executeStatement();
		}

		return $updated;
	}

	private function replaceProjectHiddenLookupReferences(string $column, int $keepId, array $mergeIds): int {
		$mergeIdLookup = array_fill_keys($mergeIds, true);
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', $column)
			->from('cobudget_projects');
		$result = $qb->executeQuery();
		$projects = $result->fetchAll();
		$result->closeCursor();

		$updated = 0;
		foreach ($projects as $project) {
			$hiddenIds = json_decode((string)($project[$column] ?? '[]'), true);
			if (!is_array($hiddenIds)) {
				continue;
			}

			$nextIds = [];
			$changed = false;
			foreach ($hiddenIds as $value) {
				if (!is_numeric($value) || (int)$value <= 0) {
					continue;
				}
				$id = (int)$value;
				if (isset($mergeIdLookup[$id])) {
					$id = $keepId;
					$changed = true;
				}
				$nextIds[$id] = $id;
			}
			if (!$changed) {
				continue;
			}
			ksort($nextIds, SORT_NUMERIC);

			$update = $this->db->getQueryBuilder();
			$update->update('cobudget_projects')
				->set($column, $update->createNamedParameter(json_encode(array_values($nextIds)) ?: '[]'))
				->where($update->expr()->eq('id', $update->createNamedParameter((int)$project['id'], \PDO::PARAM_INT)));
			$updated += $update->executeStatement();
		}

		return $updated;
	}

	private function replaceBudgetCriteriaReferences(string $field, int $keepId, array $mergeIds): int {
		$mergeMap = array_fill_keys(array_map('intval', $mergeIds), true);
		$updated = 0;

		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'criteria_json')
			->from('cobudget_budget_goals');
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();

		foreach ($rows as $row) {
			$criteria = json_decode((string)($row['criteria_json'] ?? ''), true);
			if (!is_array($criteria)) {
				continue;
			}

			$changed = false;
			if (isset($criteria['rules']) && is_array($criteria['rules'])) {
				$rules = &$criteria['rules'];
			} else {
				$rules = &$criteria;
			}
			foreach ($rules as &$rule) {
				if (!is_array($rule) || !isset($rule[$field]) || $rule[$field] === null) {
					continue;
				}
				if (isset($mergeMap[(int)$rule[$field]])) {
					$rule[$field] = $keepId;
					$changed = true;
				}
			}
			unset($rule, $rules);

			if (!$changed) {
				continue;
			}

			$update = $this->db->getQueryBuilder();
			$update->update('cobudget_budget_goals')
				->set('criteria_json', $update->createNamedParameter(json_encode($criteria)))
				->where($update->expr()->eq('id', $update->createNamedParameter((int)$row['id'], \PDO::PARAM_INT)));
			$updated += $update->executeStatement();
		}

		return $updated;
	}

	private function deleteRows(string $table, array $ids): int {
		$deleted = 0;
		foreach ($ids as $id) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($table)
				->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$id, \PDO::PARAM_INT)));
			$deleted += $qb->executeStatement();
		}

		return $deleted;
	}

	private function deleteSettlementGroups(array $ids): int {
		$deleted = 0;
		$deleted += $this->deleteRowsByColumnValues('cobudget_settlement_balances', 'settlement_id', $ids);
		$deleted += $this->deleteRowsByColumnValues('cobudget_settlement_transfers', 'settlement_id', $ids);
		$deleted += $this->clearReference('cobudget_entries', 'settlement_id', $ids);
		$deleted += $this->deleteRows('cobudget_settlements', $ids);

		return $deleted;
	}

	private function deleteBudgetGoals(array $ids): int {
		$deleted = 0;
		$deleted += $this->deleteRowsByColumnValues('cobudget_budget_snapshots', 'budget_goal_id', $ids);
		$deleted += $this->deleteRows('cobudget_budget_goals', $ids);

		return $deleted;
	}

	private function deleteHashtags(array $ids): int {
		$deleted = 0;
		$deleted += $this->deleteRowsByColumnValues('cobudget_entry_hashtags', 'hashtag_id', $ids);
		$deleted += $this->deleteRows('cobudget_hashtags', $ids);

		return $deleted;
	}

	private function deleteRowsByColumnValues(string $table, string $column, array $values): int {
		$deleted = 0;
		foreach ($values as $value) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete($table)
				->where($qb->expr()->eq($column, $qb->createNamedParameter((int)$value, \PDO::PARAM_INT)));
			$deleted += $qb->executeStatement();
		}

		return $deleted;
	}

	private function rowExists(string $table, int $id): bool {
		$key = $table . ':' . $id;
		if (array_key_exists($key, $this->existsCache)) {
			return $this->existsCache[$key];
		}

		$qb = $this->db->getQueryBuilder();
		$qb->select('id')
			->from($table)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, \PDO::PARAM_INT)))
			->setMaxResults(1);

		$result = $qb->executeQuery();
		$exists = $result->fetch() !== false;
		$result->closeCursor();

		$this->existsCache[$key] = $exists;
		return $exists;
	}

	private function clearReference(string $sourceTable, string $column, array $ids): int {
		$updated = 0;
		if ($sourceTable === 'cobudget_entries' && $column === 'project_id') {
			$this->deleteRowsByColumnValues('cobudget_entry_shares', 'entry_id', $ids);
		}
		if ($sourceTable === 'cobudget_entries' && $column === 'source_entry_id') {
			$this->clearShareProjectionReferences($ids);
		}
		foreach ($ids as $id) {
			$qb = $this->db->getQueryBuilder();
			$qb->update($sourceTable)
				->set($column, $qb->createNamedParameter(null, \PDO::PARAM_NULL))
				->where($qb->expr()->eq('id', $qb->createNamedParameter((int)$id, \PDO::PARAM_INT)));
			if ($sourceTable === 'cobudget_entries' && $column === 'source_entry_id') {
				$qb->set('is_locked', $qb->createNamedParameter(false, \PDO::PARAM_BOOL));
				$qb->set('allocation_basis_points', $qb->createNamedParameter(null, \PDO::PARAM_NULL));
			}
			$updated += $qb->executeStatement();
		}

		return $updated;
	}

	/** @return array<int, array{code: string, table: string, id: int, message: string}> */
	private function projectionIssues(): array {
		return ProjectionGraphValidator::validate($this->projectionTables());
	}

	private function projectionTables(): array {
		$tables = [];
		foreach (['cobudget_workspaces', 'cobudget_projects', 'cobudget_members', 'cobudget_entries', 'cobudget_entry_shares'] as $table) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')->from($table);
			$result = $qb->executeQuery();
			$tables[$table] = $result->fetchAll();
			$result->closeCursor();
		}

		return $tables;
	}

	private function clearShareProjectionReferences(array $entryIds): void {
		foreach (array_chunk(array_values(array_unique(array_map('intval', $entryIds))), 500) as $chunk) {
			if ($chunk === []) {
				continue;
			}
			$qb = $this->db->getQueryBuilder();
			$qb->update('cobudget_entry_shares')
				->set('personal_entry_id', $qb->createNamedParameter(null, \PDO::PARAM_NULL))
				->where($qb->expr()->in('personal_entry_id', $qb->createNamedParameter($chunk, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT_ARRAY)));
			$qb->executeStatement();
		}
	}

	private function normalizeVisibleName(string $name): string {
		$name = trim((string)preg_replace('/\s+/u', ' ', $name));
		return function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
	}

	private function sumIssueCounts(array $issues): int {
		$count = 0;
		foreach ($issues as $issue) {
			$count += (int)($issue['count'] ?? 0);
		}

		return $count;
	}
}
