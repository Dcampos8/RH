#Requires -RunAsAdministrator
$ErrorActionPreference='Stop'
$ip='192.168.10.38'
$apache='C:\xampp\apache'
$dir="$apache\conf\rh-https"
$conf="$apache\conf\httpd.conf"
$exe="$apache\bin\httpd.exe"
$ssl="$apache\bin\openssl.exe"
if (!(Get-NetIPAddress -IPAddress $ip -ErrorAction SilentlyContinue)) { throw "Ejecutar en $ip" }
if (!(Test-Path 'C:\xampp\htdocs\rh\movil_admin.php')) { throw 'No encuentro RH en XAMPP' }
New-Item -ItemType Directory -Force -Path $dir | Out-Null
if (!(Test-Path "$dir\server.key")) {
    @('[req]','distinguished_name=dn','[dn]','CN=RH') | Set-Content "$dir\request.cnf" -Encoding ASCII
    & $ssl req -x509 -newkey rsa:3072 -nodes -days 365 -config "$dir\request.cnf" -addext "basicConstraints=critical,CA:FALSE" -subj "/CN=$ip" -addext "subjectAltName=IP:$ip" -addext "extendedKeyUsage=serverAuth" -addext "keyUsage=digitalSignature,keyEncipherment" -keyout "$dir\server.key" -out "$dir\server.pem"
    if ($LASTEXITCODE) { throw 'Error creando el certificado' }
}
& $ssl x509 -in "$dir\server.pem" -outform DER -out "$dir\RH.cer"
if ($LASTEXITCODE) { throw 'Error exportando certificado' }
@'
Listen 192.168.10.38:8443 https
<VirtualHost 192.168.10.38:8443>
    ServerName 192.168.10.38
    DocumentRoot "C:/xampp/htdocs"
    SSLEngine on
    SSLProtocol -all +TLSv1.2 +TLSv1.3
    SSLCertificateFile "C:/xampp/apache/conf/rh-https/server.pem"
    SSLCertificateKeyFile "C:/xampp/apache/conf/rh-https/server.key"
    <Location "/">
        Require all denied
    </Location>
    <Location "/rh/">
        Require ip 192.168.10.0/24
    </Location>
</VirtualHost>
'@ | Set-Content "$dir\portal.conf" -Encoding ASCII
$line='Include conf/rh-https/portal.conf'
$added=!(Select-String -Path $conf -SimpleMatch $line -Quiet)
if ($added) {
    if (Get-NetTCPConnection -State Listen -LocalPort 8443 -ErrorAction SilentlyContinue) { throw '8443 ocupado' }
    $backup="$dir\httpd-$(Get-Date -Format yyyyMMddHHmmss).bak"
    Copy-Item $conf $backup
    Add-Content $conf "`r`n$line" -Encoding ASCII
}
& $exe -t -f $conf
if ($LASTEXITCODE) {
    if ($added) { Copy-Item $backup $conf -Force }
    throw 'Revisa la configuracion Apache antes de reiniciar'
}
if (!(Get-NetFirewallRule -Name RHPortal8443 -ErrorAction SilentlyContinue)) {
    New-NetFirewallRule -Name RHPortal8443 -DisplayName 'RH HTTPS LAN' -Direction Inbound -Protocol TCP -LocalAddress $ip -LocalPort 8443 -RemoteAddress '192.168.10.0/24' -Program $exe -Profile Domain,Private -Action Allow | Out-Null
}
Write-Host "Reinicia Apache desde XAMPP. Copia solamente $dir\RH.cer a tu PC."
Write-Host "SHA256:" (Get-FileHash "$dir\RH.cer").Hash

