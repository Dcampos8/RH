<?php
// Copia este archivo como config.php y edítalo en el servidor web.
// config.php está excluido de Git para no publicar contraseñas.
return [
    // Datos para el expediente semanal. Completar con los datos fiscales verificados.
    'patrones' => [
        8 => ['razon_social'=>'', 'rfc'=>'', 'registro_patronal'=>''],
        10 => ['razon_social'=>'', 'rfc'=>'', 'registro_patronal'=>''],
    ],
    // Conexión independiente de solo lectura. No reutiliza las credenciales de RH.
    'nominas_server' => '192.168.10.37\\SQLEXPRESS',
    'nominas_user' => '',
    'nominas_password' => '',
    'nominas_trust_certificate' => false,
    'dsn' => getenv('CHECADOR_DSN') ?: 'sqlsrv:Server=192.168.10.38\\COMPAC;Database=CHECADOR;Encrypt=0;TrustServerCertificate=1',
    'user' => getenv('CHECADOR_SQL_USER') ?: '',
    'password' => getenv('CHECADOR_SQL_PASSWORD') ?: '',
];
