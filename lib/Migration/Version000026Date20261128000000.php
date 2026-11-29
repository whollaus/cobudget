<?php

declare(strict_types=1);

namespace OCA\CoBudget\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version000026Date20261128000000 extends SimpleMigrationStep {

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('cobudget_payment_partners')) {
			return null;
		}

		$table = $schema->getTable('cobudget_payment_partners');
		if (!$table->hasColumn('parent_payment_partner_id')) {
			$table->addColumn('parent_payment_partner_id', 'integer', [
				'notnull' => false,
			]);
		}
		if (!$table->hasIndex('cb_partner_parent')) {
			$table->addIndex(['parent_payment_partner_id'], 'cb_partner_parent');
		}

		return $schema;
	}
}
