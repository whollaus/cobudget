<?php

declare(strict_types=1);

namespace OCA\CoBudget\Service;

final class EntryShareCalculator {

	/**
	 * @param array<string, int> $shareBasisPointsByUserId Ordered user/share map.
	 * @param array<string, int> $roundingBalancesByUserId Accumulated exact-share residuals in 1/10000-cent (or 1/n-cent for equal non-divisible splits) units.
	 * @return array<string, array{share_basis_points: int, amount_cents: int}>
	 */
	public static function calculate(
		int $amountCents,
		string $splitMode,
		?string $splitUserId,
		string $payerUserId,
		array $shareBasisPointsByUserId,
		array $roundingBalancesByUserId = [],
	): array {
		$allocations = self::calculateWithResiduals(
			$amountCents,
			$splitMode,
			$splitUserId,
			$payerUserId,
			$shareBasisPointsByUserId,
			$roundingBalancesByUserId,
		);

		$result = [];
		foreach ($allocations as $userId => $allocation) {
			$result[$userId] = [
				'share_basis_points' => $allocation['share_basis_points'],
				'amount_cents' => $allocation['amount_cents'],
			];
		}

		return $result;
	}

	/**
	 * @param array<string, int> $shareBasisPointsByUserId Ordered user/share map.
	 * @param array<string, int> $roundingBalancesByUserId Accumulated exact-share residuals.
	 * @return array<string, array{share_basis_points: int, amount_cents: int, rounding_residual_units: int}>
	 */
	public static function calculateWithResiduals(
		int $amountCents,
		string $splitMode,
		?string $splitUserId,
		string $payerUserId,
		array $shareBasisPointsByUserId,
		array $roundingBalancesByUserId = [],
	): array {
		$amountCents = max(0, $amountCents);
		$splitMode = trim($splitMode) === 'single_user' ? 'single_user' : 'project_shares';
		if ($splitMode === 'single_user') {
			$targetUserId = trim((string)$splitUserId);
			if ($targetUserId === '') {
				$targetUserId = trim($payerUserId);
			}

			return $targetUserId === '' ? [] : [
				$targetUserId => [
					'share_basis_points' => 10000,
					'amount_cents' => $amountCents,
					'rounding_residual_units' => 0,
				],
			];
		}

		$shares = [];
		foreach ($shareBasisPointsByUserId as $userId => $shareBasisPoints) {
			$userId = trim((string)$userId);
			if ($userId === '') {
				continue;
			}
			$shares[$userId] = max(0, (int)$shareBasisPoints);
		}
		if ($shares === []) {
			$payerUserId = trim($payerUserId);
			return $payerUserId === '' ? [] : [
				$payerUserId => [
					'share_basis_points' => 10000,
					'amount_cents' => $amountCents,
					'rounding_residual_units' => 0,
				],
			];
		}

		$totalShare = array_sum($shares);
		if ($totalShare <= 0) {
			$equalShare = 1;
			foreach (array_keys($shares) as $userId) {
				$shares[$userId] = $equalShare;
			}
			$totalShare = array_sum($shares);
		}
		$shares = self::normalizeShares($shares, $totalShare);
		$totalShare = 10000;

		if (self::isEqualPositiveBasisPoints($shares)) {
			return self::calculateEqualPositiveSplit($amountCents, $shares, $roundingBalancesByUserId);
		}

		$rows = [];
		$allocatedCents = 0;
		foreach (array_keys($shares) as $index => $userId) {
			// Integer 1/10000-cent units keep the cumulative balance exact without float drift.
			$exactUnits = $amountCents * $shares[$userId];
			$shareCents = intdiv($exactUnits, $totalShare);
			$allocatedCents += $shareCents;
			$rows[] = [
				'index' => $index,
				'user_id' => $userId,
				'share_basis_points' => $shares[$userId],
				'amount_cents' => $shareCents,
				'rounding_score' => (int)($roundingBalancesByUserId[$userId] ?? 0) + ($exactUnits - ($shareCents * $totalShare)),
			];
		}

		$remainingCents = max(0, $amountCents - $allocatedCents);
		$rankedRows = $rows;
		usort($rankedRows, static function (array $left, array $right): int {
			$scoreOrder = $right['rounding_score'] <=> $left['rounding_score'];
			return $scoreOrder !== 0 ? $scoreOrder : ($left['index'] <=> $right['index']);
		});
		for ($index = 0; $index < min($remainingCents, count($rankedRows)); $index++) {
			$rankedRows[$index]['amount_cents']++;
		}
		usort($rankedRows, static fn (array $left, array $right): int => $left['index'] <=> $right['index']);

		$result = [];
		foreach ($rankedRows as $row) {
			$result[$row['user_id']] = [
				'share_basis_points' => $row['share_basis_points'],
				'amount_cents' => $row['amount_cents'],
				'rounding_residual_units' => ($amountCents * $row['share_basis_points']) - ($row['amount_cents'] * $totalShare),
			];
		}

		return $result;
	}

