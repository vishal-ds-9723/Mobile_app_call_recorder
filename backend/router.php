<?php
declare(strict_types=1);

require_once __DIR__.'/src/Api.php';
require_once __DIR__.'/src/CallRooms.php';
require_once __DIR__.'/src/AudioChunks.php';
require_once __DIR__.'/src/Database.php';

use Recap\HttpError;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function respond(int $status, array $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

try {
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $allowed = array_filter(array_map('trim', explode(',', getenv('ALLOWED_ORIGINS') ?: 'http://localhost:5174,http://127.0.0.1:5174')));
    if ($origin !== '' && !in_array($origin, $allowed, true)) {
        throw new HttpError(403, 'This browser origin is not allowed.');
    }
    if ($origin !== '') {
        header('Access-Control-Allow-Origin: '.$origin);
        header('Vary: Origin');
        header('Access-Control-Allow-Headers: Content-Type, Authorization');
        header('Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS');
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
        respond(204, []);
    }
    $route = rtrim(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/', '/');
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($route === '/admin' && $method === 'GET') {
        $adminFile = __DIR__.'/admin/index.html';
        if (!is_file($adminFile)) {
            throw new HttpError(404, 'Admin panel not found.');
        }
        header('Content-Type: text/html; charset=utf-8');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: no-referrer');
        http_response_code(200);
        readfile($adminFile);
        exit;
    }
    if ($route === '/health' && $method === 'GET') {
        respond(200, ['status' => 'ok', 'ready' => (bool) getenv('GROQ_API_KEY'), 'service' => 'Recap']);
    }
    if (!in_array($route, ['/analyze', '/transcribe', '/call', '/recaps'], true)) {
        throw new HttpError(404, 'Endpoint not found.');
    }
    if ($route !== '/recaps' && $method !== 'POST') {
        header('Allow: POST');
        throw new HttpError(405, 'Use POST for this endpoint.');
    }
    if ($route === '/recaps' && !in_array($method, ['GET', 'POST', 'DELETE'], true)) {
        header('Allow: GET, POST, DELETE');
        throw new HttpError(405, 'Use GET, POST, or DELETE for /recaps.');
    }
    $token = getenv('RECAP_ACCESS_TOKEN') ?: '';
    $remote = $_SERVER['REMOTE_ADDR'] ?? '';
    if ($token === '' && (!in_array($remote, ['127.0.0.1', '::1'], true) || getenv('APP_ENV') === 'production')) {
        throw new HttpError(503, 'Configure RECAP_ACCESS_TOKEN before allowing remote access.');
    }
    if ($token !== '' && !hash_equals('Bearer '.$token, $_SERVER['HTTP_AUTHORIZATION'] ?? '')) {
        throw new HttpError(401, 'The server access token is missing or incorrect. Add it in Settings.');
    }
    if ($route === '/recaps') {
        Recap\limitRequests($remote.':db', getenv('RECAP_RATE_DIR') ?: sys_get_temp_dir().'/recap-rate', 300);
        $db = new Recap\Database();
        if ($method === 'GET') {
            respond(200, ['data' => $db->listRecaps()]);
        }
        if ($method === 'DELETE') {
            if (($_GET['all'] ?? '') === 'true') {
                $db->clearRecaps();
            } else {
                $id = $_GET['id'] ?? '';
                if (!is_string($id) || trim($id) === '') {
                    throw new HttpError(422, 'Specify ?id=<recap_id> or ?all=true.');
                }
                $db->deleteRecap($id);
            }
            respond(200, ['ok' => true]);
        }
        if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 300000) {
            throw new HttpError(413, 'Recap payload is too large.');
        }
        $recapBody = json_decode(file_get_contents('php://input'), true);
        if (!is_array($recapBody)) {
            throw new HttpError(422, 'Send a valid JSON recap.');
        }
        respond(200, ['data' => $db->saveRecap($recapBody)]);
    }
    if ($route === '/call') {
        Recap\limitRequests($remote.':call', getenv('RECAP_RATE_DIR') ?: sys_get_temp_dir().'/recap-rate', 1000);
        if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 60000) { throw new HttpError(413, 'Call message too large.'); }
        $callBody = json_decode(file_get_contents('php://input'), true);
        if (!is_array($callBody)) { throw new HttpError(422, 'Send a valid call message.'); }
        $callDirectory = getenv('RECAP_CALL_DIR') ?: sys_get_temp_dir().'/recap-call-rooms';
        respond(200, (new Recap\CallRooms($callDirectory))->handle($callBody));
    }
    Recap\limitRequests($remote.($route === '/transcribe' ? ':audio' : ':recap'),
        getenv('RECAP_RATE_DIR') ?: sys_get_temp_dir().'/recap-rate', $route === '/transcribe' ? 40 : 10);
    if ($route === '/analyze') {
        if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 110000) {
            throw new HttpError(413, 'The conversation is too large. Split it into shorter sections.');
        }
        $body = json_decode(file_get_contents('php://input'), true);
        if (!is_array($body)) {
            throw new HttpError(422, 'Send a valid JSON request.');
        }
        Recap\validateProcessingConsent($body);
        respond(200, ['data' => Recap\analyzeCached($body)]);
    }
    Recap\validateProcessingConsent($_POST, true);
    if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 26 * 1024 * 1024) {
        throw new HttpError(413, 'Choose an audio file smaller than 25 MB.');
    }
    $file = $_FILES['audio'] ?? null;
    if (!is_array($file) || is_array($file['error'] ?? null) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new HttpError(422, 'An audio upload is required. Check the PHP upload size limits.');
    }
    if ($file['size'] < 1 || $file['size'] > 25 * 1024 * 1024 || !is_uploaded_file($file['tmp_name'])) {
        throw new HttpError(413, 'Choose an audio file between 1 byte and 25 MB.');
    }
    $extension = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
    $mimeTypes = ['m4a' => 'audio/mp4', 'mp4' => 'audio/mp4', 'mp3' => 'audio/mpeg', 'mpeg' => 'audio/mpeg',
        'mpga' => 'audio/mpeg', 'wav' => 'audio/wav', 'flac' => 'audio/flac', 'ogg' => 'audio/ogg',
        'webm' => 'audio/webm', 'aac' => 'audio/aac', 'amr' => 'audio/amr', '3gp' => 'audio/3gpp'];
    if (!isset($mimeTypes[$extension])) {
        throw new HttpError(422, 'This audio format is not supported.');
    }
    // Yield after one new chunk so signalling/permission updates can run before
    // the client asks for the next chunk. Confirmed chunks are reused on retry.
    $response = Recap\transcribeChunks($file['tmp_name'], null, 1);
    $text = $response['transcript'] ?? null;
    if (!is_string($text)) {
        throw new HttpError(422, 'No speech was detected. Try a clearer recording.');
    }
    respond(200, $response);
} catch (HttpError $error) {
    if ($error->status === 429) {
        header('Retry-After: 60');
    }
    respond($error->status, ['error' => $error->getMessage()]);
} catch (Throwable $error) {
    // Do not leak provider credentials, input text, audio paths, or raw responses.
    respond(500, ['error' => 'The backend could not finish this request. Please retry.']);
}
