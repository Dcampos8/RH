<?php
require __DIR__.'/cloud.php';
header('Content-Type: application/json; charset=UTF-8');
$stage='configuracion';
$authorized=false;
$diagnostic=false;
try {
    if ($_SERVER['REQUEST_METHOD']!=='POST' || !hash_equals(cloudConfig()['secret'],$_SERVER['HTTP_X_RH_KEY']??'')) {
        http_response_code(403); exit('{}');
    }
    $authorized=true;
    $stage='solicitud';
    $payload=json_decode(file_get_contents('php://input'),true,32,JSON_THROW_ON_ERROR);
    $diagnostic=($payload['action']??'')==='check';
    $stage='conexion MySQL';
    db();
    if ($diagnostic) {
        foreach ([
            'bridge_state'=>'id,updated,digest',
            'sites'=>'id,nombre,lat,lon,radio,gps,qr,tablet,revision,pairing,pair_until,station',
            'accounts'=>'employee_id,emp,emp_firstname,emp_lastname,site,pin,token,vence,fallos,bloqueo,active',
            'marks'=>'uuid,emp,pin,site,punch_time,movimiento,modo,lat,lon,foto,received,attempted,distance_m,radius_m,accuracy_m'
        ] as $table=>$columns) {
            $stage=$table;
            mvQuery("SELECT $columns FROM $table LIMIT 0")->closeCursor();
        }
        $stage='bridge_state id=1';
        mvCheck(mvQuery('SELECT id FROM bridge_state WHERE id=1')->fetchColumn(),'Sin estado');
        exit('{"ok":true,"etapa":"Conexion y tablas verificadas"}');
    }
    $stage='operacion';
    $rows=[];
    switch ($payload['action']??'') {
        case 'catalog': cloudSync($payload['data']); break;
        case 'pull': $rows=cloudPull(); break;
        case 'ack': cloudConfirm($payload['ids']); break;
        case 'requests':
            $rows=mvQuery('SELECT uuid,emp,employee_number,work_day,reason,created_utc FROM mobile_requests
                WHERE received IS NULL ORDER BY created_utc LIMIT 100')->fetchAll();
            break;
        case 'reviews':
            db()->beginTransaction();
            foreach ($payload['ids'] as $id) mvQuery('UPDATE mobile_requests SET received=UTC_TIMESTAMP() WHERE uuid=? AND received IS NULL',[$id]);
            foreach ($payload['answers'] as $a) {
                mvQuery('UPDATE mobile_requests SET answer=?,answered_utc=? WHERE uuid=? AND emp=? AND answer IS NULL',
                    [$a['answer'],$a['answered_utc'],$a['uuid'],$a['emp']]);
                if (mvQuery('SELECT uuid FROM mobile_requests WHERE uuid=? AND emp=? AND answer IS NOT NULL',[$a['uuid'],$a['emp']])->fetchColumn()) $rows[]=$a['uuid'];
            }
            db()->exec('DELETE FROM mobile_history');
            $save=db()->prepare('INSERT INTO mobile_history(emp,employee_number,entries) VALUES (?,?,?)');
            foreach ($payload['history'] as $h) $save->execute([$h['emp'],$h['number'],json_encode($h['entries'],JSON_THROW_ON_ERROR)]);
            db()->commit();
            break;
        default: throw new InvalidArgumentException();
    }
    $pending=mvQuery('SELECT COUNT(*) FROM marks WHERE received IS NULL')->fetchColumn();
    echo json_encode(['ok'=>true,'rows'=>$rows,'pending'=>$pending],JSON_THROW_ON_ERROR);
} catch(Throwable $e) {
    $code=$e instanceof PDOException ? ($e->errorInfo[1]??$e->getCode()) : get_class($e);
    error_log("RH bridge: $stage $code");
    if (!$diagnostic) http_response_code(500);
    echo json_encode($authorized ? ['ok'=>false,'etapa'=>$stage,'codigo'=>$code] : ['ok'=>false]);
}