	/** @param array<string, int> $shares */
	private static function isEqualPositiveBasisPoints(array $shares): bool {
		$positiveShares = array_filter($shares, static fn (int $bp): bool => $bp > 0);
		$positiveCount = count($positiveShares);
		if ($positiveCount <= 1 || (10000 % $positiveCount) === 0 || array_sum($positiveShares) !== 10000) {
			return false;
		}

		$base = intdiv(10000, $positiveCount);
		foreach ($positiveShares as $basisPoints) {
			if ($basisPoints !== $base && $basisPoints !== ($base + 1)) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Distributes equal non-divisible splits (such as 33.34% / 33.33% / 33.33%) using exact 1/n cents
	 * and rotates both remainder cents and remainder basis points via cumulative 1/n-cent balances.
	 *
	 * @param array<string, int> $shares
	 * @param array<string, int> $roundingBalancesByUserId
	 * @return array<string, array{share_basis_points: int, amount_cents: int, rounding_residual_units: int}>
	 */
	private static function calculateEqualPositiveSplit(
		int $amountCents,
		array $shares,
		array $roundingBalancesByUserId,
	): array {
		$positiveCount = count(array_filter($shares, static fn (int $bp): bool => $bp > 0));
		$baseCents = intdiv($amountCents, $positiveCount);
		$remainingCents = $amountCents - ($baseCents * $positiveCount);
		$baseBasisPoints = intdiv(10000, $positiveCount);
		$remainingBasisPoints = 10000 - ($baseBasisPoints * $positiveCount);

		$positiveRows = [];
		$orderedUsers = array_keys($shares);
		foreach ($orderedUsers as $index => $userId) {
			if ($shares[$userId] <= 0) {
				continue;
			}
			$positiveRows[] = [
				'index' => $index,
				'user_id' => $userId,
				'configured_basis_points' => $shares[$userId],
				'share_basis_points' => $baseBasisPoints,
				'amount_cents' => $baseCents,
				'rounding_score' => (int)($roundingBalancesByUserId[$userId] ?? 0) + $remainingCents,
			];
		}

		usort($positiveRows, static function (array $left, array $right): int {
			$scoreOrder = $right['rounding_score'] <=> $left['rounding_score'];
			if ($scoreOrder !== 0) {
				return $scoreOrder;
			}
			$configuredOrder = $right['configured_basis_points'] <=> $left['configured_basis_points'];
			if ($configuredOrder !== 0) {
				return $configuredOrder;
			}

			return $left['index'] <=> $right['index'];
		});

		for ($index = 0; $index < min($remainingCents, $positiveCount); $index++) {
			$positiveRows[$index]['amount_cents']++;
		}
		for ($index = 0; $index < min($remainingBasisPoints, $positiveCount); $index++) {
			$positiveRows[$index]['share_basis_points']++;
		}

		$byUser = [];
		foreach ($positiveRows as $row) {
			$byUser[$row['user_id']] = [
				'share_basis_points' => $row['share_basis_points'],
				'amount_cents' => $row['amount_cents'],
				'rounding_residual_units' => $amountCents - ($row['amount_cents'] * $positiveCount),
			];
		}

		$result = [];
		foreach ($orderedUsers as $userId) {
			$result[$userId] = $byUser[$userId] ?? [
				'share_basis_points' => 0,
				'amount_cents' => 0,
				'rounding_residual_units' => 0,
			];
		}

		return $result;
	}

	/** @param array<string, int> $shares */
	private static function normalizeShares(array $shares, int $totalShare): array {
		$normalized = [];
		$allocated = 0;
		$userIds = array_keys($shares);
		$lastIndex = count($userIds) - 1;
		foreach ($userIds as $index => $userId) {
			$basisPoints = $index === $lastIndex
				? 10000 - $allocated
				: self::roundHalfUpShare(10000, $shares[$userId], $totalShare);
			$basisPoints = max(0, min(10000 - $allocated, $basisPoints));
			$normalized[$userId] = $basisPoints;
			$allocated += $basisPoints;
		}

		return $normalized;
	}

	private static function roundHalfUpShare(int $amountCents, int $share, int $totalShare): int {
		if ($amountCents <= 0 || $share <= 0 || $totalShare <= 0) {
			return 0;
		}

		return intdiv(($amountCents * $share * 2) + $totalShare, $totalShare * 2);
	}
}
