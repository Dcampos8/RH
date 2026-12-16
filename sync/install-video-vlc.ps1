param(
    [Parameter(Position = 0)]
    [string]$VideoUri
)

$ErrorActionPreference = 'Stop'

if ($PSBoundParameters.ContainsKey('VideoUri')) {
    try {
        if ($VideoUri -cnotmatch '\Arh-vlc:([A-Za-z0-9_-]{1,8192})\z') {
            throw 'El enlace de video no es valido.'
        }

        $encoded = $Matches[1].Replace('-', '+').Replace('_', '/')
        $encoded = $encoded.PadRight($encoded.Length + (4 - $encoded.Length % 4) % 4, '=')
        $utf8 = New-Object System.Text.UTF8Encoding($false, $true)
        $relative = $utf8.GetString([Convert]::FromBase64String($encoded))
        if ([IO.Path]::GetExtension($relative) -ine '.mp4') {
            throw 'Solo se pueden abrir archivos MP4.'
        }

        $path = '\\WS-TEC-01\Users\Public\iVMS-4200 Site\UserData\Video'
        foreach ($part in ($relative -split '/')) {
            if ($part -match '\A\z|[\\:"<>|?*\x00-\x1f]|[. ]\z|\A(?:CON|PRN|AUX|NUL|COM[1-9\u00b9-\u00b3]|LPT[1-9\u00b9-\u00b3])(?:\.|\z)') {
                throw 'La ruta de video no es valida.'
            }
            $path = Join-Path -Path $path -ChildPath $part
            $item = Get-Item -LiteralPath $path
            if ($item.Attributes -band [IO.FileAttributes]::ReparsePoint) {
                throw 'La ruta contiene un enlace de Windows.'
            }
        }
        if ($item.PSIsContainer) { throw 'La ruta no corresponde a un video.' }

        $vlc = @($env:ProgramFiles, ${env:ProgramFiles(x86)}, "$env:LOCALAPPDATA\Programs") |
            Where-Object { $_ } |
            ForEach-Object { Join-Path $_ 'VideoLAN\VLC\vlc.exe' } |
            Where-Object { Test-Path -LiteralPath $_ -PathType Leaf } |
            Select-Object -First 1
        if (!$vlc) { throw 'No se encontro VLC. Instala VLC para Windows.' }

        Start-Process -FilePath $vlc -ArgumentList ('"{0}"' -f $item.FullName) -WindowStyle Normal
    } catch {
        Add-Type -AssemblyName System.Windows.Forms
        [void][Windows.Forms.MessageBox]::Show($_.Exception.Message, 'Abrir video en VLC')
        exit 1
    }
    exit
}

$installDir = Join-Path $env:LOCALAPPDATA 'RH\Videos'
New-Item -ItemType Directory -Path $installDir -Force | Out-Null
$launcher = Join-Path $installDir 'open-video-vlc.ps1'
if ($PSCommandPath -ine $launcher) {
    Copy-Item -LiteralPath $PSCommandPath -Destination $launcher -Force
}

$key = [Microsoft.Win32.Registry]::CurrentUser.CreateSubKey('Software\Classes\rh-vlc')
try {
    $key.SetValue('', 'URL:RH Video VLC')
    $key.SetValue('URL Protocol', '')
    $open = $key.CreateSubKey('shell\open\command')
    try {
        $powershell = Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe'
        $command = '"{0}" -NoProfile -WindowStyle Hidden -ExecutionPolicy RemoteSigned -File "{1}" -VideoUri "%1"' -f $powershell, $launcher
        $open.SetValue('', $command)
    } finally {
        $open.Dispose()
    }
} finally {
    $key.Dispose()
}
Write-Host 'Listo. Desde el portal, pulsa Abrir en VLC y acepta el aviso de Chrome.'
