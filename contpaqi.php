<?php
declare(strict_types=1);

const NOMINAS_EMPRESAS = [
    8 => ['TRANSPORTES VALADEZ','ctTRANSPORTES_VAL2'],
    10 => ['TV1','ctTV1'],
];

function nominas_catalogo(int $empresa, array $config): array
{
    $database = NOMINAS_EMPRESAS[$empresa][1];
    $server = $config['nominas_server'] ?? '192.168.10.37\\SQLEXPRESS';
    $user = getenv('NOMINAS_SQL_USER') ?: ($config['nominas_user'] ?? '');
    $password = getenv('NOMINAS_SQL_PASSWORD') ?: ($config['nominas_password'] ?? '');
    if ($user === '' || $password === '') {
        throw new InvalidArgumentException('Configura nominas_user y nominas_password en config.php del servidor de RH.');
    }
    if (!extension_loaded('pdo_sqlsrv')) throw new InvalidArgumentException('Falta PDO_SQLSRV.');
    $trust = ($config['nominas_trust_certificate'] ?? false) === true ? '1' : '0';
    $dsn = "sqlsrv:Server=$server;Database=$database;Encrypt=1;TrustServerCertificate=$trust;LoginTimeout=6";
    $pdo = new PDO($dsn,$user,$password,[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
        PDO::SQLSRV_ATTR_ENCODING=>PDO::SQLSRV_ENCODING_UTF8,
    ]);
    $sql = "SELECT e.codigoempleado AS codigo,e.nombre,e.apellidopaterno,e.apellidomaterno,
        e.estadoempleado AS estado, d.descripcion AS departamento, p.descripcion AS puesto,
        t.nombretipoperiodo AS periodo,t.diasdelperiodo AS dias
        FROM dbo.nom10001 e
        LEFT JOIN dbo.nom10003 d ON d.iddepartamento=e.iddepartamento
        LEFT JOIN dbo.nom10006 p ON p.idpuesto=e.idpuesto
        LEFT JOIN dbo.nom10023 t ON t.idtipoperiodo=e.idtipoperiodo
        ORDER BY e.codigoempleado";
    return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

function nominas_normalizar(string $texto): string
{
    return mb_strtoupper(trim(preg_replace('/\s+/u',' ',$texto)),'UTF-8');
}

function nominas_comparar(array $catalogos, array $locales): array
{
    $grupos = [];
    foreach ($catalogos + [0=>$locales] as $empresa=>$filas) {
        foreach ($filas as $fila) {
            $codigo = trim((string)$fila['codigo']);
            $numero = ltrim($codigo,'0');
            $valido = $numero !== '' && preg_match('/^[0-9]+$/D',$codigo);
            $key = $valido ? 'n'.$numero : 'invalido'.count($grupos);
            $fila['empresa'] = $empresa;
            $fila['nombre_completo'] = trim($fila['nombre'].' '.$fila['apellidopaterno'].' '.($fila['apellidomaterno']??''));
            $fila['estado'] = trim((string)$fila['estado']);
            $grupo = !$empresa ? 'rh' : (in_array($fila['estado'],['A','R'],true) ? 'vigentes' : 'otros');
            $grupos[$key][$grupo][] = $fila;
        }
    }
    $result = [];
    foreach ($grupos as $key=>$grupo) {
        $rh = $grupo['rh'] ?? [];
        $vigentes = $grupo['vigentes'] ?? [];
        $otros = $grupo['otros'] ?? [];
        $local = count($rh)===1 ? $rh[0] : null;
        $duplicado = count($rh)>1 || count($vigentes)>1;
        foreach (array_merge($vigentes,$otros) ?: $rh as $fila) {
            $motivos = [];
            if ($key[0]==='i') $estado='Código inválido';
            elseif ($duplicado) $estado='Código ambiguo';
            elseif (!$fila['empresa']) $estado='Solo RH';
            elseif ($fila['estado']==='B') {
                $estado = !$vigentes && !empty($local['estado']) ? 'Revisar baja' : 'Baja histórica';
            } elseif (!in_array($fila['estado'],['A','R'],true)) $estado='Revisar estado';
            elseif (!$local) $estado='Solo Nóminas';
            else {
                if (!$local['estado']) $motivos[]='Inactivo en RH';
                foreach (['nombre_completo'=>'Nombre','departamento'=>'Departamento'] as $campo=>$label) {
                    if (nominas_normalizar((string)$fila[$campo])!==nominas_normalizar((string)$local[$campo])) $motivos[]=$label;
                }
                $estado=$motivos ? 'Diferencias' : 'Coincide';
            }
            $result[]=$fila+['resultado'=>$estado,'motivos'=>implode(', ',$motivos),'local'=>$local];
        }
    }
    return $result;
}
