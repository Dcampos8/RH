param(
    [string]$Tools="$HOME/AppData/Local/Temp/rh-sdk35/android-15",
    [string]$Platform="$HOME/AppData/Local/Temp/rh-sdk35/android-35/android.jar",
    [string]$Java="$env:ProgramFiles/Android/Android Studio/jbr",
    [switch]$CompileOnly
)
$ErrorActionPreference='Stop'
function Invoke-BuildTool($exe) {
    & $exe @args
    if ($LASTEXITCODE -ne 0) { throw "Error $exe" }
}
$work=Join-Path $env:TEMP ("rh-build-"+[guid]::NewGuid())
New-Item -ItemType Directory "$work/res/drawable-nodpi","$work/classes" | Out-Null
Copy-Item "$PSScriptRoot/../assets/movil512.png" "$work/res/drawable-nodpi/reloj.png"
$env:JAVA_HOME=$Java
Invoke-BuildTool "$Tools/aapt2.exe" compile --dir "$work/res" -o "$work/res.zip"
Invoke-BuildTool "$Tools/aapt2.exe" link -I $Platform --manifest "$PSScriptRoot/AndroidManifest.xml" -o "$work/app.apk" "$work/res.zip"
Invoke-BuildTool "$Java/bin/javac.exe" --release 8 -encoding UTF-8 -classpath $Platform -d "$work/classes" "$PSScriptRoot/MainActivity.java"
Invoke-BuildTool "$Java/bin/jar.exe" cf "$work/code.jar" -C "$work/classes" .
Invoke-BuildTool "$Java/bin/java.exe" -cp "$Tools/lib/d8.jar" com.android.tools.r8.D8 --min-api 26 --lib $Platform --output $work "$work/code.jar"
Invoke-BuildTool "$Java/bin/jar.exe" uf "$work/app.apk" -C $work classes.dex
Invoke-BuildTool "$Tools/zipalign.exe" -f 4 "$work/app.apk" "$work/aligned.apk"
if ($CompileOnly) { Write-Output $work; return }
$keys=Join-Path $env:LOCALAPPDATA 'RH-Firma'
$key=Join-Path $keys 'checador.p12'
$secret=Join-Path $keys 'clave.xml'
if (!(Test-Path $keys)) {
    New-Item -ItemType Directory $keys | Out-Null
    $bytes=New-Object byte[] 32
    [Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($bytes)
    ConvertTo-SecureString ([Convert]::ToBase64String($bytes)) -AsPlainText -Force | Export-Clixml $secret
}
$secure=Import-Clixml $secret
$env:RH_APK_PASS=[Net.NetworkCredential]::new('rh',$secure).Password
try {
    if (!(Test-Path $key)) {
        Invoke-BuildTool "$Java/bin/keytool.exe" -genkeypair -keystore $key -storetype PKCS12 '-storepass:env' RH_APK_PASS -alias checador -keyalg RSA -keysize 3072 -validity 12000 -dname 'CN=Checador RH'
    }
    $apk="$PSScriptRoot/../Checador-RH.apk"
    Invoke-BuildTool "$Java/bin/java.exe" -jar "$Tools/lib/apksigner.jar" sign --ks $key --ks-pass env:RH_APK_PASS --v4-signing-enabled false --out $apk "$work/aligned.apk"
    Invoke-BuildTool "$Java/bin/java.exe" -jar "$Tools/lib/apksigner.jar" verify --verbose $apk
    Invoke-BuildTool "$Tools/zipalign.exe" -c 4 $apk
} finally { Remove-Item Env:RH_APK_PASS }


