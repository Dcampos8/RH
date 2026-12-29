<?php
require_once __DIR__.'/movil_base.php';

function mvLogin($site=null) {
    mvCheck(is_string($_POST['pin']??null) && preg_match('/^[0-9]{1,30}$/D',trim($_POST['pin'])),'Número de empleado inválido.');
    db()->beginTransaction();
    $row=mvQuery(defined('RH_CLOUD')?'SELECT employee_id AS emp,site,pin AS clave FROM accounts WHERE emp=? AND active=1 AND (bloqueo IS NULL OR bloqueo<UTC_TIMESTAMP()) FOR UPDATE':
        'SELECT m.*,e.emp_pin,e.emp_code FROM dbo.rh_mobile m WITH (UPDLOCK) JOIN dbo.hr_employee e ON e.id=m.emp
        WHERE e.emp_pin=? AND e.emp_active=1 AND (m.bloqueo IS NULL OR m.bloqueo<SYSUTCDATETIME())',[trim($_POST['pin'])])->fetch(PDO::FETCH_ASSOC);
    $message='Acceso incorrecto o bloqueado. Después de 5 intentos espera 15 minutos.';
    mvCheck($row && (!$site || $site==$row['site']),$message);
    if (!mvCodeMatches($row,$_POST['pass']??null)) {
        mvQuery(defined('RH_CLOUD')?'UPDATE accounts SET bloqueo=IF(fallos>=4,UTC_TIMESTAMP()+INTERVAL 15 MINUTE,NULL),fallos=MOD(fallos+1,5) WHERE employee_id=?':
            'UPDATE dbo.rh_mobile SET bloqueo=CASE WHEN fallos>=4 THEN DATEADD(minute,15,SYSUTCDATETIME()) END,
            fallos=(fallos+1)%5 WHERE emp=?',[$row['emp']]);
        db()->commit();
        throw new DomainException($message);
    }
    mvQuery(defined('RH_CLOUD')?'UPDATE accounts SET fallos=0,bloqueo=NULL WHERE employee_id=?':'UPDATE dbo.rh_mobile SET fallos=0,bloqueo=NULL WHERE emp=?',[$row['emp']]);
    return $row['emp'];
}
function mvPunch($emp,$site,$mode) {
    $move=filter_var($_POST['move']??'',FILTER_VALIDATE_INT);
    mvCheck($move!==false && isset(MOVES[$move]) && in_array($mode,['gps','qr','tablet'],true) && $site[$mode],'Modalidad o movimiento no disponible.');
    [$lat,$lon,$photo,$distance,$accuracy]=mvEvidence($site,$mode);
    if (defined('RH_CLOUD')) return cloudPunch($emp,$site,$mode,$move,$lat,$lon,$photo,$distance,$accuracy);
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
    $result=mvQuery("DECLARE @ids TABLE (id bigint);
        INSERT dbo.att_punches ($fields) OUTPUT INSERTED.id INTO @ids VALUES ($marks);
        SELECT id FROM @ids",$params);
    while (!$result->columnCount() && $result->nextRowset()) {}
    $id=$result->fetchColumn();
    $result->closeCursor();
    mvCheck($id!==false,'No se obtuvo el folio de la checada.');
    mvQuery('INSERT dbo.rh_evidence(punch,site,modo,movimiento,lat,lon,foto,distance_m,radius_m,accuracy_m) VALUES(?,?,?,?,?,?,?,?,?,?)',
        [$id,$site['id'],$mode,$move,$lat,$lon,$photo,$distance,$site['radio'],$accuracy]);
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
            $stmt=mvQuery(defined('RH_CLOUD')?'UPDATE sites SET pairing=NULL,station=? WHERE pairing=? AND pair_until>UTC_TIMESTAMP()':
                'UPDATE dbo.rh_site SET pairing=NULL,station=? OUTPUT inserted.id WHERE pairing=? AND pair_until>SYSUTCDATETIME()',
                [hash('sha256',$key),hash('sha256',trim($_POST['code']))]);
            mvCheck(defined('RH_CLOUD')?$stmt->rowCount()===1:$stmt->fetchColumn(),'Código incorrecto o vencido.');
            mvCookie('rh_station',$key,time()+86400*180);
            mvCookie('rh_mobile','',1);
        } elseif(isset($_COOKIE['rh_station'])) {
            $station=mvQuery(defined('RH_CLOUD')?'SELECT * FROM sites WHERE station=?':'SELECT * FROM dbo.rh_site WHERE station=?',[hash('sha256',$_COOKIE['rh_station'])])->fetch(PDO::FETCH_ASSOC);
            if (!$station) mvCookie('rh_station','',1);
            if (isset($_GET['qr'])) {
                header('Content-Type: application/json');
                if ($_GET['qr']==='live') {
                    if (!$station || !$station['qr']) exit('null');
                    $now=time();
                    $recent=mvQuery(defined('RH_CLOUD')?
                        "SELECT p.uuid AS event_id,a.emp_firstname,a.emp_lastname,p.punch_time
                         FROM marks p JOIN accounts a ON a.employee_id=p.emp AND a.emp=p.pin AND a.site=p.site
                         WHERE p.site=? AND p.modo='qr' AND p.punch_time BETWEEN ? AND ? ORDER BY p.punch_time,p.uuid":
                        "SELECT p.id AS event_id,e.emp_firstname,e.emp_lastname,CONVERT(varchar(19),p.punch_time,120) AS punch_time
                         FROM dbo.att_punches p JOIN dbo.rh_evidence r ON r.punch=p.id
                         JOIN dbo.hr_employee e ON e.id=p.emp_id
                         WHERE r.site=? AND r.modo='qr' AND p.punch_time BETWEEN ? AND ? ORDER BY p.punch_time,p.id",
                         [$station['id'],date('Y-m-d H:i:s',$now-6),date('Y-m-d H:i:s',$now)])->fetchAll(PDO::FETCH_ASSOC);
                    $events=[];
                    foreach ($recent as $r) {
                        $events[]=['id'=>hash('sha256',$station['station'].'|'.$r['event_id']),
                            'name'=>mvFullName($r),'at'=>strtotime($r['punch_time'])];
                    }
                    exit(json_encode(['qr'=>mvQr($station['station'],intdiv($now,30)),'now'=>$now,'events'=>$events]));
                }
                exit(json_encode($station && $station['qr'] ? mvQr($station['station'],intdiv(time(),30)) : null));
            }
            if ($action==='punch') {
                throw new DomainException('Escanea el QR desde tu celular para registrar tu checada.');
            }
        }
    } elseif ($action==='login') {
        $emp=mvLogin();
        $key=bin2hex(random_bytes(32));
        $remember=isset($_POST['remember']);
        $params=[hash('sha256',$key),$remember?720:12,$emp];
        if (defined('RH_CLOUD')) {
            mvQuery('UPDATE accounts SET token=?,vence=UTC_TIMESTAMP()+INTERVAL ? HOUR WHERE employee_id=?',$params);
        } else {
            mvQuery('UPDATE dbo.rh_mobile SET clave=?,token=?,vence=DATEADD(hour,?,SYSUTCDATETIME()) WHERE emp=?',
                [mvSessionProof($key,$_POST['pass']),...$params]);
        }
        db()->commit();
        mvCookie('rh_mobile',$key,$remember?time()+2592000:0);
    } elseif ($action==='logout') {
        mvQuery(defined('RH_CLOUD')?'UPDATE accounts SET token=NULL WHERE token=?':'UPDATE dbo.rh_mobile SET token=NULL WHERE token=?',[$token]);
        mvCookie('rh_mobile','',1);
    } elseif (isset($_COOKIE['rh_mobile'])) {
        if (in_array($action,['punch','request'],true)) db()->beginTransaction();
        $user=mvQuery(defined('RH_CLOUD')?'SELECT s.*,m.employee_id AS emp,m.emp AS emp_pin,m.emp_firstname,m.emp_lastname FROM accounts m JOIN sites s ON s.id=m.site
            WHERE m.token=? AND m.vence>UTC_TIMESTAMP() AND m.active=1 AND LEFT(m.pin,4)=\'ec1:\' FOR UPDATE':
            'SELECT s.*,m.emp,e.emp_firstname,e.emp_lastname,e.emp_pin,e.emp_code,m.clave FROM dbo.rh_mobile m WITH (UPDLOCK)
            JOIN dbo.rh_site s ON m.site=s.id JOIN dbo.hr_employee e ON e.id=m.emp
            WHERE m.token=? AND m.vence>SYSUTCDATETIME() AND e.emp_active=1',[$token])->fetch(PDO::FETCH_ASSOC);
        if ($user && !defined('RH_CLOUD')) {
            if (!mvValidCode($user['emp_pin'],$user['emp_code']) ||
                !hash_equals($user['clave'],mvSessionProof($_COOKIE['rh_mobile'],$user['emp_code']))) $user=null;
            else unset($user['emp_code'],$user['clave']);
        }
        if ($action==='punch') {
            mvCheck($user,'Vuelve a iniciar sesión.');
            $mode=$_POST['mode']??'';
            mvCheck(in_array($mode,['gps','qr'],true),'Usa una modalidad móvil.');
            $_SESSION['mvResult']=mvPunch($user['emp'],$user,$mode);
        }
        if ($action==='request') {
            mvCheck($user,'Vuelve a iniciar sesión.');
            $day=(string)($_POST['day']??'');
            $reason=trim((string)($_POST['reason']??''));
            $date=DateTimeImmutable::createFromFormat('!Y-m-d',$day);
            mvCheck($date && $date->format('Y-m-d')===$day && $day<=date('Y-m-d') && $day>=date('Y-m-d',strtotime('-29 days')),'Selecciona una fecha de los últimos 30 días.');
            mvCheck($reason!=='' && mb_strlen($reason)<=500,'Escribe un motivo de hasta 500 caracteres.');
            $uid=bin2hex(random_bytes(16));
            if (defined('RH_CLOUD')) {
                mvQuery('INSERT INTO mobile_requests(uuid,emp,employee_number,work_day,reason,created_utc) VALUES(?,?,?,?,?,UTC_TIMESTAMP())',
                    [$uid,$user['emp'],$user['emp_pin'],$day,$reason]);
            } else {
                mvQuery('INSERT dbo.rh_mobile_request(uuid,emp,work_day,reason) VALUES(?,?,?,?)',[$uid,$user['emp'],$day,$reason]);
            }
            db()->commit();
            $_SESSION['mvResult']='Solicitud registrada · '.substr($uid,0,10);
        }
        if ($user && !$action) {
            $since=date('Y-m-d',strtotime('-29 days'));
            $history=mvQuery(defined('RH_CLOUD')?'SELECT uuid,punch_time,movimiento,modo FROM marks WHERE emp=? AND pin=? AND punch_time>=? ORDER BY punch_time DESC':
                'SELECT p.id AS folio,p.punch_time,r.movimiento,r.modo FROM dbo.att_punches p
                LEFT JOIN dbo.rh_evidence r ON p.id=r.punch WHERE p.emp_id=? AND p.punch_time>=? ORDER BY p.punch_time DESC',
                defined('RH_CLOUD')?[$user['emp'],$user['emp_pin'],$since]:[$user['emp'],$since])->fetchAll(PDO::FETCH_ASSOC);
            try {
                if (defined('RH_CLOUD')) {
                    $saved=mvQuery('SELECT entries FROM mobile_history WHERE emp=? AND employee_number=?',[$user['emp'],$user['emp_pin']])->fetchColumn();
                    $merged=[];
                    foreach (array_merge($history,json_decode($saved?:'[]',true,32,JSON_THROW_ON_ERROR)) as $item) {
                        if ($item['punch_time'] >= $since) $merged[$item['uuid']??('local'.$item['folio'])]=$item;
                    }
                    $history=array_values($merged);
                    usort($history,fn($a,$b)=>strcmp($b['punch_time'],$a['punch_time']));
                }
                $requests=mvQuery(defined('RH_CLOUD')?'SELECT uuid,work_day,reason,answer,received FROM mobile_requests WHERE emp=? AND employee_number=? ORDER BY created_utc DESC':
                    'SELECT uuid,work_day,reason,answer,1 AS received FROM dbo.rh_mobile_request WHERE emp=? ORDER BY created_utc DESC',
                    defined('RH_CLOUD')?[$user['emp'],$user['emp_pin']]:[$user['emp']])->fetchAll(PDO::FETCH_ASSOC);
            } catch (Throwable $unavailable) { error_log('Solicitudes móviles: '.$unavailable->getCode()); }
        }
    }
    if ($action) { header('Location: movil.php'.($kiosk?'?station=1':($action==='request'?'?vista=aclaraciones':'')),true,303); exit; }
} catch(Throwable $e) {
    if (isset($pdoMobile) && $pdoMobile->inTransaction()) $pdoMobile->rollBack();
    $error=$e instanceof DomainException?$e->getMessage():'Servicio no disponible. Consulta con RH antes de repetir la checada.';
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        $_SESSION['mvResult']=$error;
        header('Location: movil.php'.($kiosk?'?station=1':(($action??'')==='request'?'?vista=aclaraciones':'')),true,303);
        exit;
    }
}
require __DIR__.'/movil_view.php';
