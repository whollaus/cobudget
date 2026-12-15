<?php

declare(strict_types=1);

namespace OCA\CoBudget\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

final class RecurringPaymentService {
	private const RECURRENCE_HOUR = 6;
	private const RECURRENCE_MINUTE = 0;

	public function __construct(
		private IDBConnection $db,
		private LoggerInterface $logger,
		private HashtagService $hashtagService,
		private EntryProjectionService $entryProjectionService,
		private EntryShareService $entryShareService,
		private DataChangeService $dataChangeService,
	) {
	}

	public function processDue(int $now): void {
		$qb = $this->db->getQueryBuilder();
		$dueCutoff = $this->recurrenceDueCutoff($now);
		$qb->select('e.id', 'e.project_id', 'e.entry_kind')
			->from('cobudget_entries', 'e')
			->leftJoin('e', 'cobudget_projects', 'project', $qb->expr()->eq('e.project_id', 'project.id'))
			->leftJoin('e', 'cobudget_members', 'former_member', $qb->expr()->andX(
				$qb->expr()->eq('e.entry_kind', $qb->createNamedParameter('shared')),
				$qb->expr()->eq('e.project_id', 'former_member.project_id'),
				$qb->expr()->like('former_member.user_id', $qb->createNamedParameter(ParticipantService::FORMER_PREFIX . '%'))
			))
			->leftJoin('e', 'cobudget_members', 'payer_member', $qb->expr()->andX(
				$qb->expr()->eq('e.entry_kind', $qb->createNamedParameter('shared')),
				$qb->expr()->eq('e.project_id', 'payer_member.project_id'),
				$qb->expr()->eq('e.user_id', 'payer_member.user_id')
			))
			->leftJoin('e', 'cobudget_members', 'split_member', $qb->expr()->andX(
				$qb->expr()->eq('e.entry_kind', $qb->createNamedParameter('shared')),
				$qb->expr()->eq('e.project_id', 'split_member.project_id'),
				$qb->expr()->eq('e.split_user_id', 'split_member.user_id')
			))
			->andWhere($qb->expr()->orX(
				$qb->expr()->isNull('e.project_id'),
				$qb->expr()->andX(
					$qb->expr()->isNotNull('project.id'),
					$qb->expr()->eq('project.is_archived', $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL))
				)
			))
			->andWhere($qb->expr()->isNull('former_member.id'))
			->andWhere($qb->expr()->orX(
				$qb->expr()->isNull('e.entry_kind'),
				$qb->expr()->neq('e.entry_kind', $qb->createNamedParameter('shared')),
				$qb->expr()->isNotNull('payer_member.id')
			))
			->andWhere($qb->expr()->orX(
				$qb->expr()->isNull('e.entry_kind'),
				$qb->expr()->neq('e.entry_kind', $qb->createNamedParameter('shared')),
				$qb->expr()->isNull('e.split_mode'),
				$qb->expr()->neq('e.split_mode', $qb->createNamedParameter('single_user')),
				$qb->expr()->isNull('e.split_user_id'),
				$qb->expr()->eq('e.split_user_id', $qb->createNamedParameter('')),
				$qb->expr()->isNotNull('split_member.id')
			))
			->andWhere($qb->expr()->isNotNull('e.recurrence_interval'))
			->andWhere($qb->expr()->lte('e.recurrence_next_date', $qb->createNamedParameter($dueCutoff, IQueryBuilder::PARAM_INT)))
			->orderBy('e.recurrence_next_date', 'ASC')->addOrderBy('e.id', 'ASC');
		$result = $qb->executeQuery();
		$candidates = $result->fetchAll();
		$result->closeCursor();

