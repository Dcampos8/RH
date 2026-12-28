param([switch]$Programar)
$ErrorActionPreference='Stop'
$python=Join-Path $PSScriptRoot '.venv/Scripts/python.exe'
$script=Join-Path $PSScriptRoot 'cloud_bridge.py'
if (!(Test-Path $python)) { throw 'Instala el entorno de sync indicado en README.md.' }
if (!$Programar) {
    & $python $script
    exit $LASTEXITCODE
}
$credential=Get-Credential -Message 'Cuenta de Windows con acceso a CHECADOR y variables del puente'
$action=New-ScheduledTaskAction -Execute $python -Argument ('"'+$script+'"') -WorkingDirectory $PSScriptRoot
$trigger=New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(1) -RepetitionInterval (New-TimeSpan -Minutes 1)
$settings=New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -StartWhenAvailable -ExecutionTimeLimit (New-TimeSpan -Minutes 5)
Register-ScheduledTask -TaskName 'RH_Checador_Internet' -Action $action -Trigger $trigger -Settings $settings `
    -User $credential.UserName -Password $credential.GetNetworkCredential().Password -RunLevel Limited -Force
