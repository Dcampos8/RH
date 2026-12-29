param([string]$Destination="$PSScriptRoot/../Checador-Hosting.zip")
$ErrorActionPreference='Stop'
$root=Split-Path $PSScriptRoot
$folder=Join-Path $env:TEMP ('rh-host-'+[guid]::NewGuid())
New-Item -ItemType Directory "$folder/public_html/assets/dist" -Force | Out-Null
foreach($item in 'cloud.php','bridge.php','movil.php'){ Copy-Item "$root/hosting/$item" "$folder/public_html/" }
Copy-Item "$root/hosting/config.example.php" "$folder/rh-cloud.example.php"
Copy-Item "$root/sql/hosting.sql" "$folder/hosting.sql"
Add-Content "$folder/hosting.sql" -Value (Get-Content "$root/sql/hosting_requests.sql" -Raw)
Copy-Item "$root/hosting/INSTRUCCIONES.md" "$folder/"
Copy-Item "$root/movil.php" "$folder/public_html/controller.php"
Copy-Item "$root/movil_panel.php" "$folder/public_html/"
Copy-Item "$root/assets/panel.css" "$folder/public_html/assets/"
Copy-Item "$root/assets/estacion.*" "$folder/public_html/assets/"
foreach($item in 'movil_base.php','movil_view.php','movil.webmanifest','assets/movil.js','assets/movil.css','assets/movil192.png','assets/movil512.png','assets/qrcode.js','assets/jsQR-LICENSE.txt','assets/dist/jsQR.js'){
    Copy-Item "$root/$item" "$folder/public_html/$item"
}
Compress-Archive -Path "$folder/*" -DestinationPath $Destination -Force
