param(
    [Parameter(Mandatory)]
    [string]$PhpPath
)

$ErrorActionPreference = 'Stop'
$php = (Resolve-Path -LiteralPath $PhpPath).Path
$program = Join-Path $PSScriptRoot 'credentials-telegram.php'
$taskName = 'RH_Credentials_Telegram'
$mexico = [TimeZoneInfo]::FindSystemTimeZoneById('Central Standard Time (Mexico)')
$mexicoNow = [TimeZoneInfo]::ConvertTime([DateTimeOffset]::Now, $mexico)
$nextRun = $mexicoNow.Date.AddHours(9)
if ($nextRun -le $mexicoNow.DateTime) {
    $nextRun = $nextRun.AddDays(1)
}
$start = [DateTimeOffset]::new($nextRun, $mexico.GetUtcOffset($nextRun))

$credential = Get-Credential -Message 'Cuenta de Windows con acceso a CHECADOR, ADMP24 y Telegram.'
$action = New-ScheduledTaskAction -Execute $php -Argument ('"' + $program + '"') -WorkingDirectory $PSScriptRoot
$trigger = New-ScheduledTaskTrigger -Daily -At $start.LocalDateTime
$trigger.StartBoundary = $start.ToString("yyyy-MM-dd'T'HH:mm:sszzz", [Globalization.CultureInfo]::InvariantCulture)
$settings = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Minutes 5)

Register-ScheduledTask -TaskName $taskName -Action $action -Trigger $trigger -Settings $settings `
    -User $credential.UserName -Password $credential.GetNetworkCredential().Password `
    -RunLevel Limited -Description 'Envia el resumen diario de licencias y aptos por Telegram.' -Force | Out-Null

Write-Host "Tarea $taskName instalada para las 09:00."

$responsesProgram = Join-Path $PSScriptRoot 'credentials-telegram-responses.php'
$responsesAction = New-ScheduledTaskAction -Execute $php -Argument ('"' + $responsesProgram + '"') -WorkingDirectory $PSScriptRoot
$responsesTrigger = New-ScheduledTaskTrigger -Daily -At (Get-Date).AddMinutes(1)
$repetition = New-ScheduledTaskTrigger -Once -At (Get-Date) -RepetitionInterval (New-TimeSpan -Minutes 1) `
    -RepetitionDuration (New-TimeSpan -Days 1)
$responsesTrigger.Repetition = $repetition.Repetition
$responsesSettings = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -StartWhenAvailable `
    -ExecutionTimeLimit (New-TimeSpan -Minutes 3)

Register-ScheduledTask -TaskName 'RH_Credentials_Telegram_Responses' -Action $responsesAction `
    -Trigger $responsesTrigger -Settings $responsesSettings `
    -User $credential.UserName -Password $credential.GetNetworkCredential().Password `
    -RunLevel Limited -Description 'Atiende las selecciones de licencias y aptos dentro de Telegram.' -Force | Out-Null

Write-Host 'Tarea RH_Credentials_Telegram_Responses instalada.'
