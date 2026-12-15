<?php

declare(strict_types=1);

namespace OCA\CoBudget\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version000027Date20261215000000 extends SimpleMigrationStep {

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('cobudget_settlement_balances')) {
			return null;
		}

		$table = $schema->getTable('cobudget_settlement_balances');
		if (!$table->hasColumn('transfer_sent_cents')) {
			$table->addColumn('transfer_sent_cents', 'bigint', [
				'notnull' => true,
				'default' => 0,
			]);
		}
		if (!$table->hasColumn('transfer_received_cents')) {
			$table->addColumn('transfer_received_cents', 'bigint', [
				'notnull' => true,
				'default' => 0,
			]);
		}

		return $schema;
	}
}
