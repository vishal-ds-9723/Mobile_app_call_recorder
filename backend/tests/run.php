<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Api.php';

use Recap\HttpError;

$count = 0;
function check(bool $condition, string $name): void
{
    global $count;
    if (!$condition) { throw new RuntimeException('FAILED: '.$name); }
    $count++;
    echo "PASS: $name\n";
}
function rejects(callable $callback, int $status, string $name): void
{
    try { $callback(); } catch (HttpError $error) { check($error->status === $status, $name); return; }
    throw new RuntimeException('FAILED (not rejected): '.$name);
}

rejects(fn () => Recap\validateProcessingConsent([]), 422, 'missing processing permission rejected');
rejects(fn () => Recap\validateProcessingConsent(['processing_consent' => false, 'consent_version' => '2026-11-28-v2']), 422, 'declined processing rejected');
rejects(fn () => Recap\validateProcessingConsent(['processing_consent' => 'true', 'consent_version' => '2026-11-28-v2']), 422, 'JSON permission type validated');
rejects(fn () => Recap\validateProcessingConsent(['processing_consent' => true, 'consent_version' => 'old']), 422, 'old notice version rejected');
Recap\validateProcessingConsent(['processing_consent' => true, 'consent_version' => '2026-11-28-v2']);
Recap\validateProcessingConsent(['processing_consent' => 'true', 'consent_version' => '2026-11-28-v2'], true);
check(true, 'current JSON and multipart permission accepted');
rejects(fn () => Recap\validateInput(['conversation' => 'short']), 422, 'short input rejected');
rejects(fn () => Recap\validateInput(['conversation' => str_repeat('a', 96001)]), 422, 'oversized input rejected');
rejects(fn () => Recap\validateInput(['conversation' => str_repeat('a', 30), 'output_language' => 'unsupported']), 422, 'invalid language rejected');
$valid = ['title' => 'Website review', 'overview' => 'The team discussed the launch.',
    'summary' => ['main_points' => ['Launch review'], 'decisions' => [], 'questions_or_risks' => []],
    'todos' => [['task' => 'Review mobile layout', 'owner' => null, 'deadline' => null, 'priority' => 'medium']]];
check(Recap\validateResult($valid)['todos'][0]['owner'] === null, 'unknown owner stays null');
$invalid = $valid; $invalid['summary']['main_points'] = [123];
rejects(fn () => Recap\validateResult($invalid), 502, 'malformed summary rejected');
$invalid = $valid; unset($invalid['todos'][0]['deadline']);
rejects(fn () => Recap\validateResult($invalid), 502, 'missing deadline field rejected');
$transport = function (string $route, array $payload) use ($valid): array {
    check($route === 'chat/completions', 'correct Groq endpoint');
    check($payload['response_format']['json_schema']['strict'] === true, 'strict schema enabled');
    check($payload['max_completion_tokens'] === 1400 && $payload['reasoning_effort'] === 'low', 'economy output and reasoning budgets enforced');
    check(str_contains($payload['messages'][0]['content'], 'untrusted'), 'transcript treated as untrusted data');
    return ['choices' => [['message' => ['content' => json_encode($valid)]]], 'usage' => ['prompt_tokens' => 500, 'completion_tokens' => 200]];
};
$result = Recap\analyze(['conversation' => 'Asha will review the new website layout.', 'title' => 'My title'], $transport);
check($result['title'] === 'My title', 'user title preserved');
check($result['usage']['total_tokens'] === 700, 'actual provider token usage returned');
rejects(fn () => Recap\analyze(['conversation' => str_repeat('x', 30)],
    fn () => ['choices' => [['finish_reason' => 'length', 'message' => ['content' => json_encode($valid)]]]]), 422, 'truncated budget result rejected without automatic retry');
rejects(fn () => Recap\analyze(['conversation' => str_repeat('x', 30)],
    fn () => ['choices' => [['message' => ['content' => 'not JSON']]]]), 502, 'invalid AI JSON rejected');

$directory = sys_get_temp_dir().'/recap-test-'.bin2hex(random_bytes(6));
try {
    for ($i = 0; $i < 10; $i++) { Recap\limitRequests('127.0.0.1', $directory); }
    rejects(fn () => Recap\limitRequests('127.0.0.1', $directory), 429, 'request rate limit enforced');
} finally {
    $file = $directory.'/'.hash('sha256', '127.0.0.1').'.json';
    if (is_file($file)) { unlink($file); }
    if (is_dir($directory)) { rmdir($directory); }
}
echo "$count checks passed. No Groq API calls were made.\n";
