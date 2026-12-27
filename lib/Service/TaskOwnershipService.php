<?php

declare(strict_types=1);

namespace OCA\NdDownloaderQbit\Service;

use InvalidArgumentException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

class TaskOwnershipService {
    private const FIELDS = ['backend_id', 'task_status', 'import_state', 'import_error', 'import_manifest',
        'destination', 'snapshot', 'source_manifest', 'retry_count', 'next_attempt', 'synced',
        'delete_pending', 'delete_files', 'task_name', 'updated_at'];

    public function __construct(private IDBConnection $db) {
    }

    public function createTask(array $task): void {
        $qb = $this->db->getQueryBuilder();
        $values = [];
        foreach ($task as $key => $value) {
            $values[$key] = $qb->createNamedParameter($value, $this->parameterType($value));
        }
        $qb->insert('ndqbit_tasks')->values($values)->executeStatement();
    }

    public function getTask(string $taskId): ?array {
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('*')->from('ndqbit_tasks')
            ->where($qb->expr()->eq('task_id', $qb->createNamedParameter($taskId)))->executeQuery();
        $row = $result->fetchAssociative();
        $result->closeCursor();
        return $row === false ? null : $this->normalizeRow($row);
    }

    public function findByBackend(string $downloader, string $instance, string $backendId): ?array {
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('*')->from('ndqbit_tasks')
            ->where($qb->expr()->eq('downloader', $qb->createNamedParameter($downloader)))
            ->andWhere($qb->expr()->eq('backend_instance', $qb->createNamedParameter($instance)))
            ->andWhere($qb->expr()->eq('backend_id', $qb->createNamedParameter($backendId)))->executeQuery();
        $row = $result->fetchAssociative();
        $result->closeCursor();
        return $row === false ? null : $this->normalizeRow($row);
    }

    public function isTaskOwnedBy(string $taskId, string $userId): bool {
        $task = $this->getTask($taskId);
        return $task !== null && $task['user_id'] === $userId;
    }

    public function getUserTasks(string $userId): array {
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('*')->from('ndqbit_tasks')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->orderBy('created_at', 'DESC')->addOrderBy('id', 'DESC')->executeQuery();
        $rows = $result->fetchAllAssociative();
        $result->closeCursor();
        return array_map($this->normalizeRow(...), $rows);
    }

    public function getUserTaskIds(string $userId): array {
        return array_column($this->getUserTasks($userId), 'task_id');
    }

    public function getPendingTasks(int $limit = 100): array {
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('*')->from('ndqbit_tasks')
            ->where($qb->expr()->neq('downloader', $qb->createNamedParameter('legacy')))
            ->andWhere($qb->expr()->orX(
                $qb->expr()->neq('import_state', $qb->createNamedParameter('imported')),
                $qb->expr()->eq('delete_pending', $qb->createNamedParameter(true, IQueryBuilder::PARAM_BOOL))
            ))
            ->andWhere($qb->expr()->lte('next_attempt', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT)))
            ->orderBy('updated_at', 'ASC')->addOrderBy('id', 'ASC')->setMaxResults($limit)->executeQuery();
        $rows = $result->fetchAllAssociative();
        $result->closeCursor();
        return array_map($this->normalizeRow(...), $rows);
    }

    /** Whether another import into the same folder is running, even if its lock is invisible to this process. */
    public function isFolderBusy(string $taskId, string $userId, string $targetFolder): bool {
        $qb = $this->db->getQueryBuilder();
        $result = $qb->select('target_folder')->from('ndqbit_tasks')
            ->where($qb->expr()->eq('user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->neq('task_id', $qb->createNamedParameter($taskId)))
            ->andWhere($qb->expr()->eq('import_state', $qb->createNamedParameter('importing')))
            ->andWhere($qb->expr()->gt('next_attempt', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT)))
            ->executeQuery();
        $folders = array_map('strval', $result->fetchFirstColumn());
        $result->closeCursor();
        return in_array($targetFolder, $folders, true);
    }

    public function updateTask(string $taskId, array $fields): void {
        $fields['updated_at'] = time();
        $qb = $this->db->getQueryBuilder();
        $qb->update('ndqbit_tasks');
        foreach ($fields as $key => $value) {
            if (!in_array($key, self::FIELDS, true)) {
                throw new InvalidArgumentException('Unsupported task field: ' . $key);
            }
            $qb->set($key, $qb->createNamedParameter($value, $this->parameterType($value)));
        }
        $qb->where($qb->expr()->eq('task_id', $qb->createNamedParameter($taskId)))->executeStatement();
    }

    public function markTaskSynced(string $taskId): void {
        $this->updateTask($taskId, ['synced' => true, 'import_state' => 'imported']);
    }

    public function deleteTask(string $taskId): void {
        $qb = $this->db->getQueryBuilder();
        $qb->delete('ndqbit_tasks')
            ->where($qb->expr()->eq('task_id', $qb->createNamedParameter($taskId)))->executeStatement();
    }

    private function normalizeRow(array $row): array {
        foreach (['synced', 'delete_pending', 'delete_files'] as $field) {
            $row[$field] = in_array($row[$field] ?? false, [true, 1, '1', 'true', 't'], true);
        }
        return $row;
    }

    private function parameterType(mixed $value): mixed {
        return match (true) {
            $value === null => IQueryBuilder::PARAM_NULL,
            is_bool($value) => IQueryBuilder::PARAM_BOOL,
            is_int($value) => IQueryBuilder::PARAM_INT,
            default => IQueryBuilder::PARAM_STR,
        };
    }
}
