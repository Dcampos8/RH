<?php
if (!defined('RH_CLOUD')) require_once __DIR__.'/auth.php';
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
if (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS']==='off') {
    if (!portal_is_local_request()) exit('Abre el checador mediante HTTPS.');
}
function mvQuery($sql, $params=[]) {
    $stmt=db()->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}
function mvCheck($ok,$message) {
    if (!$ok) throw new DomainException($message);
}
function mvValidCode($pin,$code) {
    $pin=trim((string)$pin);
    $code=trim((string)$code);
    return $pin!=='' && $code!=='' && $pin!==$code;
}
function mvCodeMatches($row,$input) {
    if (!is_string($input) || $input==='') return false;
    if (defined('RH_CLOUD')) {
        $message='rh-mobile:v1:'.$row['emp'].':'.$input;
        return hash_equals($row['clave'],'ec1:'.hash_hmac('sha256',$message,cloudConfig()['secret']));
    }
    return mvValidCode($row['emp_pin'],$row['emp_code']) && hash_equals(trim((string)$row['emp_code']),$input);
}
function mvSessionProof($key,$code) {
    return 'session:'.hash_hmac('sha256',trim((string)$code),$key);
}
function mvFullName(array $person): string {
    return trim(trim((string)$person['emp_firstname']).' '.trim((string)($person['emp_lastname']??'')));
}
function mvHtml($text) {
    return htmlspecialchars((string)$text, ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8');
}
function mvNumber($key,$limit) {
    $n=filter_var($_POST[$key]??null,FILTER_VALIDATE_FLOAT);
    mvCheck($n!==false && is_finite($n) && abs($n)<=$limit,'Coordenadas inválidas.');
    return $n;
}
function mvQr($station,$slot) {
    return hash_hmac('sha256',(string)$slot,$station);
}
function mvHeader($title) {
    ?><!doctype html><html lang="es"><meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#15263d">
    <link rel="stylesheet" href="assets/movil.css?v=6">
    <link rel="manifest" href="movil.webmanifest">
    <link rel="apple-touch-icon" href="assets/movil192.png">
    <title><?=mvHtml($title)?></title><main><small>RH · ASISTENCIA</small><h1><?=mvHtml($title)?></h1>
    <?php
}
function mvForm($action) {
    ?><form method="post" autocomplete="off"><input type="hidden" name="csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="<?=$action?>"><?php
}
function mvAction() {
    if ($_SERVER['REQUEST_METHOD']!=='POST') return '';
    mvCheck(hash_equals(csrf_token(),(string)($_POST['csrf']??'')),'Sesión vencida. Recarga la página.');
    return $_POST['action']??'';
}
const MOVES=[0=>'Entrada',2=>'Salida a comer',3=>'Regreso de comida',1=>'Salida'];

function mvCookie($name,$value,$expires=0) {
    setcookie($name,$value,['expires'=>$expires,'secure'=>true,'httponly'=>true,'samesite'=>'Strict','path'=>rtrim(dirname($_SERVER['SCRIPT_NAME']),'/').'/']);
}
function mvEvidence($site,$mode) {
    mvCheck(in_array($mode,['gps','qr'],true),'Usa el celular para registrar la checada.');
    if ($mode==='qr') {
        $slot=intdiv(time(),30);
        mvCheck($site['station'] && (hash_equals(mvQr($site['station'],$slot),$_POST['qr']??'') ||
            hash_equals(mvQr($site['station'],$slot-1),$_POST['qr']??'')),'QR vencido o de otra sucursal.');
    }
    $lat=mvNumber('lat',90);
    $lon=mvNumber('lon',180);
    $accuracy=mvNumber('accuracy',PHP_FLOAT_MAX);
    mvCheck($accuracy>0,'Se requiere ubicación. Activa el GPS e intenta de nuevo.');
    $a=sin(deg2rad($lat-$site['lat'])/2)**2 + cos(deg2rad($lat))*cos(deg2rad($site['lat']))*sin(deg2rad($lon-$site['lon'])/2)**2;
    $distance=12742000*asin(sqrt(max(0,min(1,$a))));
    if ($mode==='qr') return [$lat,$lon,null,$distance,$accuracy];
    $photo=$_POST['foto']??'';
    mvCheck(strlen($photo)<500000 && ($bytes=base64_decode($photo,true)) && ($info=@getimagesizefromstring($bytes))
        && $info[2]===IMAGETYPE_JPEG && max($info[0],$info[1])<=800 && min($info[0],$info[1])>=120,'Selfie inválida.');
    return [$lat,$lon,$photo,$distance,$accuracy];
}
