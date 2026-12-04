<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Database\Database;
use Doctrine\DBAL\Connection;
use Flight;
use Monolog\Logger;

/**
 * Contractor portal (session from temporary access key JWT).
 * One key opens all tasks assigned to that contractor on the project, plus Plans and Calendar.
 */
class ContractorPortalController
{
    private const MAX_FILE_SIZE_BYTES = 5242880; // 5MB
    private const MAX_PHOTOS_PER_DAY = 30;

    private Logger $logger;
    private Database $database;

    public function __construct(Logger $logger)
    {
        $this->logger = $logger;
        $this->database = new Database();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function contractorSession(): ?array
    {
        $user = Flight::get('current_user');
        if (!is_array($user) || ($user['auth_type'] ?? null) !== 'contractor_access') {
            return null;
        }

        return $user;
    }

    private function denyIfNotContractor(): ?array
    {
        $session = $this->contractorSession();
        if ($session === null) {
            Flight::json([
                'error_code' => 403,
                'status' => 'error',
                'message' => 'Contractor access required',
                'data' => null,
            ], 403);

            return null;
        }

        return $session;
    }

    /**
     * Build nested plan folder tree with files in each folder.
     *
     * @param list<array<string, mixed>> $folderRows
     * @param list<array<string, mixed>> $fileRows
     * @return list<array<string, mixed>>
     */
    private function buildPlanFolderTree(array $folderRows, array $fileRows): array
    {
        $filesByFolder = [];
        foreach ($fileRows as $file) {
            $folderId = isset($file['folder_id']) ? (int) $file['folder_id'] : 0;
            if ($folderId <= 0) {
                continue;
            }
            if (!isset($filesByFolder[$folderId])) {
                $filesByFolder[$folderId] = [];
            }
            $filesByFolder[$folderId][] = [
                'id' => (int) $file['id'],
                'original_name' => $file['original_name'] ?? null,
                'mime_type' => $file['mime_type'] ?? null,
                'file_size' => isset($file['file_size']) ? (int) $file['file_size'] : null,
                'folder_id' => $folderId,
                'folder_name' => $file['folder_name'] ?? null,
            ];
        }

        /** @var array<int, array<string, mixed>> $nodes */
        $nodes = [];
        foreach ($folderRows as $folder) {
            $id = (int) $folder['id'];
            $nodes[$id] = [
                'id' => $id,
                'name' => (string) ($folder['name'] ?? 'Folder'),
                'parent_id' => $folder['parent_id'] !== null ? (int) $folder['parent_id'] : null,
                'files' => $filesByFolder[$id] ?? [],
                'children' => [],
            ];
        }

        $childrenMap = [];
        $rootIds = [];
        foreach ($nodes as $id => $node) {
            $parentId = $node['parent_id'];
            if ($parentId !== null && isset($nodes[$parentId])) {
                if (!isset($childrenMap[$parentId])) {
                    $childrenMap[$parentId] = [];
                }
                $childrenMap[$parentId][] = $id;
            } else {
                $rootIds[] = $id;
            }
        }

        $buildNode = function (int $id) use (&$buildNode, &$nodes, &$childrenMap): array {
            $node = $nodes[$id];
            $childIds = $childrenMap[$id] ?? [];
            usort($childIds, static function (int $a, int $b) use (&$nodes): int {
                return strcasecmp((string) ($nodes[$a]['name'] ?? ''), (string) ($nodes[$b]['name'] ?? ''));
            });
            $children = [];
            foreach ($childIds as $childId) {
                $children[] = $buildNode($childId);
            }
            $node['children'] = $children;

            return $node;
        };

        usort($rootIds, static function (int $a, int $b) use (&$nodes): int {
            return strcasecmp((string) ($nodes[$a]['name'] ?? ''), (string) ($nodes[$b]['name'] ?? ''));
        });

        $roots = [];
        foreach ($rootIds as $rootId) {
            $roots[] = $buildNode($rootId);
        }

        return $roots;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadAssignedTasks(Connection $connection, int $projectId, ?int $contractorId, int $fallbackTaskId): array
    {
        if ($contractorId !== null && $contractorId > 0) {
            $rows = $connection->executeQuery(
                'SELECT t.id, t.project_id, t.name, t.category, t.address, t.start_planned, t.end_planned,
                        t.start_time, t.end_time, t.status, t.progress_pct, t.notes, t.milestone,
                        t.executor_type, t.contractor_id,
                        p.prj_name AS project_name
                 FROM fw_prj_tasks t
                 LEFT JOIN fw_projects p ON p.id = t.project_id
                 WHERE t.project_id = ?
                   AND t.executor_type = ?
                   AND t.contractor_id = ?
                 ORDER BY t.start_planned IS NULL ASC, t.start_planned ASC, t.name ASC',
                [$projectId, 'contractor', $contractorId]
            )->fetchAllAssociative();

            if ($rows !== []) {
                return $rows;
            }
        }

        $row = $connection->executeQuery(
            'SELECT t.id, t.project_id, t.name, t.category, t.address, t.start_planned, t.end_planned,
                    t.start_time, t.end_time, t.status, t.progress_pct, t.notes, t.milestone,
                    t.executor_type, t.contractor_id,
                    p.prj_name AS project_name
             FROM fw_prj_tasks t
             LEFT JOIN fw_projects p ON p.id = t.project_id
             WHERE t.id = ? AND t.project_id = ?
             LIMIT 1',
            [$fallbackTaskId, $projectId]
        )->fetchAssociative();

        return $row ? [$row] : [];
    }

    /**
     * @param array<string, mixed> $task
     * @return array<string, mixed>
     */
    private function formatTask(array $task): array
    {
        return [
            'id' => (int) $task['id'],
            'project_id' => (int) $task['project_id'],
            'project_name' => $task['project_name'] ?? null,
            'name' => $task['name'],
            'category' => $task['category'] ?? null,
            'address' => $task['address'] ?? null,
            'start_planned' => $task['start_planned'] ?? null,
            'end_planned' => $task['end_planned'] ?? null,
            'start_time' => $task['start_time'] ?? null,
            'end_time' => $task['end_time'] ?? null,
            'status' => $task['status'] ?? null,
            'progress_pct' => isset($task['progress_pct']) ? (int) $task['progress_pct'] : 0,
            'notes' => $task['notes'] ?? null,
            'milestone' => $task['milestone'] ?? null,
        ];
    }

    /**
     * GET /api/v1/contractor-portal/workspace
     */
    public function workspace(): void
    {
        $session = $this->denyIfNotContractor();
        if ($session === null) {
            return;
        }

        try {
            $projectId = (int) ($session['project_id'] ?? 0);
            $taskId = (int) ($session['task_id'] ?? 0);
            $contractorId = isset($session['contractor_id']) && (int) $session['contractor_id'] > 0
                ? (int) $session['contractor_id']
                : null;
            $connection = $this->database->getConnection();

            $taskRows = $this->loadAssignedTasks($connection, $projectId, $contractorId, $taskId);
            if ($taskRows === []) {
                Flight::json(['error_code' => 404, 'status' => 'error', 'message' => 'Task not found', 'data' => null], 404);

                return;
            }

            $tasks = array_map(fn (array $row): array => $this->formatTask($row), $taskRows);
            $primary = $tasks[0];
            foreach ($tasks as $t) {
                if ((int) $t['id'] === $taskId) {
                    $primary = $t;
                    break;
                }
            }

            $contractor = null;
            $resolvedContractorId = $contractorId;
            if ($resolvedContractorId === null && !empty($taskRows[0]['contractor_id'])) {
                $resolvedContractorId = (int) $taskRows[0]['contractor_id'];
            }
            if ($resolvedContractorId !== null && $resolvedContractorId > 0) {
                $contractor = $connection->executeQuery(
                    'SELECT id, name, company, phone, email, trade FROM fw_contractors WHERE id = ? LIMIT 1',
                    [$resolvedContractorId]
                )->fetchAssociative() ?: null;
            }

            $taskIds = array_map(static fn (array $t): int => (int) $t['id'], $tasks);
            $photos = [];
            try {
                $placeholders = implode(',', array_fill(0, count($taskIds), '?'));
                $params = array_merge([$projectId], $taskIds);
                $photos = $connection->executeQuery(
                    "SELECT id, project_id, task_id, work_date, slot, original_name, mime_type,
                            file_size AS size_bytes, uploaded_at AS created_at
                     FROM fw_task_field_photos
                     WHERE project_id = ? AND task_id IN ($placeholders) AND deleted_at IS NULL
                     ORDER BY work_date DESC, id DESC",
                    $params
                )->fetchAllAssociative();
            } catch (\Throwable $e) {
                $this->logger->warning('Field photos unavailable for contractor portal', ['error' => $e->getMessage()]);
            }

            $plans = [];
            $planFolders = [];
            try {
                $folderRows = $connection->executeQuery(
                    'SELECT id, name, parent_id
                     FROM fw_plan_folders
                     WHERE project_id = ?
                     ORDER BY name ASC',
                    [$projectId]
                )->fetchAllAssociative();
                $plans = $connection->executeQuery(
                    'SELECT f.id, f.original_name, f.file_name, f.mime_type, f.file_size, f.folder_id,
                            fol.name AS folder_name
                     FROM fw_plan_files f
                     INNER JOIN fw_plan_folders fol ON fol.id = f.folder_id
                     WHERE fol.project_id = ?
                     ORDER BY fol.name ASC, f.original_name ASC',
                    [$projectId]
                )->fetchAllAssociative();
                $planFolders = $this->buildPlanFolderTree($folderRows, $plans);
            } catch (\Throwable $e) {
                $this->logger->warning('Plans unavailable for contractor portal', ['error' => $e->getMessage()]);
            }

            $jobEvents = [];
            try {
                $jobEvents = $connection->executeQuery(
                    'SELECT e.id, e.title, e.description, e.location, e.start_at, e.end_at, e.all_day, e.requires_presence
                     FROM fw_calendar_events e
                     WHERE e.project_id = ?
                     ORDER BY e.start_at ASC',
                    [$projectId]
                )->fetchAllAssociative();
            } catch (\Throwable $e) {
                $this->logger->warning('Job calendar events unavailable for contractor portal', ['error' => $e->getMessage()]);
            }

            $jobTasks = [];
            try {
                $jobTasks = $connection->executeQuery(
                    'SELECT id, name, category, status, start_planned, end_planned, start_time, end_time, milestone
                     FROM fw_prj_tasks
                     WHERE project_id = ?
                       AND (start_planned IS NOT NULL OR end_planned IS NOT NULL)
                     ORDER BY start_planned IS NULL ASC, start_planned ASC, name ASC',
                    [$projectId]
                )->fetchAllAssociative();
            } catch (\Throwable $e) {
                $this->logger->warning('Job tasks unavailable for contractor portal calendar', ['error' => $e->getMessage()]);
            }

            $myTaskIds = array_map(static fn (array $t): int => (int) $t['id'], $tasks);
            $projectName = $primary['project_name'] ?? null;

            Flight::json([
                'error_code' => 0,
                'status' => 'success',
                'message' => 'Workspace loaded',
                'data' => [
                    'project' => [
                        'id' => $projectId,
                        'name' => $projectName,
                    ],
                    'task' => $primary,
                    'tasks' => $tasks,
                    'calendar' => array_map(static function (array $t): array {
                        return [
                            'task_id' => (int) $t['id'],
                            'name' => $t['name'],
                            'status' => $t['status'] ?? null,
                            'start_planned' => $t['start_planned'] ?? null,
                            'end_planned' => $t['end_planned'] ?? null,
                            'start_time' => $t['start_time'] ?? null,
                            'end_time' => $t['end_time'] ?? null,
                            'category' => $t['category'] ?? null,
                        ];
                    }, $tasks),
                    'job_calendar' => [
                        'events' => array_map(static function (array $e): array {
                            return [
                                'id' => (int) $e['id'],
                                'title' => (string) ($e['title'] ?? ''),
                                'description' => $e['description'] ?? null,
                                'location' => $e['location'] ?? null,
                                'start_at' => $e['start_at'] ?? null,
                                'end_at' => $e['end_at'] ?? null,
                                'all_day' => (bool) (int) ($e['all_day'] ?? 0),
                                'requires_presence' => (bool) (int) ($e['requires_presence'] ?? 0),
                                'source' => 'event',
                            ];
                        }, $jobEvents),
                        'tasks' => array_map(static function (array $t) use ($myTaskIds): array {
                            $id = (int) $t['id'];

                            return [
                                'id' => $id,
                                'name' => (string) ($t['name'] ?? ''),
                                'category' => $t['category'] ?? null,
                                'status' => $t['status'] ?? null,
                                'start_planned' => $t['start_planned'] ?? null,
                                'end_planned' => $t['end_planned'] ?? null,
                                'start_time' => $t['start_time'] ?? null,
                                'end_time' => $t['end_time'] ?? null,
                                'milestone' => $t['milestone'] ?? null,
                                'mine' => in_array($id, $myTaskIds, true),
                                'source' => 'task',
                            ];
                        }, $jobTasks),
                    ],
                    'plans' => array_map(static function (array $p): array {
                        return [
                            'id' => (int) $p['id'],
                            'original_name' => $p['original_name'] ?? null,
                            'mime_type' => $p['mime_type'] ?? null,
                            'file_size' => isset($p['file_size']) ? (int) $p['file_size'] : null,
                            'folder_id' => isset($p['folder_id']) ? (int) $p['folder_id'] : null,
                            'folder_name' => $p['folder_name'] ?? null,
                        ];
                    }, $plans),
                    'plan_folders' => $planFolders,
                    'contractor' => $contractor,
                    'field_photos' => array_map(static function (array $p): array {
                        return [
                            'id' => (int) $p['id'],
                            'task_id' => isset($p['task_id']) ? (int) $p['task_id'] : null,
                            'work_date' => $p['work_date'] ?? null,
                            'slot' => $p['slot'] ?? null,
                            'original_name' => $p['original_name'] ?? null,
                            'mime_type' => $p['mime_type'] ?? null,
                            'size_bytes' => isset($p['size_bytes']) ? (int) $p['size_bytes'] : null,
                            'created_at' => $p['created_at'] ?? null,
                        ];
                    }, $photos),
                    'key_expires_at' => $session['key_expires_at'] ?? null,
                ],
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('Contractor workspace failed', ['error' => $e->getMessage()]);
            Flight::json(['error_code' => 500, 'status' => 'error', 'message' => $e->getMessage(), 'data' => null], 500);
        }
    }

    /**
     * GET /api/v1/contractor-portal/field-photos/{photoId}/download
     */
    public function downloadFieldPhoto(int $photoId): void
    {
        $session = $this->denyIfNotContractor();
        if ($session === null) {
            return;
        }

        try {
            $projectId = (int) ($session['project_id'] ?? 0);
            $taskId = (int) ($session['task_id'] ?? 0);
            $contractorId = isset($session['contractor_id']) && (int) $session['contractor_id'] > 0
                ? (int) $session['contractor_id']
                : null;
            $connection = $this->database->getConnection();

            $allowedTaskIds = array_map(
                static fn (array $t): int => (int) $t['id'],
                $this->loadAssignedTasks($connection, $projectId, $contractorId, $taskId)
            );
            if ($allowedTaskIds === []) {
                Flight::json(['error_code' => 404, 'status' => 'error', 'message' => 'Photo not found', 'data' => null], 404);

                return;
            }

            $placeholders = implode(',', array_fill(0, count($allowedTaskIds), '?'));
            $params = array_merge([$photoId, $projectId], $allowedTaskIds);
            $row = $connection->executeQuery(
                "SELECT id, project_id, task_id, file_name, original_name, mime_type
                 FROM fw_task_field_photos
                 WHERE id = ? AND project_id = ? AND task_id IN ($placeholders) AND deleted_at IS NULL
                 LIMIT 1",
                $params
            )->fetchAssociative();

            if (!$row) {
                Flight::json(['error_code' => 404, 'status' => 'error', 'message' => 'Photo not found', 'data' => null], 404);

                return;
            }

            $relative = ltrim((string) ($row['file_name'] ?? ''), '/');
            $fullPath = dirname(__DIR__, 2) . '/public/' . $relative;
            if ($relative === '' || !is_file($fullPath)) {
                Flight::json(['error_code' => 404, 'status' => 'error', 'message' => 'File missing on disk', 'data' => null], 404);

                return;
            }

            $mime = (string) ($row['mime_type'] ?? 'application/octet-stream');
            $name = (string) ($row['original_name'] ?? ('photo-' . $photoId));
            header('Content-Type: ' . $mime);
            header('Content-Disposition: inline; filename="' . rawurlencode($name) . '"');
            header('Content-Length: ' . (string) filesize($fullPath));
            readfile($fullPath);
            exit;
        } catch (\Throwable $e) {
            $this->logger->error('Contractor photo download failed', ['error' => $e->getMessage()]);
            Flight::json(['error_code' => 500, 'status' => 'error', 'message' => $e->getMessage(), 'data' => null], 500);
        }
    }

    /**
     * POST /api/v1/contractor-portal/tasks/{taskId}/field-photos
     * Multipart: file|photo|attachment; optional slot=before|after (default after), work_date=YYYY-MM-DD
     */
    public function uploadFieldPhoto(int $taskId): void
    {
        $session = $this->denyIfNotContractor();
        if ($session === null) {
            return;
        }

        try {
            $projectId = (int) ($session['project_id'] ?? 0);
            $sessionTaskId = (int) ($session['task_id'] ?? 0);
            $contractorId = isset($session['contractor_id']) && (int) $session['contractor_id'] > 0
                ? (int) $session['contractor_id']
                : null;
            $connection = $this->database->getConnection();

            $allowedTaskIds = array_map(
                static fn (array $t): int => (int) $t['id'],
                $this->loadAssignedTasks($connection, $projectId, $contractorId, $sessionTaskId)
            );
            if ($taskId <= 0 || !in_array($taskId, $allowedTaskIds, true)) {
                Flight::json([
                    'error_code' => 403,
                    'status' => 'error',
                    'message' => 'Task is not assigned to this contractor access',
                    'data' => null,
                ], 403);

                return;
            }

            $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
            if (str_contains($contentType, 'multipart/form-data')) {
                $contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
                if ($contentLength > 0 && $_POST === [] && $_FILES === []) {
                    Flight::json([
                        'error_code' => 413,
                        'status' => 'error',
                        'message' => 'Upload failed: empty form data. File may exceed server limits.',
                        'data' => null,
                    ], 413);

                    return;
                }
            }

            $slotRaw = strtolower(trim((string) ($_POST['slot'] ?? $_GET['slot'] ?? 'after')));
            $slot = in_array($slotRaw, ['before', 'after'], true) ? $slotRaw : 'after';

            $workDateRaw = trim((string) ($_POST['work_date'] ?? $_GET['work_date'] ?? ''));
            if ($workDateRaw === '') {
                $workDate = (new \DateTimeImmutable('now', new \DateTimeZone('America/Toronto')))->format('Y-m-d');
            } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $workDateRaw) !== 1) {
                Flight::json([
                    'error_code' => 422,
                    'status' => 'error',
                    'message' => 'Invalid work_date. Use YYYY-MM-DD',
                    'data' => null,
                ], 422);

                return;
            } else {
                $workDate = $workDateRaw;
            }

            $count = (int) $connection->executeQuery(
                'SELECT COUNT(*) FROM fw_task_field_photos
                 WHERE project_id = ? AND task_id = ? AND work_date = ? AND slot IN (?, ?) AND deleted_at IS NULL',
                [$projectId, $taskId, $workDate, 'before', 'after']
            )->fetchOne();
            if ($count >= self::MAX_PHOTOS_PER_DAY) {
                Flight::json([
                    'error_code' => 422,
                    'status' => 'error',
                    'message' => 'Maximum ' . self::MAX_PHOTOS_PER_DAY . ' photos for this day',
                    'data' => null,
                ], 422);

                return;
            }

            $file = null;
            foreach (['file', 'photo', 'attachment'] as $key) {
                if (!isset($_FILES[$key]) || !is_array($_FILES[$key])) {
                    continue;
                }
                $candidate = $_FILES[$key];
                $uploadError = (int) ($candidate['error'] ?? UPLOAD_ERR_NO_FILE);
                if ($uploadError === UPLOAD_ERR_OK) {
                    $file = $candidate;
                    break;
                }
                if ($uploadError !== UPLOAD_ERR_NO_FILE) {
                    Flight::json([
                        'error_code' => 422,
                        'status' => 'error',
                        'message' => 'File upload failed',
                        'data' => null,
                    ], 422);

                    return;
                }
            }
            if ($file === null) {
                Flight::json([
                    'error_code' => 422,
                    'status' => 'error',
                    'message' => 'Photo file is required',
                    'data' => null,
                ], 422);

                return;
            }

            $size = (int) ($file['size'] ?? 0);
            $tmpPath = (string) ($file['tmp_name'] ?? '');
            $originalName = trim((string) ($file['name'] ?? ''));
            if ($size <= 0 || $tmpPath === '' || $originalName === '') {
                Flight::json([
                    'error_code' => 422,
                    'status' => 'error',
                    'message' => 'Photo file is required',
                    'data' => null,
                ], 422);

                return;
            }
            if ($size > self::MAX_FILE_SIZE_BYTES) {
                Flight::json([
                    'error_code' => 422,
                    'status' => 'error',
                    'message' => 'File is too large. Max size is 5MB',
                    'data' => null,
                ], 422);

                return;
            }

            $mime = 'application/octet-stream';
            if (function_exists('finfo_open')) {
                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                if ($finfo !== false) {
                    $detected = finfo_file($finfo, $tmpPath);
                    finfo_close($finfo);
                    if (is_string($detected) && $detected !== '') {
                        $mime = $detected;
                    }
                }
            }
            if ($mime === 'application/octet-stream' && !empty($file['type'])) {
                $mime = (string) $file['type'];
            }
            $ext = strtolower((string) pathinfo($originalName, PATHINFO_EXTENSION));
            $allowedExt = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp', 'heic', 'heif'];
            if (!str_starts_with(strtolower($mime), 'image/') && !in_array($ext, $allowedExt, true)) {
                Flight::json([
                    'error_code' => 422,
                    'status' => 'error',
                    'message' => 'Only image files are allowed (JPG, PNG, WebP, GIF)',
                    'data' => null,
                ], 422);

                return;
            }

            $safeOriginal = str_replace(["\r", "\n"], '', basename($originalName));
            if ($safeOriginal === '') {
                $safeOriginal = 'photo.jpg';
            }
            $storedFileName = time() . '_' . bin2hex(random_bytes(4)) . '_' . $safeOriginal;
            $relativePath = '/uploads/task-field-photos'
                . '/p-' . $projectId
                . '/t-' . $taskId
                . '/d-' . $workDate
                . '/' . $slot
                . '/' . $storedFileName;
            $fullPath = dirname(__DIR__, 2) . '/public' . $relativePath;
            $dirPath = dirname($fullPath);
            if (!is_dir($dirPath) && !mkdir($dirPath, 0755, true) && !is_dir($dirPath)) {
                Flight::json([
                    'error_code' => 500,
                    'status' => 'error',
                    'message' => 'Storage error',
                    'data' => null,
                ], 500);

                return;
            }
            if (!move_uploaded_file($tmpPath, $fullPath)) {
                Flight::json([
                    'error_code' => 500,
                    'status' => 'error',
                    'message' => 'Storage error',
                    'data' => null,
                ], 500);

                return;
            }

            $uploadedBy = $this->resolveUploaderUserId($connection, $session, $projectId);
            if ($uploadedBy <= 0) {
                @unlink($fullPath);
                Flight::json([
                    'error_code' => 500,
                    'status' => 'error',
                    'message' => 'Unable to attribute upload to a user account',
                    'data' => null,
                ], 500);

                return;
            }

            $connection->insert('fw_task_field_photos', [
                'project_id' => $projectId,
                'task_id' => $taskId,
                'work_date' => $workDate,
                'slot' => $slot,
                'file_name' => ltrim($relativePath, '/'),
                'original_name' => $safeOriginal,
                'mime_type' => $mime,
                'file_size' => $size,
                'uploaded_by' => $uploadedBy,
                'uploaded_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s.u'),
            ]);
            $id = (int) $connection->lastInsertId();

            Flight::json([
                'error_code' => 0,
                'status' => 'success',
                'message' => 'Photo uploaded',
                'data' => [
                    'id' => $id,
                    'project_id' => $projectId,
                    'task_id' => $taskId,
                    'work_date' => $workDate,
                    'slot' => $slot,
                    'original_name' => $safeOriginal,
                    'mime_type' => $mime,
                    'size_bytes' => $size,
                ],
            ], 201);
        } catch (\Throwable $e) {
            $this->logger->error('Contractor photo upload failed', ['error' => $e->getMessage()]);
            Flight::json(['error_code' => 500, 'status' => 'error', 'message' => $e->getMessage(), 'data' => null], 500);
        }
    }

    /**
     * uploaded_by has FK to fw_users; contractor sessions have user id 0.
     * Prefer the staff member who issued the access key.
     *
     * @param array<string, mixed> $session
     */
    private function resolveUploaderUserId(Connection $connection, array $session, int $projectId): int
    {
        $accessKeyId = isset($session['access_key_id']) ? (int) $session['access_key_id'] : 0;
        if ($accessKeyId > 0) {
            $createdBy = $connection->executeQuery(
                'SELECT created_by FROM fw_task_access_keys WHERE id = ? LIMIT 1',
                [$accessKeyId]
            )->fetchOne();
            if ($createdBy !== false && $createdBy !== null && (int) $createdBy > 0) {
                return (int) $createdBy;
            }
        }

        $pm = $connection->executeQuery(
            "SELECT u.id
             FROM fw_prj_team_members pt
             INNER JOIN fw_users u ON u.id = pt.user_id
             WHERE pt.project_id = ? AND u.archived_at IS NULL
             ORDER BY CASE
               WHEN LOWER(COALESCE(pt.role_in_project, '')) LIKE '%manager%' THEN 0
               WHEN LOWER(COALESCE(pt.role_in_project, '')) LIKE '%lead%' THEN 1
               ELSE 2
             END, u.id ASC
             LIMIT 1",
            [$projectId]
        )->fetchOne();
        if ($pm !== false && $pm !== null && (int) $pm > 0) {
            return (int) $pm;
        }

        $admin = $connection->executeQuery(
            "SELECT u.id
             FROM fw_users u
             INNER JOIN fw_glob_roles r ON r.id = u.role_id
             WHERE r.code = 'admin' AND u.archived_at IS NULL
             ORDER BY u.id ASC
             LIMIT 1"
        )->fetchOne();

        return $admin !== false && $admin !== null ? (int) $admin : 0;
    }

    /**
     * GET /api/v1/contractor-portal/plans/{fileId}/download
     */
    public function downloadPlanFile(int $fileId): void
    {
        $session = $this->denyIfNotContractor();
        if ($session === null) {
            return;
        }

        try {
            $projectId = (int) ($session['project_id'] ?? 0);
            $connection = $this->database->getConnection();
            $file = $connection->executeQuery(
                'SELECT f.id, f.file_name, f.original_name, f.file_path, f.file_size, f.mime_type, fol.project_id
                 FROM fw_plan_files f
                 INNER JOIN fw_plan_folders fol ON fol.id = f.folder_id
                 WHERE f.id = ? AND fol.project_id = ?
                 LIMIT 1',
                [$fileId, $projectId]
            )->fetchAssociative();

            if (!$file) {
                Flight::json(['error_code' => 404, 'status' => 'error', 'message' => 'File not found', 'data' => null], 404);

                return;
            }

            $filePath = (string) ($file['file_path'] ?? '');
            $fullPath = dirname(__DIR__, 2) . '/public' . $filePath;
            if ($filePath === '' || !is_file($fullPath)) {
                Flight::json(['error_code' => 404, 'status' => 'error', 'message' => 'File missing on disk', 'data' => null], 404);

                return;
            }

            $mime = (string) ($file['mime_type'] ?? 'application/octet-stream');
            $name = (string) ($file['original_name'] ?? ('plan-' . $fileId));
            $action = $_GET['action'] ?? 'download';
            $isPreview = $action === 'preview';

            header('Content-Type: ' . $mime);
            header('Content-Length: ' . (string) filesize($fullPath));
            if ($isPreview) {
                header('Content-Disposition: inline; filename="' . rawurlencode($name) . '"');
            } else {
                header('Content-Disposition: attachment; filename="' . rawurlencode($name) . '"');
            }
            readfile($fullPath);
            exit;
        } catch (\Throwable $e) {
            $this->logger->error('Contractor plan download failed', ['error' => $e->getMessage()]);
            Flight::json(['error_code' => 500, 'status' => 'error', 'message' => $e->getMessage(), 'data' => null], 500);
        }
    }
}
