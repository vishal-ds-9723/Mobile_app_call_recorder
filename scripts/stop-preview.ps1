$previewScript = 'C:\xampp\htdocs\groq-conversation-organizer\scripts\serve-preview.mjs'
Get-CimInstance Win32_Process -Filter "Name = 'node.exe'" | ForEach-Object {
    if ($_.CommandLine -and $_.CommandLine.Contains($previewScript)) {
        Stop-Process -Id $_.ProcessId
        Write-Host "Stopped Recap preview process $($_.ProcessId)."
    }
}
