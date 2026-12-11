<?php
declare(strict_types=1);
namespace Recap;

/** Private, short-lived text-only retry cache. Never stores raw audio or keys. */
final class ProcessingCache
{
    private $handle;
    public array $data;
    public function __construct(string $kind, string $fingerprint)
    {
        $directory = getenv('RECAP_CACHE_DIR') ?: (PHP_OS_FAMILY === 'Windows'
            ? 'D:/Mobile/recap-runtime/ai-cache' : sys_get_temp_dir().'/recap-ai-cache');
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new HttpError(503, 'The private processing cache is not writable.');
        }
        foreach (new \DirectoryIterator($directory) as $entry) {
            if (!$entry->isLink() && $entry->isFile() && preg_match('/^recap-[a-f0-9]{64}\.json$/', $entry->getFilename()) && $entry->getMTime() < time() - 3600) {
                // Do not remove a file being used by another worker.
                $expired = @fopen($entry->getPathname(), 'r+');
                if ($expired && flock($expired, LOCK_EX | LOCK_NB)) {
                    flock($expired, LOCK_UN); fclose($expired); @unlink($entry->getPathname());
                } elseif ($expired) { fclose($expired); }
            }
        }
        $scope = getenv('RECAP_ACCESS_TOKEN') ?: 'private-loopback';
        $key = hash_hmac('sha256', $kind.'|economy-v2|'.$fingerprint, $scope);
        $path = $directory.'/recap-'.$key.'.json';
        if (is_link($path)) { throw new HttpError(503, 'Unexpected processing-cache path.'); }
        $this->handle = fopen($path, 'c+');
        if (!$this->handle || !flock($this->handle, LOCK_EX | LOCK_NB)) {
            if ($this->handle) { fclose($this->handle); }
            throw new HttpError(409, 'This recording is already being processed. Wait for that request before retrying.');
        }
        $raw = stream_get_contents($this->handle);
        $value = json_decode($raw ?: '{}', true);
        $this->data = is_array($value) && ($value['created'] ?? 0) > time() - 3600 ? $value : ['created' => time()];
    }
    public function save(): void
    {
        $json = json_encode($this->data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        rewind($this->handle); ftruncate($this->handle, 0);
        if (fwrite($this->handle, $json) !== strlen($json)) { throw new HttpError(503, 'Could not save processing progress.'); }
        fflush($this->handle);
    }
    public function __destruct()
    {
        if (is_resource($this->handle)) { flock($this->handle, LOCK_UN); fclose($this->handle); }
    }
}
