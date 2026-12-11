<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Api.php';
require_once __DIR__.'/../src/CallRooms.php';

use Recap\CallRooms;
use Recap\HttpError;

$checks = 0;
function ok(bool $value, string $label): void {
    global $checks;
    if (!$value) { throw new RuntimeException('FAILED: '.$label); }
    ++$checks; echo "PASS: $label\n";
}
function denied(callable $action, int $status, string $label): void {
    try { $action(); } catch (HttpError $error) { ok($error->status === $status, $label); return; }
    throw new RuntimeException('FAILED (not rejected): '.$label);
}
$directory = sys_get_temp_dir().'/recap-calls-test-'.bin2hex(random_bytes(8));
$rooms = new CallRooms($directory);
$room = null;
try {
    $host = $rooms->handle(['action' => 'create', 'name' => 'Host']); $room = $host['room'];
    $guest = $rooms->handle(['action' => 'join', 'room' => $room, 'name' => 'Guest']);
    $h = array_intersect_key($host, array_flip(['room', 'role', 'participant_token']));
    $g = array_intersect_key($guest, array_flip(['room', 'role', 'participant_token']));
    denied(fn () => $rooms->handle(['action' => 'join', 'room' => $room, 'name' => 'Third']), 409, 'third participant rejected');
    denied(fn () => $rooms->handle([...$h, 'participant_token' => 'wrong', 'action' => 'poll']), 401, 'wrong participant token rejected');
    denied(fn () => $rooms->handle([...$h, 'action' => 'record_start']), 403, 'recording blocked without both grants');
    $rooms->handle([...$h, 'action' => 'consent', 'notice_version' => '2026-11-28-v2', 'recording' => true, 'analysis' => true]);
    denied(fn () => $rooms->handle([...$h, 'action' => 'record_start']), 403, 'host grant alone is insufficient');
    $rooms->handle([...$g, 'action' => 'consent', 'notice_version' => '2026-11-28-v2', 'recording' => true, 'analysis' => true]);
    denied(fn () => $rooms->handle([...$g, 'action' => 'record_start']), 403, 'only host can start the test recorder');
    $state = $rooms->handle([...$h, 'action' => 'record_start']);
    ok($state['recording'] === true, 'recording starts after both devices agree');
    ok(!str_contains(json_encode($state), 'token_hash'), 'participant token hashes are not returned');
    $state = $rooms->handle([...$g, 'action' => 'consent', 'notice_version' => '2026-11-28-v2', 'recording' => false, 'analysis' => false]);
    ok($state['recording'] === false && !$state['both_analysis'], 'withdrawal stops recording state and blocks analysis');
    $rooms->handle([...$h, 'action' => 'signal', 'type' => 'offer', 'payload' => ['sdp' => 'test']]);
    $state = $rooms->handle([...$g, 'action' => 'poll']);
    ok(count($state['events']) === 1 && $state['events'][0]['type'] === 'offer', 'signals delivered to the other peer');
    $state = $rooms->handle([...$h, 'action' => 'poll']);
    ok($state['events'] === [], 'own signals are not echoed');
    $state = $rooms->handle([...$g, 'action' => 'poll', 'after' => 1]);
    ok($state['events'] === [], 'signal cursor prevents redelivery');
    $rooms->handle([...$h, 'action' => 'end']);
    denied(fn () => $rooms->handle([...$h, 'action' => 'record_start']), 409, 'ended call cannot restart recording');
} finally {
    if ($room !== null && is_file($directory.'/'.$room.'.json')) { unlink($directory.'/'.$room.'.json'); }
    if (is_dir($directory)) { rmdir($directory); }
}
echo "$checks private-call checks passed. No audio or Groq request was made.\n";
