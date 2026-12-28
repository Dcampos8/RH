<?php
require_once __DIR__.'/movil_base.php';

function mvCookie($name,$value,$expires=0) {
    setcookie($name,$value,['expires'=>$expires,'secure'=>true,'httponly'=>true,'samesite'=>'Strict','path'=>rtrim(dirname($_SERVER['SCRIPT_NAME']),'/').'/']);
}
function mvLogin($site=null) {
    db()->beginTransaction();
    $row=mvQuery('SELECT m.* FROM dbo.rh_mobile m WITH (UPDLOCK) JOIN dbo.hr_employee e ON e.id=m.emp
        WHERE e.emp_pin=? AND e.emp_active=1 AND (m.bloqueo IS NULL OR m.bloqueo<SYSUTCDATETIME())',[trim($_POST['pin'])])->fetch(PDO::FETCH_ASSOC);
    $message='Acceso incorrecto o bloqueado. Después de 5 intentos espera 15 minutos.';
    mvCheck($row && (!$site || $site==$row['site']),$message);
    if (!password_verify($_POST['pass'],$row['clave'])) {
        mvQuery('UPDATE dbo.rh_mobile SET bloqueo=CASE WHEN fallos>=4 THEN DATEADD(minute,15,SYSUTCDATETIME()) END,
            fallos=(fallos+1)%5 WHERE emp=?',[$row['emp']]);
        db()->commit();
        throw new DomainException($message);
    }
    mvQuery('UPDATE dbo.rh_mobile SET fallos=0,bloqueo=NULL WHERE emp=?',[$row['emp']]);
    return $row['emp'];
}
function mvEvidence($site,$mode) {
    if ($mode==='tablet') return [null,null,null];
    if ($mode==='qr') {
        $slot=intdiv(time(),30);
        mvCheck($site['station'] && (hash_equals(mvQr($site['station'],$slot),$_POST['qr']??'') ||
            hash_equals(mvQr($site['station'],$slot-1),$_POST['qr']??'')),'QR vencido o de otra sucursal.');
        return [null,null,null];
    }
    $lat=mvNumber('lat',90);
    $lon=mvNumber('lon',180);
    $accuracy=mvNumber('accuracy',$site['radio']);
    $a=sin(deg2rad($lat-$site['lat'])/2)**2 + cos(deg2rad($lat))*cos(deg2rad($site['lat']))*sin(deg2rad($lon-$site['lon'])/2)**2;
    mvCheck($accuracy>0 && 12742000*asin(sqrt(min(1,$a)))<=$site['radio'],'Fuera del radio de la sucursal.');
    $photo=$_POST['foto']??'';
    mvCheck(strlen($photo)<500000 && ($bytes=base64_decode($photo,true)) && ($info=@getimagesizefromstring($bytes))
        && $info[2]===IMAGETYPE_JPEG && max($info[0],$info[1])<=800 && min($info[0],$info[1])>=120,'Selfie inválida.');
    return [$lat,$lon,$photo];
}
function mvPunch($emp,$site,$mode) {
    $move=filter_var($_POST['move']??'',FILTER_VALIDATE_INT);
    mvCheck($move!==false && isset(MOVES[$move]) && in_array($mode,['gps','qr','tablet'],true) && $site[$mode],'Modalidad o movimiento no disponible.');
    [$lat,$lon,$photo]=mvEvidence($site,$mode);
    $now=date('Y-m-d\TH:i:s');
    $last=mvQuery('SELECT TOP 1 id FROM dbo.att_punches WITH (UPDLOCK,HOLDLOCK)
        WHERE emp_id=? AND punch_time>=DATEADD(second,-60,CAST(? AS datetime2)) AND punch_time<=CAST(? AS datetime2)',[$emp,$now,$now])->fetchColumn();
    mvCheck($last===false,'Ya existe una checada en el último minuto.');
    $identity=mvQuery("SELECT COLUMNPROPERTY(OBJECT_ID('dbo.att_punches'),'id','IsIdentity')")->fetchColumn();
    $fields='emp_id,punch_time,punch_type,workstate';
    $params=[$emp,$now,(string)$move,'0'];
    if (!$identity) {
        $fields='id,'.$fields;
        array_unshift($params,mvQuery('SELECT ISNULL(MAX(id),0)+1 FROM dbo.att_punches WITH (TABLOCKX,HOLDLOCK)')->fetchColumn());
    }
    $marks=implode(',',array_fill(0,count($params),'?'));
    $id=mvQuery("INSERT dbo.att_punches ($fields) OUTPUT INSERTED.id VALUES ($marks)",$params)->fetchColumn();
    mvQuery('INSERT dbo.rh_evidence(punch,site,modo,movimiento,lat,lon,foto) VALUES(?,?,?,?,?,?,?)',
        [$id,$site['id'],$mode,$move,$lat,$lon,$photo]);
    db()->commit();
    return MOVES[$move].' registrada · '.substr($now,11);
}

$kiosk=isset($_GET['station']) || isset($_COOKIE['rh_station']);
$station=$user=null;
$token=hash('sha256',$_COOKIE['rh_mobile']??'');
try {
    $action=mvAction();
    if ($action) $pdoMobile=db();
    if ($kiosk) {
        if ($action==='pair') {
            mvCheck(empty($_SESSION['app_user_id']),'Cierra la sesión del portal RH antes de vincular una tablet compartida.');
            $key=bin2hex(random_bytes(32));
            $stmt=mvQuery('UPDATE dbo.rh_site SET pairing=NULL,station=? OUTPUT inserted.id WHERE pairing=? AND pair_until>SYSUTCDATETIME()',
                [hash('sha256',$key),hash('sha256',trim($_POST['code']))]);
            mvCheck($stmt->fetchColumn(),'Código incorrecto o vencido.');
            mvCookie('rh_station',$key,time()+86400*180);
            mvCookie('rh_mobile','',1);
        } elseif(isset($_COOKIE['rh_station'])) {
            $station=mvQuery('SELECT * FROM dbo.rh_site WHERE station=?',[hash('sha256',$_COOKIE['rh_station'])])->fetch(PDO::FETCH_ASSOC);
            if (!$station) mvCookie('rh_station','',1);
            if (isset($_GET['qr'])) {
                header('Content-Type: application/json');
                exit(json_encode($station && $station['qr'] ? mvQr($station['station'],intdiv(time(),30)) : null));
            }
            if ($action==='punch') {
                mvCheck($station && $station['tablet'],'Estación desactivada.');
                $emp=mvLogin($station['id']);
                $_SESSION['mvResult']=mvPunch($emp,$station,'tablet');
            }
        }
    } elseif ($action==='login') {
        $emp=mvLogin();
        $key=bin2hex(random_bytes(32));
        $remember=isset($_POST['remember']);
        mvQuery('UPDATE dbo.rh_mobile SET token=?,vence=DATEADD(hour,?,SYSUTCDATETIME()) WHERE emp=?',
            [hash('sha256',$key),$remember?720:12,$emp]);
        db()->commit();
        mvCookie('rh_mobile',$key,$remember?time()+2592000:0);
    } elseif ($action==='logout') {
        mvQuery('UPDATE dbo.rh_mobile SET token=NULL WHERE token=?',[$token]);
        mvCookie('rh_mobile','',1);
    } elseif (isset($_COOKIE['rh_mobile'])) {
        if ($action==='punch') db()->beginTransaction();
        $user=mvQuery('SELECT s.*,m.emp,e.emp_firstname FROM dbo.rh_mobile m WITH (UPDLOCK)
            JOIN dbo.rh_site s ON m.site=s.id JOIN dbo.hr_employee e ON e.id=m.emp
            WHERE m.token=? AND m.vence>SYSUTCDATETIME() AND e.emp_active=1',[$token])->fetch(PDO::FETCH_ASSOC);
        if ($action==='punch') {
            mvCheck($user,'Vuelve a iniciar sesión.');
            $mode=$_POST['mode']??'';
            mvCheck(in_array($mode,['gps','qr'],true),'Usa una modalidad móvil.');
            $_SESSION['mvResult']=mvPunch($user['emp'],$user,$mode);
        }
        if ($user) $history=mvQuery('SELECT TOP 12 p.punch_time,r.movimiento,r.modo FROM dbo.att_punches p
            LEFT JOIN dbo.rh_evidence r ON p.id=r.punch WHERE p.emp_id=? ORDER BY p.punch_time DESC',[$user['emp']])->fetchAll(PDO::FETCH_ASSOC);
    }
    if ($action) { header('Location: movil.php'.($kiosk?'?station=1':''),true,303); exit; }
} catch(Throwable $e) {
    if (isset($pdoMobile) && $pdoMobile->inTransaction()) $pdoMobile->rollBack();
    $error=$e instanceof DomainException?$e->getMessage():'Servicio no disponible. Consulta con RH antes de repetir la checada.';
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        $_SESSION['mvResult']=$error;
        header('Location: movil.php'.($kiosk?'?station=1':''),true,303);
        exit;
    }
}
mvHeader($kiosk?'Estación de asistencia':'Mi checador');
?>
<p role="status"><?=mvHtml($error??$_SESSION['mvResult']??'')?></p>
<?php unset($_SESSION['mvResult']);
if ($kiosk && !$station): mvForm('pair'); ?>
<label>Código de estación de RH<input name="code" required></label><button>Vincular tablet</button></form>
<a href="movil.php">Acceso personal</a>
<?php elseif (!$kiosk && !$user): ?>
<form method="post" autocomplete="on"><input type="hidden" name="csrf" value="<?=csrf_token()?>"><input type="hidden" name="action" value="login">
<label>PIN de empleado<input name="pin" autocomplete="username" required></label>
<label>Contraseña<input type="password" name="pass" autocomplete="current-password" required></label>
<label><input type="checkbox" name="remember"> Recordarme 30 días en este celular</label>
<button>Iniciar sesión</button></form>
<p>Para guardar tu contraseña, acepta la opción de tu navegador. Si la olvidaste, solicita una nueva a RH.</p>
<a href="?station=1">Configurar estación</a>
<?php else: $site=$station?:$user; ?>
<h2><?=mvHtml(($user?$user['emp_firstname'].' · ':'').$site['nombre'])?></h2>
<?php if ($station && $station['qr']): ?>
<div id="qr" data-value="<?=mvQr($site['station'],intdiv(time(),30))?>"></div>
<p>Escanea desde Mi checador. El código cambia cada 30 segundos.</p>
<script src="assets/qrcode.js"></script>
<?php endif;
if ($station?$station['tablet']:($user['gps']||$user['qr'])): mvForm('punch');
if ($station): ?>
<label>PIN de empleado<input name="pin" required autocomplete="off"></label>
<label>Contraseña<input name="pass" type="password" required autocomplete="new-password"></label>
<?php else: ?>
<label>Verificación<select name="mode">
<?php if ($user['gps']): ?><option value="gps">GPS + selfie</option><?php endif ?>
<?php if ($user['qr']): ?><option value="qr">Escanear QR</option><?php endif ?>
</select></label>
<p>En GPS se guardarán tu foto y ubicación al confirmar.</p>
<video hidden muted playsinline autoplay></video><script src="assets/dist/jsQR.js"></script>
<?php endif ?>
<label>Movimiento<select name="move"><?php foreach(MOVES as $k=>$v): ?><option value="<?=$k?>"><?=$v?></option><?php endforeach ?></select></label>
<button>Registrar checada</button></form>
<?php endif; if ($user): ?>
<h2>Mis últimas checadas</h2>
<?php foreach($history??[] as $h): ?><p><?=mvHtml(substr($h['punch_time'],0,16).' · '.(MOVES[$h['movimiento']]??'Reloj').' '.($h['modo']??''))?></p><?php endforeach ?>
<?php mvForm('logout') ?><button>Cerrar sesión</button></form>
<?php endif; endif ?>
<script src="assets/movil.js"></script></main></html>
