$ErrorActionPreference = 'Stop'
$sdkRoot = 'D:\Mobile\AndroidSDK'
$downloadRoot = 'D:\Mobile\sdk-downloads'
$archive = Join-Path $downloadRoot 'commandlinetools-win-15859902_latest.zip'
$expectedHash = '90ae805d20434428bffcb699c290860f19bb5f66a67e6b330067e3de801fb04a'
$sdkManager = Join-Path $sdkRoot 'cmdline-tools\latest\bin\sdkmanager.bat'
if (-not (Test-Path -LiteralPath $sdkManager)) {
    $latest = [IO.Path]::GetFullPath((Join-Path $sdkRoot 'cmdline-tools\latest'))
    if (Test-Path -LiteralPath $latest) { throw 'A cmdline-tools/latest folder already exists. Inspect it before replacing anything.' }
    New-Item -ItemType Directory -Path $downloadRoot -Force | Out-Null
    if (-not (Test-Path -LiteralPath $archive)) {
        Write-Output 'Downloading official Android command-line tools to D:\Mobile\sdk-downloads...'
        & curl.exe --fail --location --silent --show-error --retry 3 --connect-timeout 20 --output $archive 'https://dl.google.com/android/repository/commandlinetools-win-15859902_latest.zip'
        if ($LASTEXITCODE -ne 0) { throw 'The Android tools download failed.' }
    }
    $actualHash = (Get-FileHash -LiteralPath $archive -Algorithm SHA256).Hash.ToLowerInvariant()
    if ($actualHash -ne $expectedHash) { throw 'The official SHA-256 checksum did not match. Nothing was extracted or installed.' }
    Write-Output 'Official SHA-256 checksum verified.'
    $staging = Join-Path $downloadRoot ('extract-' + [guid]::NewGuid().ToString('N'))
    New-Item -ItemType Directory -Path $staging | Out-Null
    Expand-Archive -LiteralPath $archive -DestinationPath $staging
    $source = [IO.Path]::GetFullPath((Join-Path $staging 'cmdline-tools'))
    if (-not $source.StartsWith('D:\Mobile\sdk-downloads\', [StringComparison]::OrdinalIgnoreCase) -or
        -not $latest.StartsWith('D:\Mobile\AndroidSDK\', [StringComparison]::OrdinalIgnoreCase)) {
        throw 'Unexpected Android SDK move target.'
    }
    New-Item -ItemType Directory -Path (Join-Path $sdkRoot 'cmdline-tools') -Force | Out-Null
    Move-Item -LiteralPath $source -Destination $latest
    Write-Output 'Android command-line tools extracted under D:\Mobile\AndroidSDK.'
}
$env:JAVA_HOME = 'C:\Program Files\Microsoft\jdk-17.0.11.9-hotspot'
$env:ANDROID_HOME = $sdkRoot
$env:ANDROID_USER_HOME = 'D:\Mobile\android-user'
$env:PUB_CACHE = 'D:\Mobile\pub-cache'
$env:GRADLE_USER_HOME = 'D:\Mobile\gradle'
$env:Path = "$env:JAVA_HOME\bin;D:\Mobile\flutter\bin;D:\Mobile\AndroidSDK\platform-tools;$env:Path"
Write-Output 'Command-line tools ready. Next: review SDK licenses and install required packages.'
& $sdkManager --version
if ($LASTEXITCODE -ne 0) { throw 'sdkmanager could not run with the selected JDK.' }
