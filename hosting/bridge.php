<?php
require __DIR__.'/cloud.php';
header('Content-Type: application/json; charset=UTF-8');
try {
    if ($_SERVER['REQUEST_METHOD']!=='POST' || !hash_equals(cloudConfig()['secret'],$_SERVER['HTTP_X_RH_KEY']??'')) {
        http_response_code(403); exit('{}');
    }
    $payload=json_decode(file_get_contents('php://input'),true,32,JSON_THROW_ON_ERROR);
    $rows=[];
    switch ($payload['action']??'') {
        case 'catalog': cloudSync($payload['data']); break;
        case 'pull': $rows=cloudPull(); break;
        case 'ack': cloudConfirm($payload['ids']); break;
        default: throw new InvalidArgumentException();
    }
    $pending=mvQuery('SELECT COUNT(*) FROM marks WHERE received IS NULL')->fetchColumn();
    echo json_encode(['ok'=>true,'rows'=>$rows,'pending'=>$pending],JSON_THROW_ON_ERROR);
} catch(Throwable $e) {
    http_response_code(500);
    error_log('RH bridge: '.get_class($e).' '.$e->getCode());
    echo '{"ok":false}';
}
