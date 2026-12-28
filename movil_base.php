<?php
require_once __DIR__.'/auth.php';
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
    <meta name="theme-color" content="#074d50">
    <link rel="stylesheet" href="assets/movil.css">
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
