<?php

declare(strict_types=1);

namespace OCA\NdDownloader\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version2000Date20261011000000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $table = $schema->getTable('nddownloader_tasks');
        $columns = [
            'downloader' => [Types::STRING, ['length' => 32, 'default' => 'legacy']],
            'backend_id' => [Types::STRING, ['length' => 128, 'notnull' => false]],
            'backend_instance' => [Types::STRING, ['length' => 64, 'default' => 'legacy']],
            'source_dir' => [Types::TEXT, ['notnull' => false]],
            'submission_ref' => [Types::STRING, ['length' => 64, 'notnull' => false]],
            'task_name' => [Types::TEXT, ['notnull' => false]],
            'task_status' => [Types::STRING, ['length' => 32, 'default' => 'legacy']],
            'import_state' => [Types::STRING, ['length' => 32, 'default' => 'pending']],
            'import_error' => [Types::TEXT, ['notnull' => false]],
            'import_manifest' => [Types::TEXT, ['notnull' => false]],
            'destination' => [Types::TEXT, ['notnull' => false]],
            'snapshot' => [Types::TEXT, ['notnull' => false]],
            'source_manifest' => [Types::TEXT, ['notnull' => false]],
            'delete_pending' => [Types::BOOLEAN, ['default' => false]],
            'delete_files' => [Types::BOOLEAN, ['default' => false]],
            'retry_count' => [Types::INTEGER, ['default' => 0]],
            'next_attempt' => [Types::BIGINT, ['default' => 0]],
            'updated_at' => [Types::BIGINT, ['default' => 0]],
        ];
        foreach ($columns as $name => [$type, $definition]) {
            if (!$table->hasColumn($name)) {
                $table->addColumn($name, $type, array_replace(['notnull' => true], $definition));
            }
        }
        if (!$table->hasIndex('nd_backend_task_idx')) {
            $table->addUniqueIndex(['downloader', 'backend_instance', 'backend_id'], 'nd_backend_task_idx');
        }
        if (!$table->hasIndex('nd_pending_idx')) {
            $table->addIndex(['import_state', 'next_attempt'], 'nd_pending_idx');
        }
        return $schema;
    }
}
