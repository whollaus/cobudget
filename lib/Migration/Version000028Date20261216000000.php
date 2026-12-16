<?php

declare(strict_types=1);

namespace OCA\CoBudget\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version000028Date20261216000000 extends SimpleMigrationStep {

	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('cobudget_members')) {
			return null;
		}

		$table = $schema->getTable('cobudget_members');
		if (!$table->hasColumn('show_in_payment_form')) {
			$table->addColumn('show_in_payment_form', 'boolean', [
				'notnull' => true,
				'default' => true,
			]);
		}

		return $schema;
	}
}
