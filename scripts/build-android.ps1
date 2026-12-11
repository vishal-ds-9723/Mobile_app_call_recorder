$ErrorActionPreference = 'Stop'
$env:JAVA_HOME = 'C:\Program Files\Microsoft\jdk-17.0.11.9-hotspot'
$env:ANDROID_HOME = 'D:\Mobile\AndroidSDK'
$env:ANDROID_USER_HOME = 'D:\Mobile\android-user'
$env:PUB_CACHE = 'D:\Mobile\pub-cache'
$env:GRADLE_USER_HOME = 'D:\Mobile\gradle'
$env:Path = "$env:JAVA_HOME\bin;D:\Mobile\flutter\bin;D:\Mobile\AndroidSDK\platform-tools;D:\Mobile\AndroidSDK\cmdline-tools\latest\bin;$env:Path"
[Environment]::SetEnvironmentVariable('ANDROID_HOME', $env:ANDROID_HOME, 'User')
$userPath = [string][Environment]::GetEnvironmentVariable('Path', 'User')
$entries = @($userPath -split ';' | Where-Object { $_ })
foreach ($entry in @('D:\Mobile\flutter\bin', 'D:\Mobile\AndroidSDK\platform-tools', 'D:\Mobile\AndroidSDK\cmdline-tools\latest\bin')) {
    if ($entries -notcontains $entry) { $entries += $entry }
}
[Environment]::SetEnvironmentVariable('Path', ($entries -join ';'), 'User')
& 'D:\Mobile\flutter\bin\flutter.bat' config --android-sdk 'D:\Mobile\AndroidSDK'
if ($LASTEXITCODE -ne 0) { throw 'Flutter Android SDK configuration failed.' }
& 'D:\Mobile\flutter\bin\flutter.bat' config --jdk-dir 'C:\Program Files\Microsoft\jdk-17.0.11.9-hotspot'
if ($LASTEXITCODE -ne 0) { throw 'Flutter JDK configuration failed.' }
Push-Location 'D:\Mobile\projects\groq_conversation_organizer'
try {
    & 'D:\Mobile\flutter\bin\flutter.bat' build apk --debug
    if ($LASTEXITCODE -ne 0) { throw 'Android debug APK build failed. Inspect the Gradle output.' }
} finally { Pop-Location }
