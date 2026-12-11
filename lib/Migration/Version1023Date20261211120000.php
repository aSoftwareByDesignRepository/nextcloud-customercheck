<?php

declare(strict_types=1);

namespace OCA\CustomerCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * SU-FM-04: human_only flag on deal checklist items.
 *
 * Fulfilment items (licence key issue, invoice draft, customer send) assert
 * a sibling-UI click by a human — the agent tick tool must refuse them
 * (AC-4.5). Default 0 keeps every existing item agent-completable.
 */
class Version1023Date20261211120000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if ($schema->hasTable('crm_deal_cl_item')) {
			$t = $schema->getTable('crm_deal_cl_item');
			if (!$t->hasColumn('human_only')) {
				$t->addColumn('human_only', Types::SMALLINT, [
					'notnull' => true,
					'default' => 0,
				]);
			}
		}

		return $schema;
	}
}
