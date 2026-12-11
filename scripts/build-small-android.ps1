param([switch]$UniversalOnly)
$ErrorActionPreference = 'Stop'
$env:JAVA_HOME = 'C:\Program Files\Microsoft\jdk-17.0.11.9-hotspot'
$env:ANDROID_HOME = 'D:\Mobile\AndroidSDK'
$env:ANDROID_USER_HOME = 'D:\Mobile\android-user'
$env:PUB_CACHE = 'D:\Mobile\pub-cache'
$env:GRADLE_USER_HOME = 'D:\Mobile\gradle'
$env:Path = "$env:JAVA_HOME\bin;D:\Mobile\flutter\bin;D:\Mobile\AndroidSDK\platform-tools;$env:Path"
# Explicit opt-in: this local private-test artifact must reach the existing LAN
# HTTP backend. Pass it explicitly through Flutter to Gradle; do not rely on
# inherited environment-variable casing across Windows/Gradle daemon processes.
Push-Location 'D:\Mobile\projects\groq_conversation_organizer'
try {
    if (-not $UniversalOnly) {
        & 'D:\Mobile\flutter\bin\flutter.bat' build apk --release --split-per-abi --target-platform 'android-arm,android-arm64' --android-project-arg=recapPrivateTest=true
        if ($LASTEXITCODE -ne 0) { throw 'Optimized private-test APK build failed. Inspect the Gradle output.' }
        foreach ($name in @('app-arm64-v8a-release.apk', 'app-armeabi-v7a-release.apk')) {
            $apk = Get-Item -LiteralPath (Join-Path 'D:\Mobile\projects\groq_conversation_organizer\build\app\outputs\flutter-apk' $name)
            Write-Output "$($apk.Name): $([math]::Round($apk.Length / 1000000, 2)) MB"
            if ($apk.Length -gt 80000000) { throw "Size target exceeded: $($apk.Name) is larger than 80 MB." }
        }
    }
    # Also provide one convenient ARM32+ARM64 APK, excluding emulator x86 code.
    & 'D:\Mobile\flutter\bin\flutter.bat' build apk --release --target-platform 'android-arm,android-arm64' --android-project-arg=recapPrivateTest=true
    if ($LASTEXITCODE -ne 0) { throw 'Combined optimized private-test APK build failed.' }
    $combined = Get-Item -LiteralPath 'D:\Mobile\projects\groq_conversation_organizer\build\app\outputs\flutter-apk\app-release.apk'
    Write-Output "$($combined.Name): $([math]::Round($combined.Length / 1000000, 2)) MB"
    if ($combined.Length -gt 80000000) { throw 'Combined APK is over 80 MB; use an architecture-specific APK instead.' }
} finally {
    Pop-Location
}
