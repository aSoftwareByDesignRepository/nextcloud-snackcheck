<?php

declare(strict_types=1);

namespace OCA\SnackCheck\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Durable outbound-mail abuse control.
 *
 * snk_mail_events reserves one exact customer-visible notification edge
 * before SMTP work, so post-commit retries cannot fan out duplicate mail.
 * snk_mail_budget stores hourly/daily counters per actor, recipient, and
 * entity. Counter rows are incremented with SQL-level atomic updates; budget
 * overflow is fail-closed for email only.
 */
class Version1010Date20261225000000 extends SimpleMigrationStep
{
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
	{
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('snk_mail_events')) {
			$table = $schema->createTable('snk_mail_events');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
			$table->addColumn('event_hash', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('actor_user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('recipient_hash', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('entity_type', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => '-']);
			$table->addColumn('entity_id', Types::BIGINT, ['notnull' => false, 'length' => 20, 'default' => null]);
			$table->addColumn('created_at', Types::DATETIME, ['notnull' => true]);
			$table->setPrimaryKey(['id'], 'snk_me_pk');
			$table->addUniqueIndex(['event_hash'], 'snk_me_hash_uq');
			$table->addIndex(['actor_user_id', 'created_at'], 'snk_me_actor_idx');
		}

		if (!$schema->hasTable('snk_mail_budget')) {
			$table = $schema->createTable('snk_mail_budget');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
			$table->addColumn('scope_hash', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('actor_user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('recipient_hash', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('window_kind', Types::STRING, ['notnull' => true, 'length' => 16]);
			$table->addColumn('window_key', Types::STRING, ['notnull' => true, 'length' => 16]);
			$table->addColumn('send_count', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$table->addColumn('entity_type', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => '-']);
			$table->addColumn('entity_id', Types::BIGINT, ['notnull' => false, 'length' => 20, 'default' => null]);
			$table->addColumn('updated_at', Types::DATETIME, ['notnull' => true]);
			$table->setPrimaryKey(['id'], 'snk_mb_pk');
			$table->addUniqueIndex(['scope_hash'], 'snk_mb_scope_uq');
			$table->addIndex(['actor_user_id', 'window_kind'], 'snk_mb_actor_idx');
		}

		return $schema;
	}
}
