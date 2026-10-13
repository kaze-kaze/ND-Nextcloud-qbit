<?php

declare(strict_types=1);

namespace OCA\NdDownloaderQbit\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Creates the task table of the standalone nddownloader_qbit app. Table and index names differ
 * from the upstream nddownloader app so both can share a database.
 */
class Version2100Date20261012000000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        if ($schema->hasTable('ndqbit_tasks')) {
            return null;
        }

        $table = $schema->createTable('ndqbit_tasks');
        $table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
        $table->addColumn('task_id', Types::STRING, ['notnull' => true, 'length' => 64]);
        $table->addColumn('user_id', Types::STRING, ['notnull' => true, 'length' => 64]);
        $table->addColumn('target_folder', Types::STRING, ['notnull' => false, 'length' => 1024, 'default' => '']);
        $table->addColumn('created_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
        $table->addColumn('updated_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
        // Booleans stay nullable as recommended for Nextcloud schemas; reads normalise null to false.
        $table->addColumn('synced', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
        $table->addColumn('downloader', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => 'legacy']);
        $table->addColumn('backend_id', Types::STRING, ['notnull' => false, 'length' => 128]);
        $table->addColumn('backend_instance', Types::STRING, ['notnull' => true, 'length' => 64, 'default' => 'legacy']);
        $table->addColumn('source_dir', Types::TEXT, ['notnull' => false]);
        $table->addColumn('submission_ref', Types::STRING, ['notnull' => false, 'length' => 64]);
        $table->addColumn('task_name', Types::TEXT, ['notnull' => false]);
        $table->addColumn('task_status', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => 'legacy']);
        $table->addColumn('import_state', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => 'pending']);
        $table->addColumn('import_error', Types::TEXT, ['notnull' => false]);
        $table->addColumn('import_manifest', Types::TEXT, ['notnull' => false]);
        $table->addColumn('destination', Types::TEXT, ['notnull' => false]);
        $table->addColumn('snapshot', Types::TEXT, ['notnull' => false]);
        $table->addColumn('source_manifest', Types::TEXT, ['notnull' => false]);
        $table->addColumn('delete_pending', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
        $table->addColumn('delete_files', Types::BOOLEAN, ['notnull' => false, 'default' => false]);
        $table->addColumn('retry_count', Types::INTEGER, ['notnull' => true, 'default' => 0]);
        $table->addColumn('next_attempt', Types::BIGINT, ['notnull' => true, 'default' => 0]);

        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['task_id'], 'ndq_task_id_idx');
        $table->addIndex(['user_id'], 'ndq_user_id_idx');
        $table->addUniqueIndex(['downloader', 'backend_instance', 'backend_id'], 'ndq_backend_task_idx');
        $table->addIndex(['import_state', 'next_attempt'], 'ndq_pending_idx');
        return $schema;
    }
}