		$qb->select('e.*')->andWhere($qb->expr()->eq('e.id', $qb->createParameter('headId')));
		foreach ($candidates as $candidate) {
			$id = (int)$candidate['id'];
			$this->db->beginTransaction();
			try {
				if ($this->entryKindFromRow($candidate) === 'shared') {
					$this->entryShareService->lockProject((int)$candidate['project_id']);
				}
				// Lock the source before rechecking visibility, current values and due time.
				$lock = $this->db->getQueryBuilder();
				$lock->select('id')->from('cobudget_entries')
					->where($lock->expr()->eq('id', $lock->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
				if ($this->db->getDatabaseProvider() !== 'sqlite') {
					$lock->forUpdate();
				}
				$lock->executeQuery()->closeCursor();
				$qb->setParameter('headId', $id, IQueryBuilder::PARAM_INT);
				$result = $qb->executeQuery();
				$entry = $result->fetch();
				$result->closeCursor();
				$changed = false;
				if ($entry && $entry['project_id'] === $candidate['project_id'] && $entry['entry_kind'] === $candidate['entry_kind']) {
					$changed = $this->advanceHead($entry, $this->entryKindFromRow($entry));
				}
				$this->db->commit();
			} catch (\Throwable $error) {
				$this->db->rollBack();
				$this->logger->error('Failed to process recurring entry ' . $id . ': ' . $error->getMessage(), ['app' => 'cobudget']);
				continue;
			}
			if ($changed) {
				$this->dataChangeService->publishForEntry($entry, ['entries', 'projects', 'analytics', 'budgets']);
			}
		}
	}

	private function advanceHead(array $entry, string $entryKind): bool {
		$amountCents = $this->amountCentsFromRow($entry);
		$runDate = self::normalizeToRecurrenceTime((int)$entry['recurrence_next_date']);
		$seriesId = $this->recurrenceSeriesIdFromRow($entry);

		$claimed = $this->deactivateCurrentSeriesHead($entry);
		if (!$claimed) {
			return false;
		}

		$endDate = empty($entry['recurrence_end_date']) ? null : (int)$entry['recurrence_end_date'];
		if ($endDate !== null) {
			$end = (new \DateTimeImmutable())->setTimestamp($endDate);
			// Keep explicit instants from other client timezones; only expand legacy date-only values.
			if ($end->format('H:i:s') === '00:00:00') $endDate = $end->setTime(23, 59, 59)->getTimestamp();
		}
		if ($endDate !== null && $runDate > $endDate) {
			return true;
		}

		$nextDate = $this->calculateNextDate($runDate, $entry['recurrence_interval'], (int)$entry['recurrence_multiplier']);
		$hasNextRun = $endDate === null || $nextDate <= $endDate;

		$insertQb = $this->db->getQueryBuilder();
		$insertQb->insert('cobudget_entries')
			->values([
				'user_id' => $insertQb->createNamedParameter($entry['user_id']),
				'created_by' => $insertQb->createNamedParameter((string)($entry['created_by'] ?? $entry['user_id'])),
				'project_id' => $insertQb->createNamedParameter($entry['project_id'], $entry['project_id'] === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
				'entry_kind' => $insertQb->createNamedParameter($entryKind),
				'source_entry_id' => $insertQb->createNamedParameter(null, \PDO::PARAM_NULL),
				'is_locked' => $insertQb->createNamedParameter(false, \PDO::PARAM_BOOL),
				'allocation_basis_points' => $insertQb->createNamedParameter(null, \PDO::PARAM_NULL),
				'type' => $insertQb->createNamedParameter($entry['type']),
				'amount' => $insertQb->createNamedParameter($this->centsToAmountString($amountCents)),
				'amount_cents' => $insertQb->createNamedParameter($amountCents, \PDO::PARAM_INT),
				'currency' => $insertQb->createNamedParameter($entry['currency']),
				'date' => $insertQb->createNamedParameter($runDate, \PDO::PARAM_INT),
				'planned_notified' => $insertQb->createNamedParameter(false, \PDO::PARAM_BOOL),
				'category_id' => $insertQb->createNamedParameter($entry['category_id'], $entry['category_id'] === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
				'description' => $insertQb->createNamedParameter($entry['description']),
				'payment_partner_id' => $insertQb->createNamedParameter($entry['payment_partner_id'] ?? null, ($entry['payment_partner_id'] ?? null) === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
				'split_mode' => $insertQb->createNamedParameter($entry['split_mode'] ?? 'project_shares'),
				'split_user_id' => $insertQb->createNamedParameter($entry['split_user_id'] ?? null, ($entry['split_user_id'] ?? null) === null ? \PDO::PARAM_NULL : \PDO::PARAM_STR),
				'is_settled' => $insertQb->createNamedParameter(false, \PDO::PARAM_BOOL),
				'is_subscription' => $insertQb->createNamedParameter($this->dbBool($entry['is_subscription'] ?? false), \PDO::PARAM_BOOL),
				'is_fixed_cost' => $insertQb->createNamedParameter($this->dbBool($entry['is_fixed_cost'] ?? false), \PDO::PARAM_BOOL),
				'is_child_related' => $insertQb->createNamedParameter($this->dbBool($entry['is_child_related'] ?? false), \PDO::PARAM_BOOL),
				'is_important' => $insertQb->createNamedParameter($this->dbBool($entry['is_important'] ?? false), \PDO::PARAM_BOOL),
				'needs_review' => $insertQb->createNamedParameter($this->dbBool($entry['needs_review'] ?? false), \PDO::PARAM_BOOL),
				'is_tax_relevant' => $insertQb->createNamedParameter($this->dbBool($entry['is_tax_relevant'] ?? false), \PDO::PARAM_BOOL),
				'is_insurance' => $insertQb->createNamedParameter($this->dbBool($entry['is_insurance'] ?? false), \PDO::PARAM_BOOL),
				'recurrence_interval' => $insertQb->createNamedParameter($hasNextRun ? $entry['recurrence_interval'] : null, $hasNextRun ? \PDO::PARAM_STR : \PDO::PARAM_NULL),
				'recurrence_multiplier' => $insertQb->createNamedParameter($hasNextRun ? (int)$entry['recurrence_multiplier'] : null, $hasNextRun ? \PDO::PARAM_INT : \PDO::PARAM_NULL),
				'recurrence_next_date' => $insertQb->createNamedParameter($hasNextRun ? $nextDate : null, $hasNextRun ? \PDO::PARAM_INT : \PDO::PARAM_NULL),
				'recurrence_end_date' => $insertQb->createNamedParameter($hasNextRun ? ($entry['recurrence_end_date'] ?? null) : null, ($hasNextRun && ($entry['recurrence_end_date'] ?? null) !== null) ? \PDO::PARAM_INT : \PDO::PARAM_NULL),
				'recurrence_parent_id' => $insertQb->createNamedParameter($entry['id'], \PDO::PARAM_INT),
				'recurrence_series_id' => $insertQb->createNamedParameter($seriesId, \PDO::PARAM_INT),
				'workspace_id' => $insertQb->createNamedParameter($entry['workspace_id'] ?? null, ($entry['workspace_id'] ?? null) === null ? \PDO::PARAM_NULL : \PDO::PARAM_INT),
			]);
		$insertQb->executeStatement();
		$newEntryId = (int)$this->db->lastInsertId('*PREFIX*cobudget_entries');
		$this->hashtagService->syncEntryHashtags($newEntryId, (int)($entry['workspace_id'] ?? 0), (string)($entry['description'] ?? ''));
		if ($entryKind === 'shared') {
			$this->entryProjectionService->syncSharedEntry($newEntryId);
		}
		return true;
	}

	private function recurrenceDueCutoff(int $now): int {
		// Include legacy 09:00 heads on the same due day without rewriting saved series.
		$day = (new \DateTimeImmutable())->setTimestamp($now);
		if ($now < $day->setTime(self::RECURRENCE_HOUR, self::RECURRENCE_MINUTE)->getTimestamp()) {
			return $day->modify('-1 day')->setTime(23, 59, 59)->getTimestamp();
		}
		return $day->setTime(23, 59, 59)->getTimestamp();
	}

	private function deactivateCurrentSeriesHead(array $entry): bool {
		$updateQb = $this->db->getQueryBuilder();
		$updated = $updateQb->update('cobudget_entries')
			->set('recurrence_interval', $updateQb->createNamedParameter(null, \PDO::PARAM_NULL))
			->set('recurrence_multiplier', $updateQb->createNamedParameter(null, \PDO::PARAM_NULL))
			->set('recurrence_next_date', $updateQb->createNamedParameter(null, \PDO::PARAM_NULL))
			->set('recurrence_end_date', $updateQb->createNamedParameter(null, \PDO::PARAM_NULL))
			->set('recurrence_series_id', $updateQb->createNamedParameter($this->recurrenceSeriesIdFromRow($entry), \PDO::PARAM_INT))
			->where($updateQb->expr()->eq('id', $updateQb->createNamedParameter($entry['id'], \PDO::PARAM_INT)))
			->andWhere($updateQb->expr()->isNotNull('recurrence_interval'))
			->andWhere($updateQb->expr()->eq('recurrence_next_date', $updateQb->createNamedParameter((int)$entry['recurrence_next_date'], \PDO::PARAM_INT)))
			->executeStatement();

		return $updated > 0;
	}

	private function recurrenceSeriesIdFromRow(array $entry): int {
		if (!empty($entry['recurrence_series_id'])) {
			return (int)$entry['recurrence_series_id'];
		}

		return (int)$entry['id'];
	}

	private function entryKindFromRow(array $entry): string {
		$entryKind = strtolower(trim((string)($entry['entry_kind'] ?? '')));
		if ($entryKind === 'shared' && !empty($entry['project_id'])) {
			return 'shared';
		}

		return 'personal';
	}

	private function calculateNextDate(int $currentTimestamp, string $interval, int $multiplier): int {
		$date = new \DateTime();
		$date->setTimestamp($currentTimestamp);
		$date->setTime(self::RECURRENCE_HOUR, self::RECURRENCE_MINUTE, 0);

		$multiplier = max(1, $multiplier);

		switch ($interval) {
			case 'day':
				$date->modify("+$multiplier day");
				break;
			case 'week':
				$date->modify("+$multiplier week");
				break;
			case 'month':
				// Handle month rollover (e.g. Jan 31 + 1 month -> March 3 usually)
				// A common trick is to use No-Overflow logic if needed, but native modify is usually fine for most recurring payments
				// Alternatively, we use native '+1 month'
				$date->modify("+$multiplier month");
				break;
			default:
				$date->modify("+$multiplier month");
		}

		return self::normalizeToRecurrenceTime($date->getTimestamp());
	}

	public static function normalizeToRecurrenceTime(int $timestamp): int {
		$date = new \DateTime();
		$date->setTimestamp($timestamp);
		$date->setTime(self::RECURRENCE_HOUR, self::RECURRENCE_MINUTE, 0);

		return $date->getTimestamp();
	}

	private function amountCentsFromRow(array $row): int {
		if (isset($row['amount_cents']) && $row['amount_cents'] !== null && $row['amount_cents'] !== '') {
			return (int)$row['amount_cents'];
		}

		return $this->decimalToCents((string)($row['amount'] ?? '0'));
	}

	private function centsToAmountString(int $cents): string {
		return number_format($cents / 100, 2, '.', '');
	}

	private function decimalToCents(string $amount): int {
		$amount = trim(str_replace(',', '.', $amount));
		if ($amount === '') {
			return 0;
		}

		$negative = false;
		if ($amount[0] === '-') {
			$negative = true;
			$amount = substr($amount, 1);
		}

		[$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
		$whole = preg_replace('/\D/', '', $whole) ?: '0';
		$fraction = preg_replace('/\D/', '', $fraction);
		$fraction = str_pad($fraction, 3, '0');

		$cents = ((int)$whole * 100) + (int)substr($fraction, 0, 2);
		if ((int)$fraction[2] >= 5) {
			$cents++;
		}

		return $negative ? -$cents : $cents;
	}

	private function dbBool($value): bool {
		return $value === true || $value === 1 || $value === '1';
	}
}
