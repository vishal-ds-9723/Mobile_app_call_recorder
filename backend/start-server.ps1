param(
    [switch]$Lan,
    [int]$Port = 8787,
    [string]$RuntimeDirectory = 'D:\Mobile\recap-runtime'
)
$ErrorActionPreference = 'Stop'
if (-not $env:GROQ_API_KEY) {
    $secureKey = Read-Host 'Enter your Groq API key (hidden; kept in this terminal only)' -AsSecureString
    $env:GROQ_API_KEY = [System.Net.NetworkCredential]::new('', $secureKey).Password
}
if ($Lan -and -not $env:RECAP_ACCESS_TOKEN) {
    $secureToken = Read-Host 'Set a private server access token (enter the same token in the app Settings)' -AsSecureString
    $env:RECAP_ACCESS_TOKEN = [System.Net.NetworkCredential]::new('', $secureToken).Password
    if (-not $env:RECAP_ACCESS_TOKEN) { throw 'A server access token is required for LAN access.' }
}
New-Item -ItemType Directory -Path $RuntimeDirectory -Force | Out-Null
$env:RECAP_RATE_DIR = Join-Path $RuntimeDirectory 'rate-limits'
$env:RECAP_CALL_DIR = Join-Path $RuntimeDirectory 'private-call-rooms'
$env:RECAP_AUDIO_DIR = Join-Path $RuntimeDirectory 'audio-work'
$env:RECAP_CACHE_DIR = Join-Path $RuntimeDirectory 'ai-cache'
if (-not $env:FFMPEG_BINARY) {
    $ffmpegCommand = Get-Command ffmpeg.exe -ErrorAction SilentlyContinue
    if (-not $ffmpegCommand) { throw 'FFmpeg is required for audio chunking. Set FFMPEG_BINARY to its full path.' }
    $env:FFMPEG_BINARY = $ffmpegCommand.Source
}
$bindAddress = if ($Lan) { '0.0.0.0' } else { '127.0.0.1' }
Write-Host "Recap backend: http://${bindAddress}:$Port"
Write-Host 'Groq key stays on the server. Ctrl+C stops the server.'
Write-Host 'Economy mode: 120-second overlapping audio chunks, one final recap, 1,400 output-token cap.'
& php -d 'upload_max_filesize=25M' -d 'post_max_size=26M' -d 'max_execution_time=150' -d "upload_tmp_dir=$RuntimeDirectory" -S "${bindAddress}:$Port" (Join-Path $PSScriptRoot 'router.php')
