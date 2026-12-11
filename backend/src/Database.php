<?php
declare(strict_types=1);

namespace Recap;

use PDO;
use PDOException;

final class Database
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? self::connectMySql();
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->ensureTables();
    }

    private static function connectMySql(): PDO
    {
        if (!extension_loaded('pdo_mysql')) {
            throw new HttpError(503, 'Enable the PHP pdo_mysql extension to use MySQL.');
        }
        $host = getenv('MYSQL_HOST') ?: '127.0.0.1';
        $port = getenv('MYSQL_PORT') ?: '3306';
        $db = getenv('MYSQL_DB') ?: 'recap_db';
        $user = getenv('MYSQL_USER') ?: 'root';
        $pass = getenv('MYSQL_PASS');
        $password = $pass === false ? '' : $pass;
        if (!preg_match('/^[A-Za-z0-9_]+$/', $db)) {
            throw new HttpError(503, 'MYSQL_DB must contain only letters, numbers, and underscores.');
        }
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 5,
        ];
        try {
            $serverPdo = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $password, $options);
            $serverPdo->exec("CREATE DATABASE IF NOT EXISTS `{$db}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            return new PDO("mysql:host={$host};port={$port};dbname={$db};charset=utf8mb4", $user, $password, $options);
        } catch (PDOException) {
            throw new HttpError(503, 'Could not connect to MySQL. Start MySQL in XAMPP and check MYSQL_HOST/MYSQL_DB/MYSQL_USER/MYSQL_PASS.');
        }
    }

    private function ensureTables(): void
    {
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'sqlite') {
            $this->pdo->exec('PRAGMA foreign_keys = ON');
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS recaps (
                    id TEXT NOT NULL PRIMARY KEY,
                    title TEXT NOT NULL,
                    overview TEXT NOT NULL,
                    transcript TEXT NOT NULL,
                    summary_json TEXT NOT NULL,
                    usage_json TEXT NULL,
                    source TEXT NOT NULL DEFAULT "Text",
                    caller_name TEXT NULL,
                    caller_number TEXT NULL,
                    call_duration INTEGER NULL,
                    created_at TEXT NOT NULL
                )'
            );
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS todos (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    recap_id TEXT NOT NULL,
                    position INTEGER NOT NULL DEFAULT 0,
                    task TEXT NOT NULL,
                    owner TEXT NULL,
                    deadline TEXT NULL,
                    priority TEXT NOT NULL DEFAULT "medium",
                    completed INTEGER NOT NULL DEFAULT 0,
                    FOREIGN KEY (recap_id) REFERENCES recaps(id) ON DELETE CASCADE
                )'
            );
            return;
        }
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS recaps (
                id VARCHAR(64) NOT NULL PRIMARY KEY,
                title VARCHAR(500) NOT NULL,
                overview TEXT NOT NULL,
                transcript LONGTEXT NOT NULL,
                summary_json LONGTEXT NOT NULL,
                usage_json TEXT NULL,
                source VARCHAR(64) NOT NULL DEFAULT \'Text\',
                caller_name VARCHAR(255) NULL,
                caller_number VARCHAR(64) NULL,
                call_duration INT NULL,
                created_at VARCHAR(64) NOT NULL,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $this->ensureColumn('recaps', 'caller_name', 'VARCHAR(255) NULL AFTER source');
        $this->ensureColumn('recaps', 'caller_number', 'VARCHAR(64) NULL AFTER caller_name');
        $this->ensureColumn('recaps', 'call_duration', 'INT NULL AFTER caller_number');
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS todos (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                recap_id VARCHAR(64) NOT NULL,
                position INT NOT NULL DEFAULT 0,
                task TEXT NOT NULL,
                owner VARCHAR(255) NULL,
                deadline VARCHAR(255) NULL,
                priority ENUM(\'low\', \'medium\', \'high\') NOT NULL DEFAULT \'medium\',
                completed TINYINT(1) NOT NULL DEFAULT 0,
                INDEX idx_todos_recap_position (recap_id, position),
                CONSTRAINT fk_todos_recap FOREIGN KEY (recap_id)
                    REFERENCES recaps(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }

    private function ensureColumn(string $table, string $column, string $definition): void
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tbl AND COLUMN_NAME = :col'
        );
        $stmt->execute([':tbl' => $table, ':col' => $column]);
        if ($stmt->fetch() === false) {
            $this->pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
        }
    }

    public function listRecaps(): array
    {
        $rows = $this->pdo->query(
            'SELECT id, title, overview, transcript, summary_json, usage_json, source, caller_name, caller_number, call_duration, created_at
             FROM recaps
             ORDER BY created_at DESC'
        )->fetchAll();
        if ($rows === []) {
            return [];
        }
        $todoRows = $this->pdo->query(
            'SELECT recap_id, task, owner, deadline, priority, completed
             FROM todos
             ORDER BY recap_id ASC, position ASC, id ASC'
        )->fetchAll();
        $todosByRecap = [];
        foreach ($todoRows as $todo) {
            $todosByRecap[$todo['recap_id']][] = [
                'task' => (string) $todo['task'],
                'owner' => $todo['owner'] === null ? null : (string) $todo['owner'],
                'deadline' => $todo['deadline'] === null ? null : (string) $todo['deadline'],
                'priority' => (string) $todo['priority'],
                'completed' => (int) $todo['completed'] === 1,
            ];
        }
        $recaps = [];
        foreach ($rows as $row) {
            $summary = json_decode((string) $row['summary_json'], true);
            if (!is_array($summary)) {
                $summary = ['main_points' => [], 'decisions' => [], 'questions_or_risks' => []];
            }
            $item = [
                'id' => (string) $row['id'],
                'title' => (string) $row['title'],
                'overview' => (string) $row['overview'],
                'transcript' => (string) $row['transcript'],
                'summary' => [
                    'main_points' => array_values($summary['main_points'] ?? []),
                    'decisions' => array_values($summary['decisions'] ?? []),
                    'questions_or_risks' => array_values($summary['questions_or_risks'] ?? []),
                ],
                'todos' => $todosByRecap[$row['id']] ?? [],
                'created_at' => (string) $row['created_at'],
                'source' => (string) $row['source'],
                'is_example' => false,
            ];
            if (($row['caller_name'] ?? null) !== null && $row['caller_name'] !== '') {
                $item['caller_name'] = (string) $row['caller_name'];
            }
            if (($row['caller_number'] ?? null) !== null && $row['caller_number'] !== '') {
                $item['caller_number'] = (string) $row['caller_number'];
            }
            if (($row['call_duration'] ?? null) !== null) {
                $item['call_duration'] = (int) $row['call_duration'];
            }
            if ($row['usage_json'] !== null && $row['usage_json'] !== '') {
                $usage = json_decode((string) $row['usage_json'], true);
                if (is_array($usage)) {
                    $item['usage'] = $usage;
                }
            }
            $recaps[] = $item;
        }
        return $recaps;
    }

    public function saveRecap(array $body): array
    {
        $id = $body['id'] ?? null;
        $title = $body['title'] ?? null;
        $overview = $body['overview'] ?? null;
        $transcript = $body['transcript'] ?? '';
        $summary = $body['summary'] ?? null;
        $todos = $body['todos'] ?? [];
        $createdAt = $body['created_at'] ?? null;
        $source = $body['source'] ?? 'Text';
        $callerName = isset($body['caller_name']) && is_string($body['caller_name']) && trim($body['caller_name']) !== ''
            ? substr(trim($body['caller_name']), 0, 255) : null;
        $callerNumber = isset($body['caller_number']) && is_string($body['caller_number']) && trim($body['caller_number']) !== ''
            ? substr(trim($body['caller_number']), 0, 64) : null;
        $callDuration = isset($body['call_duration']) && is_numeric($body['call_duration']) && (int) $body['call_duration'] >= 0
            ? (int) $body['call_duration'] : null;
        $usage = $body['usage'] ?? null;

        if (!is_string($id) || trim($id) === '' || strlen($id) > 64 ||
            !is_string($title) || trim($title) === '' || strlen($title) > 500 ||
            !is_string($overview) || trim($overview) === '' ||
            !is_string($transcript) || strlen($transcript) > 200000 ||
            !is_array($summary) || !is_array($todos) || !array_is_list($todos) ||
            !is_string($createdAt) || trim($createdAt) === '' || strlen($createdAt) > 64 ||
            !is_string($source) || strlen($source) > 64) {
            throw new HttpError(422, 'Invalid recap payload.');
        }

        $cleanSummary = [];
        foreach (['main_points', 'decisions', 'questions_or_risks'] as $key) {
            $list = $summary[$key] ?? [];
            if (!is_array($list) || !array_is_list($list)) {
                throw new HttpError(422, 'Invalid recap summary.');
            }
            $cleanSummary[$key] = array_values(array_map(
                static fn ($v) => is_string($v) ? $v : throw new HttpError(422, 'Summary items must be strings.'),
                $list
            ));
        }

        $cleanTodos = [];
        foreach ($todos as $todo) {
            if (!is_array($todo) || !is_string($todo['task'] ?? null) || trim($todo['task']) === '') {
                throw new HttpError(422, 'Invalid to-do item.');
            }
            $owner = $todo['owner'] ?? null;
            $deadline = $todo['deadline'] ?? null;
            $priority = $todo['priority'] ?? 'medium';
            $completed = (bool) ($todo['completed'] ?? false);
            if (($owner !== null && !is_string($owner)) ||
                ($deadline !== null && !is_string($deadline)) ||
                !in_array($priority, ['low', 'medium', 'high'], true)) {
                throw new HttpError(422, 'Invalid to-do fields.');
            }
            $cleanTodos[] = [
                'task' => $todo['task'],
                'owner' => $owner,
                'deadline' => $deadline,
                'priority' => $priority,
                'completed' => $completed,
            ];
        }

        $summaryJson = json_encode($cleanSummary, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $usageJson = is_array($usage) ? json_encode($usage, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : null;
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        $this->pdo->beginTransaction();
        try {
            if ($driver === 'sqlite') {
                $stmt = $this->pdo->prepare(
                    'INSERT INTO recaps (id, title, overview, transcript, summary_json, usage_json, source, caller_name, caller_number, call_duration, created_at)
                     VALUES (:id, :title, :overview, :transcript, :summary_json, :usage_json, :source, :caller_name, :caller_number, :call_duration, :created_at)
                     ON CONFLICT(id) DO UPDATE SET
                        title = excluded.title,
                        overview = excluded.overview,
                        transcript = excluded.transcript,
                        summary_json = excluded.summary_json,
                        usage_json = excluded.usage_json,
                        source = excluded.source,
                        caller_name = excluded.caller_name,
                        caller_number = excluded.caller_number,
                        call_duration = excluded.call_duration,
                        created_at = excluded.created_at'
                );
            } else {
                $stmt = $this->pdo->prepare(
                    'INSERT INTO recaps (id, title, overview, transcript, summary_json, usage_json, source, caller_name, caller_number, call_duration, created_at)
                     VALUES (:id, :title, :overview, :transcript, :summary_json, :usage_json, :source, :caller_name, :caller_number, :call_duration, :created_at)
                     ON DUPLICATE KEY UPDATE
                        title = VALUES(title),
                        overview = VALUES(overview),
                        transcript = VALUES(transcript),
                        summary_json = VALUES(summary_json),
                        usage_json = VALUES(usage_json),
                        source = VALUES(source),
                        caller_name = VALUES(caller_name),
                        caller_number = VALUES(caller_number),
                        call_duration = VALUES(call_duration),
                        created_at = VALUES(created_at)'
                );
            }
            $stmt->execute([
                ':id' => $id,
                ':title' => $title,
                ':overview' => $overview,
                ':transcript' => $transcript,
                ':summary_json' => $summaryJson,
                ':usage_json' => $usageJson,
                ':source' => $source,
                ':caller_name' => $callerName,
                ':caller_number' => $callerNumber,
                ':call_duration' => $callDuration,
                ':created_at' => $createdAt,
            ]);

            $del = $this->pdo->prepare('DELETE FROM todos WHERE recap_id = :id');
            $del->execute([':id' => $id]);

            if ($cleanTodos !== []) {
                $ins = $this->pdo->prepare(
                    'INSERT INTO todos (recap_id, position, task, owner, deadline, priority, completed)
                     VALUES (:recap_id, :position, :task, :owner, :deadline, :priority, :completed)'
                );
                foreach ($cleanTodos as $pos => $todo) {
                    $ins->execute([
                        ':recap_id' => $id,
                        ':position' => $pos,
                        ':task' => $todo['task'],
                        ':owner' => $todo['owner'],
                        ':deadline' => $todo['deadline'],
                        ':priority' => $todo['priority'],
                        ':completed' => $todo['completed'] ? 1 : 0,
                    ]);
                }
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $saved = [
            'id' => $id,
            'title' => $title,
            'overview' => $overview,
            'transcript' => $transcript,
            'summary' => $cleanSummary,
            'todos' => $cleanTodos,
            'created_at' => $createdAt,
            'source' => $source,
            'is_example' => false,
        ];
        if ($callerName !== null) {
            $saved['caller_name'] = $callerName;
        }
        if ($callerNumber !== null) {
            $saved['caller_number'] = $callerNumber;
        }
        if ($callDuration !== null) {
            $saved['call_duration'] = $callDuration;
        }
        if (is_array($usage)) {
            $saved['usage'] = $usage;
        }
        return $saved;
    }

    public function deleteRecap(string $id): void
    {
        if (trim($id) === '' || strlen($id) > 64) {
            throw new HttpError(422, 'Provide a valid recap id.');
        }
        $stmt = $this->pdo->prepare('DELETE FROM recaps WHERE id = :id');
        $stmt->execute([':id' => $id]);
    }

    public function clearRecaps(): void
    {
        $this->pdo->exec('DELETE FROM recaps');
    }
}
