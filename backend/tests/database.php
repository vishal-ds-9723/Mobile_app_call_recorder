<?php
declare(strict_types=1);

require_once __DIR__.'/../src/Api.php';
require_once __DIR__.'/../src/Database.php';

use Recap\Database;
use Recap\HttpError;

$passed = 0;
function checkDb(bool $condition, string $label): void
{
    global $passed;
    if (!$condition) {
        throw new RuntimeException('FAILED: '.$label);
    }
    $passed++;
    echo "PASS: $label\n";
}

$pdo = new PDO('sqlite::memory:');
$db = new Database($pdo);

checkDb($db->listRecaps() === [], 'empty database returns empty list');

$sample = [
    'id' => 'recap-1',
    'title' => 'Sales discovery call',
    'overview' => 'Customer asked for pricing and a Friday demo.',
    'transcript' => "Host: We can show a demo Friday.\nGuest: Great, send pricing too.",
    'summary' => [
        'main_points' => ['Customer wants pricing and demo'],
        'decisions' => ['Demo scheduled for Friday'],
        'questions_or_risks' => ['Needs team approval'],
    ],
    'todos' => [
        ['task' => 'Send pricing sheet', 'owner' => 'Host', 'deadline' => 'Thursday', 'priority' => 'high', 'completed' => false],
        ['task' => 'Confirm Friday demo slot', 'owner' => 'Guest', 'deadline' => 'Friday', 'priority' => 'medium', 'completed' => true],
    ],
    'created_at' => '2026-12-11T07:30:00.000Z',
    'source' => 'Internet call',
    'usage' => ['total_tokens' => 420],
];

$saved = $db->saveRecap($sample);
checkDb($saved['id'] === 'recap-1' && count($saved['todos']) === 2, 'recap and todos saved');

$list = $db->listRecaps();
checkDb(count($list) === 1 && $list[0]['todos'][0]['task'] === 'Send pricing sheet', 'saved recap and todos retrieved in order');
checkDb($list[0]['todos'][1]['completed'] === true && ($list[0]['usage']['total_tokens'] ?? 0) === 420, 'todo completion and usage preserved');

// Update (toggle todo) via upsert
$sample['todos'][0]['completed'] = true;
$db->saveRecap($sample);
$updated = $db->listRecaps();
checkDb(count($updated) === 1 && $updated[0]['todos'][0]['completed'] === true, 'upsert updates existing recap and todos cleanly');

// Validation rejects invalid payload
$rejected = false;
try {
    $db->saveRecap(['id' => '', 'title' => 'Missing fields']);
} catch (HttpError $e) {
    $rejected = $e->status === 422;
}
checkDb($rejected, 'invalid recap payload rejected with 422');

// Delete one
$db->deleteRecap('recap-1');
checkDb($db->listRecaps() === [], 'deleteRecap removes recap');

// Clear all
$db->saveRecap($sample);
$sample2 = $sample;
$sample2['id'] = 'recap-2';
$db->saveRecap($sample2);
checkDb(count($db->listRecaps()) === 2, 'two recaps stored');
$db->clearRecaps();
checkDb($db->listRecaps() === [], 'clearRecaps removes all recaps');

echo "$passed database checks passed.\n";
