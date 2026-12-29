<?php
declare(strict_types=1);

const NOMINAS_EMPRESAS = [
    8 => ['TRANSPORTES VALADEZ','ctTRANSPORTES_VAL2'],
    10 => ['TV1','ctTV1'],
];

function nominas_diagnostico(PDOException $error): string
{
    $state = (string)($error->errorInfo[0] ?? $error->getCode());
    $native = $error->errorInfo[1] ?? null;
    // Clasificar internamente el mensaje ODBC sin exponer usuarios ni la cadena de conexión.
    $message = $error->getMessage().' '.($error->errorInfo[2] ?? '');
    $detail = match (true) {
        (int)$native === 18456, $state === '28000' => 'SQL Server rechazó el inicio de sesión.',
        (int)$native === 4060 => 'El usuario no puede abrir esta base. Revisa su nombre y acceso.',
        (int)$native === 229 => 'Falta permiso de lectura en el catálogo.',
        (int)$native === 208 => 'Revisa que existan las tablas de Nóminas en esta base.',
        preg_match('/certificate|certificado|principal name|nombre de (?:entidad de )?seguridad|entidad de certificaci/i',$message) === 1 =>
            'Certificado del servidor SQL. Revisa la cadena de confianza y que el nombre de conexión coincida con el certificado.',
        preg_match('/TLS|SSL Provider|proveedor SSL|handshake/i',$message) === 1 =>
            'Falló la negociación de cifrado con SQL Server. Revisa TLS y el controlador ODBC.',
        preg_match('/locating server|instance specified|localizar.*servidor|instancia especificada/i',$message) === 1 =>
            'No se localizó la instancia. Comprueba SQL Server Browser o indica el puerto TCP real en nominas_server.',
        (int)$native === 10061 => 'Conexión rechazada. Verifica el servicio SQL y el puerto TCP de la instancia.',
        in_array($state,['HYT00','HYT01'],true), (int)$native === 10060 =>
            'Tiempo de espera agotado. Verifica la conexión desde el servidor de RH al puerto de SQLEXPRESS.',
        $state === '08001' => 'No se pudo establecer la conexión. Comprueba el puerto TCP de SQLEXPRESS desde el servidor RH.',
        default => 'No se pudo consultar el catálogo de Nóminas.',
    };
    return 'SQLSTATE '.$state.(is_numeric($native) ? ' · ODBC '.$native : '').' · '.$detail;
}

function nominas_conexion(int $empresa, array $config): PDO
{
    if (!isset(NOMINAS_EMPRESAS[$empresa])) throw new InvalidArgumentException('Empresa inválida.');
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
    return new PDO($dsn,$user,$password,[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
        PDO::SQLSRV_ATTR_ENCODING=>PDO::SQLSRV_ENCODING_UTF8,
    ]);
}

function nominas_catalogo(int $empresa, array $config): array
{
    $pdo = nominas_conexion($empresa, $config);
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

function nominas_numero($codigo): ?string
{
    $codigo=trim((string)$codigo);
    $numero=ltrim($codigo,'0');
    return $numero!=='' && preg_match('/^[0-9]+$/D',$codigo) ? 'n'.$numero : null;
}

function nominas_estados_sistema(iterable $empleados): array
{
    $estados=[];
    foreach ($empleados as $empleado) {
        $key=nominas_numero($empleado['codigo']);
        if ($key===null) continue;
        $estado=strtoupper(trim((string)$empleado['estatus']));
        $estados[$key]=isset($estados[$key]) ? 'Código ambiguo' : match ($estado) {
            'A','ACTIVO'=>'Activo',
            'B','BAJA'=>'Baja',
            'I','INACTIVO'=>'Inactivo',
            ''=>'Sin estatus',
            default=>$estado,
        };
    }
    return $estados;
}

function nominas_comparar(array $catalogos, array $locales): array
{
    $grupos = [];
    foreach ($catalogos + [0=>$locales] as $empresa=>$filas) {
        foreach ($filas as $fila) {
            $key = nominas_numero($fila['codigo']) ?? 'invalido'.count($grupos);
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
            elseif (!$fila['empresa']) $estado='Solo Checador';
            elseif ($fila['estado']==='B') {
                $estado = !$vigentes && !empty($local['estado']) ? 'Revisar baja' : 'Baja histórica';
            } elseif (!in_array($fila['estado'],['A','R'],true)) $estado='Revisar estado';
            elseif (!$local) $estado='Solo Nóminas';
            else {
                if (!$local['estado']) $motivos[]='Inactivo en Checador';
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
