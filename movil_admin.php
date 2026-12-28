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
function mvSiteCoordinates(array $form): array {
    $pair=$form['coordinates']??null;
    if ($pair===null) {
        $pair=($form['lat']??'').','.($form['lon']??'');
    }
    $pair=str_replace(['−'," "],['-',' '],trim((string)$pair));
    $number='([+-]?[0-9]+(?:[.][0-9]+)?)';
    mvCheck(preg_match('/^'.$number.'(?:\s*[,;]\s*|\s+)'.$number.'$/D',$pair,$parts)===1,
        'Pega la latitud y la longitud separadas por una coma. Ejemplo: 21.831475, -102.279674');
    $lat=(float)$parts[1];
    $lon=(float)$parts[2];
    mvCheck(abs($lat)<=90,'La latitud debe estar entre -90 y 90. Revisa el orden de las coordenadas.');
    mvCheck(abs($lon)<=180,'La longitud debe estar entre -180 y 180.');
    return [$lat,$lon];
}
try {
    $action=mvAction();
    $id=(int)($_POST['site']??0);
    if ($action==='site') {
        $name=trim($_POST['nombre']);
        $radius=(int)$_POST['radio'];
        mvCheck($name!=='' && $radius>=10 && $radius<=5000,'Revisa nombre y radio.');
        $values=[$name,...mvSiteCoordinates($_POST),$radius,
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
    if ($action==='bulk') {
        mvCheck($id>0 && isset($_POST['confirm']),'Selecciona una sucursal y confirma la asignación.');
        $added=mvQuery("INSERT dbo.rh_mobile(emp,site,clave)
            SELECT e.id,?,'pendiente' FROM dbo.hr_employee e
            WHERE e.emp_active=1 AND NULLIF(LTRIM(RTRIM(e.emp_code)),'') IS NOT NULL
            AND NULLIF(LTRIM(RTRIM(CONVERT(varchar(30),e.emp_pin))),'') IS NOT NULL
            AND LTRIM(RTRIM(e.emp_code))<>LTRIM(RTRIM(CONVERT(varchar(30),e.emp_pin)))
            AND NOT EXISTS(SELECT 1 FROM dbo.rh_mobile m WITH (UPDLOCK,HOLDLOCK) WHERE m.emp=e.id)",[$id]);
        $_SESSION['mvNotice']='Asignaciones nuevas: '.$added->rowCount();
    }
    if ($action==='account') {
        $employee=mvQuery('SELECT id,emp_pin,emp_code,emp_active FROM dbo.hr_employee WHERE emp_pin=?',[trim($_POST['pin'])])->fetch(PDO::FETCH_ASSOC);
        mvCheck($employee,'Empleado no encontrado.');
        $emp=$employee['id'];
        if (!$id) mvQuery('DELETE FROM dbo.rh_mobile WHERE emp=?',[$emp]);
        else {
            mvCheck($employee['emp_active'] && mvValidCode($employee['emp_pin'],$employee['emp_code']),
                'Revisa en Empleados que esté activo y tenga un código diferente del número de empleado.');
            mvQuery('MERGE dbo.rh_mobile WITH (HOLDLOCK) AS m USING (SELECT CAST(? AS int) emp) x ON m.emp=x.emp
                WHEN MATCHED THEN UPDATE SET site=?,clave=?,token=NULL,fallos=0,bloqueo=NULL
                WHEN NOT MATCHED THEN INSERT(emp,site,clave) VALUES(x.emp,?,?);',
                [$emp,$id,'pendiente',$id,'pendiente']);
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
<label>Coordenadas (latitud, longitud)
<input required type="text" name="coordinates" placeholder="21.831475, -102.279674" value="<?=isset($s['lat'])?mvHtml(sprintf('%.12F, %.12F',$s['lat'],$s['lon'])):''?>">
<small>Pega las dos coordenadas juntas, tal como aparecen en Google Maps.</small></label>
<label>Radio en metros<input required type="number" min="10" max="5000" step="1" name="radio" value="<?=mvHtml($s['radio'])?>"></label>
<?php foreach(['gps'=>'GPS + selfie','qr'=>'QR','tablet'=>'Tablet'] as $k=>$label): ?>
<label><input type="checkbox" name="<?=$k?>" <?=!empty($s[$k])?'checked':''?>> <?=$label?></label>
<?php endforeach ?>
<button>Guardar sucursal</button></form>
<?php if ($s['id']): mvForm('pair') ?>
<input type="hidden" name="site" value="<?=$s['id']?>"><button>Reemplazar estación y generar código</button></form>
<?php mvForm('unlink') ?><input type="hidden" name="site" value="<?=$s['id']?>"><button>Desvincular estación</button></form>
<?php endif ?></details><?php endforeach ?>
<h2>Acceso con el código del reloj</h2>
<p>Usa el número de empleado y el código de acceso registrado en Empleados. Se excluyen los inactivos y los códigos vacíos o iguales al número de empleado.</p>
<details><summary>Asignar empleados en bloque</summary>
<?php mvForm('bulk') ?>
<label>Sucursal<select required name="site"><option value="">Selecciona</option>
<?php foreach($sites??[] as $s): ?><option value="<?=$s['id']?>"><?=mvHtml($s['nombre'])?></option><?php endforeach ?>
</select></label>
<label><input type="checkbox" name="confirm" required> Habilitar a todos los activos sin asignación, incluidos los accesos revocados anteriormente. Conservar las asignaciones existentes.</label>
<button>Asignar a la sucursal</button></form></details>
<h2>Asignación individual</h2>
<?php mvForm('account') ?>
<label>Número de empleado<input name="pin" required></label>
<label>Sucursal<select required name="site"><option value="">Selecciona</option>
<?php foreach($sites??[] as $s): ?><option value="<?=$s['id']?>"><?=mvHtml($s['nombre'])?></option><?php endforeach ?>
<option value="0">Revocar acceso</option></select></label>
<button>Actualizar acceso y cerrar sesión móvil</button></form>
<h2>Últimas checadas</h2>
<?php foreach($recent??[] as $r): ?>
<details><summary><?=mvHtml($r['emp_pin'].' · '.MOVES[$r['movimiento']].' · '.$r['modo'].' · '.$r['punch_time'])?></summary>
<?=mvHtml($r['nombre'].' '.$r['lat'].' '.$r['lon'])?>
<?php if($r['foto']): ?><img alt="Selfie" src="data:image/jpeg;base64,<?=mvHtml($r['foto'])?>"><?php endif ?></details>
<?php endforeach ?></main></html>
