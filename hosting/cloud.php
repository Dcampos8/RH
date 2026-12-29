<?php
declare(strict_types=1);
const RH_CLOUD=true;
ini_set('display_errors','0');
date_default_timezone_set('America/Mexico_City');
function portal_is_local_request(){return false;}
function csrf_token(){
    return $_SESSION['csrf']??=bin2hex(random_bytes(32));
}
function cloudConfig(){
    static $config;
    if (!$config) {
        $parent=dirname(__DIR__);
        $private=basename($parent)==='public_html' ? dirname($parent) : $parent;
        $config=require $private.'/rh-cloud.php';
        if (strlen($config['secret']??'')<32) throw new RuntimeException('Configuración incompleta');
    }
    return $config;
}
function db(){
    static $pdo;
    $c=cloudConfig();
    return $pdo??=new PDO($c['dsn'],$c['user'],$c['password'],[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,
        PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
}
require_once __DIR__.'/movil_base.php';
function cloudPunch($emp,$site,$mode,$move,$lat,$lon,$photo,$distance,$accuracy) {
    $pin=mvQuery('SELECT emp FROM accounts WHERE employee_id=? AND site=? AND active=1 FOR UPDATE',[$emp,$site['id']])->fetchColumn();
    mvCheck($pin!==false,'Acceso revocado.');
    $now=date('Y-m-d H:i:s');
    $last=mvQuery('SELECT uuid FROM marks WHERE emp=? AND punch_time>=DATE_SUB(?,INTERVAL 60 SECOND) LIMIT 1 FOR UPDATE',[$emp,$now])->fetchColumn();
    mvCheck(!$last,'Ya existe una checada en el último minuto.');
    mvQuery('INSERT INTO marks(uuid,emp,pin,site,punch_time,movimiento,modo,lat,lon,foto,distance_m,radius_m,accuracy_m) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)',
        [bin2hex(random_bytes(16)),$emp,$pin,$site['id'],$now,$move,$mode,$lat,$lon,$photo,$distance,$site['radio'],$accuracy]);
    db()->commit();
    return MOVES[$move].' registrada · '.$now;
}
function cloudSync($data) {
    $pdo=db();
    $pdo->beginTransaction();
    $old=mvQuery('SELECT digest FROM bridge_state WHERE id=1 FOR UPDATE')->fetchColumn();
    $digest=hash('sha256',json_encode($data,JSON_THROW_ON_ERROR));
    if ($old!==$digest) {
        mvCheck(is_array($data['sites']??null) && is_array($data['accounts']??null),'Catálogo incompleto');
        $pdo->exec('UPDATE accounts SET active=0');
        foreach ($data['sites'] as $s) {
            mvQuery('INSERT INTO sites(id,nombre,lat,lon,radio,gps,qr,tablet,revision,pairing,pair_until)
                VALUES(?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE
                nombre=VALUES(nombre),lat=VALUES(lat),lon=VALUES(lon),radio=VALUES(radio),
                gps=VALUES(gps),qr=VALUES(qr),tablet=VALUES(tablet),
                station=IF(revision <=> VALUES(revision),station,NULL),
                pairing=IF(revision <=> VALUES(revision),pairing,VALUES(pairing)),
                pair_until=VALUES(pair_until),revision=VALUES(revision)',
                [$s['id'],$s['nombre'],$s['lat'],$s['lon'],$s['radio'],(int)$s['gps'],(int)$s['qr'],(int)$s['tablet'],
                 $s['revision']??null,$s['pairing']??null,$s['pair_until']??null]);
        }
        foreach ($data['accounts'] as $a) {
            mvCheck(preg_match('/^ec1:[a-f0-9]{64}$/D',$a['clave'])===1,'Actualiza el puente de RH');
            // El puente conserva emp=id local, pin=emp_pin y clave=verificador de emp_code.
            mvQuery('INSERT INTO accounts(employee_id,emp,emp_firstname,emp_lastname,site,pin,active) VALUES(?,?,?,?,?,?,1)
                ON DUPLICATE KEY UPDATE token=IF(pin=VALUES(pin) AND site=VALUES(site) AND emp=VALUES(emp),token,NULL),
                bloqueo=IF(pin=VALUES(pin),bloqueo,NULL),fallos=IF(pin=VALUES(pin),fallos,0),
                emp=VALUES(emp),emp_firstname=VALUES(emp_firstname),emp_lastname=VALUES(emp_lastname),site=VALUES(site),pin=VALUES(pin),active=1',
                [$a['emp'],$a['pin'],$a['emp_firstname'],$a['emp_lastname']??'',$a['site'],$a['clave']]);
        }
        $pdo->exec('DELETE FROM accounts WHERE active=0');
        $ids=array_map('intval',array_column($data['sites'],'id'));
        $pdo->exec('DELETE FROM sites WHERE id NOT IN ('.implode(',',array_merge([0],$ids)).')');
    }
    mvQuery('UPDATE bridge_state SET updated=UTC_TIMESTAMP(),digest=? WHERE id=1',[$digest]);
    $pdo->commit();
}
function cloudPull(){
    db()->beginTransaction();
    $rows=mvQuery('SELECT uuid,emp,pin,site,punch_time,movimiento,modo,lat,lon,foto,distance_m,radius_m,accuracy_m FROM marks
        WHERE received IS NULL ORDER BY attempted,punch_time,uuid LIMIT 10 FOR UPDATE')->fetchAll();
    foreach ($rows as $row) mvQuery('UPDATE marks SET attempted=UTC_TIMESTAMP() WHERE uuid=?',[$row['uuid']]);
    db()->commit();
    return $rows;
}
function cloudConfirm($ids){
    db()->beginTransaction();
    foreach ($ids as $id) mvQuery('UPDATE marks SET received=UTC_TIMESTAMP(),foto=NULL,lat=NULL,lon=NULL,distance_m=NULL,radius_m=NULL,accuracy_m=NULL
        WHERE uuid=? AND received IS NULL',[$id]);
    db()->exec('DELETE FROM marks WHERE received < UTC_TIMESTAMP()-INTERVAL 30 DAY LIMIT 500');
    db()->commit();
}
