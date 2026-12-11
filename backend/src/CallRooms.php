<?php
declare(strict_types=1);
namespace Recap;

/** Private two-device test signalling. Not a public user-authentication system. */
final class CallRooms
{
    public function __construct(private readonly string $directory) {}

    public function handle(array $request): array
    {
        $action = $request['action'] ?? '';
        if ($action === 'create') {
            $room = bin2hex(random_bytes(8));
            $token = bin2hex(random_bytes(32));
            $state = ['created' => time(), 'ended' => false, 'recording' => false,
                'peers' => ['host' => $this->peer($request, $token), 'guest' => null], 'seq' => 0, 'events' => []];
            $this->prepare();
            $file = fopen($this->path($room), 'x');
            if (!$file) { throw new HttpError(503, 'Could not create a private call room.'); }
            try { fwrite($file, json_encode($state, JSON_THROW_ON_ERROR)); } finally { fclose($file); }
            return ['room' => $room, 'role' => 'host', 'participant_token' => $token, 'ice_servers' => $this->iceServers()];
        }
        $room = $request['room'] ?? '';
        if (!is_string($room) || !preg_match('/^[a-f0-9]{16}$/', $room)) {
            throw new HttpError(422, 'Enter the 16-character room code shared by the other participant.');
        }
        $file = @fopen($this->path($room), 'r+');
        if (!$file) { throw new HttpError(404, 'This room does not exist or has expired.'); }
        if (!flock($file, LOCK_EX)) { fclose($file); throw new HttpError(503, 'Call signalling is unavailable.'); }
        try {
            $state = json_decode(stream_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
            if (time() - $state['created'] > 3600) {
                throw new HttpError(410, 'This test room has expired. Create a new room.');
            }
            if ($action === 'join') {
                if ($state['ended'] || $state['peers']['guest'] !== null) { throw new HttpError(409, 'This two-person room is already occupied or ended.'); }
                $token = bin2hex(random_bytes(32));
                $state['peers']['guest'] = $this->peer($request, $token);
                $response = ['room' => $room, 'role' => 'guest', 'participant_token' => $token, 'ice_servers' => $this->iceServers()];
            } else {
                $role = $request['role'] ?? '';
                $token = $request['participant_token'] ?? '';
                if (!in_array($role, ['host', 'guest'], true) || !is_string($token) ||
                    !is_array($state['peers'][$role]) || !hash_equals($state['peers'][$role]['token_hash'], hash('sha256', $token))) {
                    throw new HttpError(401, 'This device is not authorized for this room.');
                }
                if ($state['ended'] && !in_array($action, ['poll', 'end', 'consent'], true)) { throw new HttpError(409, 'The call has ended.'); }
                switch ($action) {
                    case 'poll': break;
                    case 'signal':
                        if (!in_array($request['type'] ?? '', ['offer', 'answer', 'candidate'], true) || !is_array($request['payload'] ?? null)) {
                            throw new HttpError(422, 'Invalid call signalling message.');
                        }
                        if (count($state['events']) >= 256) { throw new HttpError(429, 'Too many signalling messages. Create a new test room.'); }
                        $state['events'][] = ['seq' => ++$state['seq'], 'from' => $role,
                            'type' => $request['type'], 'payload' => $request['payload']];
                        break;
                    case 'consent':
                        if (($request['notice_version'] ?? '') !== '2026-11-28-v2' ||
                            !is_bool($request['recording'] ?? null) || !is_bool($request['analysis'] ?? null)) {
                            throw new HttpError(422, 'Review the current recording and AI notice before agreeing.');
                        }
                        $state['peers'][$role]['recording'] = $request['recording'];
                        $state['peers'][$role]['analysis'] = $request['analysis'];
                        if (!$request['recording'] || !$request['analysis']) { $state['recording'] = false; }
                        break;
                    case 'record_start':
                        if ($role !== 'host' || !$this->both($state, 'recording') || !$this->both($state, 'analysis')) {
                            throw new HttpError(403, 'Both participants must agree on their own devices before recording for AI.');
                        }
                        $state['recording'] = true;
                        break;
                    case 'record_stop': $state['recording'] = false; break;
                    case 'end': $state['recording'] = false; $state['ended'] = true; break;
                    default: throw new HttpError(422, 'Unknown call action.');
                }
                $after = max(0, (int) ($request['after'] ?? 0));
                $response = ['ended' => $state['ended'], 'recording' => $state['recording'],
                    'both_recording' => $this->both($state, 'recording'), 'both_analysis' => $this->both($state, 'analysis'),
                    'peers' => array_map(static fn ($p) => $p === null ? null : array_diff_key($p, ['token_hash' => true]), $state['peers']),
                    'events' => array_values(array_filter($state['events'], static fn ($e) => $e['seq'] > $after && $e['from'] !== $role))];
            }
            rewind($file); ftruncate($file, 0); fwrite($file, json_encode($state, JSON_THROW_ON_ERROR)); fflush($file);
            return $response;
        } finally { flock($file, LOCK_UN); fclose($file); }
    }

    private function peer(array $request, string $token): array
    {
        $name = $request['name'] ?? '';
        if (!is_string($name) || trim($name) === '' || strlen($name) > 120) {
            throw new HttpError(422, 'Enter a short display name for this private call.');
        }
        return ['name' => trim($name), 'token_hash' => hash('sha256', $token), 'recording' => false, 'analysis' => false];
    }
    private function both(array $state, string $field): bool
    {
        return ($state['peers']['host'][$field] ?? false) && ($state['peers']['guest'][$field] ?? false);
    }
    private function path(string $room): string { return $this->directory.'/'.$room.'.json'; }
    private function prepare(): void
    {
        if (!is_dir($this->directory) && !mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new HttpError(503, 'The call runtime directory is not writable.');
        }
        // Delete only expired room files generated by this service, within its own directory.
        foreach (new \DirectoryIterator($this->directory) as $entry) {
            if ($entry->isFile() && preg_match('/^[a-f0-9]{16}\.json$/', $entry->getFilename()) && $entry->getMTime() < time() - 3600) {
                @unlink($entry->getPathname());
            }
        }
    }
    private function iceServers(): array
    {
        $raw = getenv('RECAP_ICE_SERVERS');
        if (!$raw) { return [['urls' => 'stun:stun.l.google.com:19302']]; }
        $value = json_decode($raw, true);
        if (!is_array($value) || !array_is_list($value)) { throw new HttpError(503, 'RECAP_ICE_SERVERS must contain a JSON list.'); }
        return $value;
    }
}
