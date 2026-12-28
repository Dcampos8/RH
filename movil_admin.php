<?php
require_once __DIR__.'/auth.php';
if ((empty($_SERVER['HTTPS']) || $_SERVER['HTTPS']==='off') && !portal_is_local_request()) {
    if ($_SERVER['REQUEST_METHOD']==='GET' && !empty($_SERVER['SERVER_ADDR'])
        && $_SERVER['SERVER_ADDR']===($_SERVER['REMOTE_ADDR']??'')
        && !isset($_SERVER['HTTP_FORWARDED']) && !isset($_SERVER['HTTP_X_FORWARDED_FOR'])
        && !isset($_SERVER['HTTP_X_REAL_IP'])) {
        $port=(int)($_SERVER['SERVER_PORT']??80);
        header('Location: http://localhost'.($port===80?'':':'.$port).$_SERVER['SCRIPT_NAME'],true,302);
        exit;
    }
    http_response_code(403);
    exit('Para administrar el checador desde otro equipo usa HTTPS. En el servidor de XAMPP abre RH desde localhost.');
}
require_once __DIR__.'/movil_base.php';
require_admin();
try {
    $action=mvAction();
    $id=(int)($_POST['site']??0);
    if ($action==='site') {
        $name=trim($_POST['nombre']);
        $radius=(int)$_POST['radio'];
        mvCheck($name!=='' && $radius>=10 && $radius<=5000,'Revisa nombre y radio.');
        $values=[$name,mvNumber('lat',90),mvNumber('lon',180),$radius,
            (int)isset($_POST['gps']),(int)isset($_POST['qr']),(int)isset($_POST['tablet'])];
        if ($id) mvQuery('UPDATE dbo.rh_site SET nombre=?,lat=?,lon=?,radio=?,gps=?,qr=?,tablet=? WHERE id=?',[...$values,$id]);
        else mvQuery('INSERT dbo.rh_site(nombre,lat,lon,radio,gps,qr,tablet) VALUES(?,?,?,?,?,?,?)',$values);
    }
    if ($action==='pair' || $action==='unlink') {
        $code=$action==='pair'?bin2hex(random_bytes(6)):null;
        mvQuery('UPDATE dbo.rh_site SET station=NULL,pairing=?,pair_until=DATEADD(minute,10,SYSUTCDATETIME()) WHERE id=?',
            [$code?hash('sha256',$code):null,$id]);
        if ($code) $_SESSION['mvNotice']="Código de estación (10 minutos) · $code";
    }
    if ($action==='account') {
        $emp=mvQuery('SELECT id FROM dbo.hr_employee WHERE emp_pin=? AND emp_active=1',[trim($_POST['pin'])])->fetchColumn();
        mvCheck($emp,'PIN de empleado activo no encontrado.');
        if (!$id) mvQuery('DELETE FROM dbo.rh_mobile WHERE emp=?',[$emp]);
        else {
            $pass=$_POST['pass'];
            mvCheck(strlen($pass)>=10 && strlen($pass)<=72,'Usa de 10 a 72 bytes para la contraseña.');
            mvQuery('MERGE dbo.rh_mobile WITH (HOLDLOCK) AS m USING (SELECT CAST(? AS int) emp) x ON m.emp=x.emp
                WHEN MATCHED THEN UPDATE SET site=?,clave=?,token=NULL,fallos=0,bloqueo=NULL
                WHEN NOT MATCHED THEN INSERT(emp,site,clave) VALUES(x.emp,?,?);',
                [$emp,$id,$hash=password_hash($pass,PASSWORD_DEFAULT),$id,$hash]);
        }
    }
    if ($action) {
        $_SESSION['mvNotice']??='Cambios guardados.';
        header('Location: movil_admin.php',true,303); exit;
    }
    $sites=mvQuery('SELECT * FROM dbo.rh_site ORDER BY nombre')->fetchAll(PDO::FETCH_ASSOC);
    if (mvQuery("SELECT OBJECT_ID('dbo.rh_cloud_status')")->fetchColumn()) {
        $bridge=mvQuery('SELECT *,DATEDIFF(minute,checked_at,SYSUTCDATETIME()) AS age FROM dbo.rh_cloud_status WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    }
    $recent=mvQuery('SELECT TOP 30 r.*,s.nombre,e.emp_pin,p.punch_time FROM dbo.rh_evidence r JOIN dbo.att_punches p ON p.id=r.punch JOIN dbo.hr_employee e ON e.id=p.emp_id JOIN dbo.rh_site s ON s.id=r.site ORDER BY p.punch_time DESC')->fetchAll(PDO::FETCH_ASSOC);
} catch(Throwable $e) {
    $error=$e instanceof DomainException?$e->getMessage():'No se pudo completar la operación. Verifica sql/movil.sql y nombres de sucursal únicos.';
}
mvHeader('Checador móvil');
?><a href="inicio.php">← Inicio</a> · <a href="movil.php">App</a> · <a href="movil.php?station=1">Estación</a>
<p role="status"><?=mvHtml($error??$_SESSION['mvNotice']??'')?></p>
<?php if (!empty($bridge)): ?>
<p>Puente de internet · Última consulta hace <?=(int)$bridge['age']?> min · Pendientes <?=(int)$bridge['pending']?> · Con error en la última consulta <?=(int)$bridge['rejected']?></p>
<?php endif ?>
<?php unset($_SESSION['mvNotice']);
foreach ([...($sites??[]),['id'=>0,'nombre'=>'','radio'=>100]] as $s): ?>
<details><summary><?=mvHtml($s['nombre']?:'+ Nueva sucursal')?></summary>
<?php mvForm('site') ?>
<input type="hidden" name="site" value="<?=$s['id']?>">
<label>Nombre<input name="nombre" maxlength="80" required value="<?=mvHtml($s['nombre'])?>"></label>
<?php foreach(['lat'=>'Latitud','lon'=>'Longitud','radio'=>'Radio en metros'] as $k=>$label): ?>
<label><?=$label?><input required type="number" step="<?=$k==='radio'?'1':'any'?>" name="<?=$k?>" value="<?=mvHtml($s[$k]??'')?>"></label>
<?php endforeach; foreach(['gps'=>'GPS + selfie','qr'=>'QR','tablet'=>'Tablet'] as $k=>$label): ?>
<label><input type="checkbox" name="<?=$k?>" <?=!empty($s[$k])?'checked':''?>> <?=$label?></label>
<?php endforeach ?>
<button>Guardar sucursal</button></form>
<?php if ($s['id']): mvForm('pair') ?>
<input type="hidden" name="site" value="<?=$s['id']?>"><button>Reemplazar estación y generar código</button></form>
<?php mvForm('unlink') ?><input type="hidden" name="site" value="<?=$s['id']?>"><button>Desvincular estación</button></form>
<?php endif ?></details><?php endforeach ?>
<h2>Acceso de empleado</h2>
<?php mvForm('account') ?>
<label>PIN del reloj<input name="pin" required></label>
<label>Sucursal<select required name="site"><option value="">Selecciona</option>
<?php foreach($sites??[] as $s): ?><option value="<?=$s['id']?>"><?=mvHtml($s['nombre'])?></option><?php endforeach ?>
<option value="0">Revocar acceso</option></select></label>
<label>Nueva contraseña (mínimo 10 caracteres, omitir al revocar)<input type="password" name="pass" autocomplete="new-password"></label>
<button>Actualizar acceso y cerrar sesión móvil</button></form>
<h2>Últimas checadas</h2>
<?php foreach($recent??[] as $r): ?>
<details><summary><?=mvHtml($r['emp_pin'].' · '.MOVES[$r['movimiento']].' · '.$r['modo'].' · '.$r['punch_time'])?></summary>
<?=mvHtml($r['nombre'].' '.$r['lat'].' '.$r['lon'])?>
<?php if($r['foto']): ?><img alt="Selfie" src="data:image/jpeg;base64,<?=mvHtml($r['foto'])?>"><?php endif ?></details>
<?php endforeach ?></main></html>
