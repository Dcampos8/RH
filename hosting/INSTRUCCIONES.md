# Checador independiente de Ticket

## Hosting

1. Usa un sitio propio con HTTPS, PHP 8.2 o superior, PDO MySQL y una base MySQL 8 o MariaDB 10.4 o superior vacía. No uses las tablas, cuentas ni secretos de Ticket. En el panel del hosting crea la base y su usuario, selecciona esa base en phpMyAdmin e importa hosting.sql.
2. Sube solo el contenido de public_html al directorio público del sitio. Coloca rh-cloud.example.php junto a public_html, fuera de ella (también cuando el sitio está en public_html/checador) y renómbralo rh-cloud.php. Configura el DSN, usuario, contraseña y un secreto aleatorio exclusivo. Para generarlo usa en una consola privada `php -r "echo bin2hex(random_bytes(32));"`. No lo incluyas en la APK. La cuenta MySQL solo requiere SELECT, INSERT, UPDATE y DELETE después de instalar.
3. Abre https://TU-SITIO/movil.php. En la APK selecciona Cambiar servidor y usa esa misma dirección. Activa una tablet desde esa página con el código generado en RH local. Espera un ciclo de sincronización antes de usar el código. Cada código es válido 10 minutos. El portal local y el hosting mantienen sesiones separadas.
4. No publiques el proyecto RH completo ni el archivo ZIP. El hosting recibe nombre de pila, PIN, identificador, hash de la contraseña móvil, sucursal y métodos permitidos. Las fotos y coordenadas se eliminan del hosting al confirmar la importación. El historial confirmado se limpia después de 30 días. Los pendientes permanecen hasta confirmarse. Controla el espacio y protege los respaldos.

## Servidor local

1. Actualiza los archivos de RH y ejecuta sql/movil.sql en CHECADOR, incluso si ya instalaste la primera versión. El script agrega las tablas que falten. Administra sucursales y accesos en Checador móvil. Mantén activos el portal local y la tarea del F19.
2. En el servidor Windows usa el entorno Python del F19 descrito en README.md y sus variables CHECADOR_SQL_*. El puente comparte su conexión. La cuenta necesita leer hr_employee, rh_mobile, rh_site, att_punches y rh_cloud_receipt, insertar en att_punches, rh_evidence y rh_cloud_receipt, leer y actualizar o insertar en rh_cloud_status y usar sp_getapplock.
3. En la cuenta de Windows de la tarea configura las variables de usuario RH_CLOUD_URL con https://TU-SITIO/bridge.php y RH_CLOUD_SECRET con el mismo secreto. Abre una consola nueva y ejecuta desde RH `powershell -File .\sync\cloud.ps1`. Revisa el resultado antes de programar `powershell -File .\sync\cloud.ps1 -Programar`. La tarea RH_Checador_Internet corre cada minuto mediante Python. No requiere conexiones entrantes a SQL Server.
4. Prueba una cuenta de ejemplo sin turno. Verifica la hora de Ciudad de México y la evidencia en el reporte local, repite el puente y comprueba que se mantenga una sola fila por identificador. Revisa los pendientes en Checador móvil. Un PIN cambiado o una sucursal eliminada pueden dejar pendientes que necesitan revisión. Si el puente se detiene, las altas, cambios y revocaciones no se reflejan en internet hasta que vuelva a conectar. En una emergencia suspende el sitio.
5. El portal local, el hosting y el reloj funcionan de manera independiente. Dos checadas reales realizadas en medios distintos pueden aparecer como dos registros. El puente evita duplicar un mismo envío. La app de internet muestra solo su historial. El reporte de RH reúne las tres fuentes. No se restringen los movimientos por horario. Se conserva la protección de 60 segundos por canal y la validación GPS, QR o tablet.

Para regenerar el ZIP desde el repositorio usa sync/package-cloud.ps1. No incluye credenciales locales.

