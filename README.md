# Reloj checador RH

La raíz `RH` es la carpeta pública y contiene la aplicación PHP. La sincronización del F19 se ejecuta con el único componente Python, en `sync/`. Los datos de empleados y checadas permanecen en la base existente `CHECADOR` (`HPSERVER1\COMPAC`, `192.168.10.38`); el reloj es ZKTeco F19 (`192.168.10.149`).

## Checador móvil

Para conectar una APK por internet y mantener el portal local y el F19 funcionando, consulta [la guía del puente independiente](hosting/INSTRUCCIONES.md). La entrada permanece abierta sin límite por turno. RH conserva los horarios para sus reportes.

1. En una instalación existente ejecuta `sql/movil.sql` en SQL Server sobre CHECADOR. En instalaciones nuevas selecciona Checador. Publica el portal con HTTPS, PHP con PDO_SQLSRV y reloj del servidor sincronizado con la hora de Ciudad de México. La aplicación requiere conexión.
2. Como superadministrador abre **Checador móvil**. Crea la sucursal con coordenadas decimales, radio en metros y modalidades permitidas. Asigna los empleados a una sucursal en bloque o individualmente. El usuario es emp_pin y el código es emp_code. Los códigos vacíos o iguales al número se excluyen. La asignación masiva también habilita accesos revocados. Cambia el código en Empleados. Al revocar o cambiar el acceso se invalida la sesión móvil.
3. En el teléfono abre `movil.php` y elige Agregar a pantalla de inicio en el navegador. El gestor de contraseñas puede guardar las credenciales. Recordarme conserva un token durante 30 días. Sin marcarlo, la sesión dura hasta 12 horas o hasta que se elimine la cookie de sesión. Un nuevo inicio de sesión personal sustituye al anterior.
4. Para QR o tablet genera un código en la sucursal. En un dispositivo dedicado, sin sesión administrativa y con el guardado de contraseñas desactivado en el navegador, abre `movil.php?station=1` y captura el código en 10 minutos. Se admite una estación por sucursal durante 180 días. Recarga al cambiar modalidades. Desvincúlala si se pierde. En el teléfono selecciona el movimiento antes de escanear el QR. El escaneo registra automáticamente.
5. Prueba con un empleado antes de habilitar al resto. Verifica las marcas en el reporte, la hora y la evidencia en administración. Se usa `att_punches` con terminal nula y códigos 0, 2, 3 y 1. La aplicación bloquea nuevas marcas durante 60 segundos si la anterior ya está en la base. El reloj físico sincronizado después puede aportar marcas adicionales.

GPS y selfie guardan coordenadas y JPEG en `rh_evidence` sin borrado automático. Define permisos, aviso y plazo de conservación antes de activar esta opción. La selfie permite revisión manual. El GPS depende del teléfono y un QR puede compartirse durante su vigencia de hasta 60 segundos.

## Base de datos y acceso

- El inicio de sesión utiliza `dbo.sys_user`, que ya existe en CHECADOR. Se usa `username` y `user_pwd`; no se crea una tabla de usuarios paralela.
- La cuenta `admin` conserva acceso total. Desde **Configuración → Permisos** asigna a cada cuenta de `sys_user` el acceso al módulo Checador, al módulo Notificaciones legales o a ambos, y activa por separado las secciones y acciones correspondientes.
- **Configuración** y **Usuarios de plataforma** aparecen en el menú principal según los permisos asignados a la cuenta y se pueden habilitar sin acceso al módulo Checador.
- Cada cuenta inicia sin acceso a módulos. En **Permisos**, admin habilita por usuario la pestaña Checador o Notificaciones legales y luego las secciones necesarias. Cada página y acción valida permisos en PHP; ocultar el enlace no es la única protección.
- Las cuentas nuevas se insertan en `sys_user`. La aplicación guarda sus contraseñas con bcrypt dentro de `user_pwd` (la columna existente es de 64 caracteres). Las contraseñas existentes en texto directo también se pueden validar; no se cambian automáticamente.
- Las cuentas creadas aquí son para este portal; el programa de escritorio original podría usar otro formato de contraseña.
- Las acciones se guardan en `dbo.sys_logs_auditoria`, tabla existente en el esquema recibido.
- `sql/sync_config.sql` crea solamente `dbo.rh_sync_config`, donde se guardan la IP, puerto, clave de comunicación, intervalo y estado de sincronización automática. No toca las tablas de RH.

## Configuración de tablas

Ejecuta `sql/table_links.sql` en la base principal y abre **Configuración → Tablas** como admin. La pantalla verifica las tablas registradas por módulo. Puedes enlazar tablas alternativas del esquema `dbo` para los catálogos de personal, documentos y registros de horas extras. La tabla original debe estar disponible para comparar columnas y tipos al guardar. Para restaurar el enlace original, guarda su nombre. Los enlaces aplican a las consultas PHP que utilizan esas tablas. Las tablas de autenticación, sincronización e históricos se muestran para diagnóstico.

## Notificaciones legales

El módulo **Notificaciones legales** es una pestaña independiente y usa la misma instancia y credenciales SQL configuradas para CHECADOR; solo cambia la base destino a `ADMP24`. Si hace falta, define `ADMP24_DSN` o `dsn_admp24` conservando el mismo servidor, usuario y contraseña. Permite capturar, editar y eliminar registros, buscar en la lista y consultar el historial general o por expediente. Cada alta, edición y eliminación genera una versión con los datos antes/después, usuario, fecha UTC y motivo opcional. El historial conserva incluso los registros eliminados y bloquea `UPDATE`/`DELETE`.

## Cumpleaños y aniversarios

Ejecuta `sql/anniversaries_permissions.sql` en CHECADOR y habilita **Consultar cumpleaños y aniversarios laborales** desde **Configuración → Permisos**. El módulo consulta empleados activos de ADMP24 y usa las mismas columnas de nombre configuradas para Horas extras. Los cumpleaños muestran día y mes obtenidos del RFC. Los aniversarios muestran día, mes y años cumplidos durante el año actual según `fecha_ingreso_t`. Las fechas inválidas se omiten.

En **Cumpleaños y aniversarios**, **Descargar Excel** genera dos hojas con las listas del mes seleccionado.

## Antigüedad del personal

Ejecuta `sql/seniority_permissions.sql` en CHECADOR y asigna **Consultar y exportar antigüedad del personal** desde **Configuración → Permisos**. El módulo muestra los años, meses y días transcurridos desde `fecha_ingreso_t` hasta la fecha de corte para los empleados activos con fecha válida. Ambos reportes de personal requieren `zip` y `dom` en PHP para descargar Excel.

## Entrevistas y vacantes

Ejecuta `sql/interviews.sql` y asigna consulta o gestión desde **Configuración → Permisos**. La gestión incluye consulta. En el seguimiento de una entrevista se puede cambiar el estatus y guardar un comentario en la misma operación. La bitácora muestra estatus anterior, nuevo, fecha y usuario cuando está disponible. Si el módulo ya estaba instalado, vuelve a ejecutar `sql/interviews.sql` para agregar las columnas de usuario. La cuenta SQL de ADMP24 requiere lectura y escritura en `rh_entrevistas`, `rh_entrevistas_comentarios`, `rh_entrevistas_log`, `rh_vacantes` y `rh_vacante_periodos`.

Al cerrar una vacante se guarda una copia de sus datos en el periodo correspondiente. Al reabrirla se solicita la fecha de reapertura y se pueden indicar una nueva fecha de requisición si es editable. El plazo en días se cuenta desde el día siguiente a la apertura o reapertura, incluyendo sábados y excluyendo domingos. El vencimiento y plazo nuevos se guardan por periodo. Vuelve a ejecutar `sql/interviews.sql` para agregar sus columnas. El periodo anterior conserva sus fechas reales de apertura y cierre. Las entrevistas antiguas quedan disponibles y se pueden vincular manualmente a un periodo. Los periodos antiguos sin copia conservan sus fechas.

## Inicio y calendario laboral

Ejecuta `sql/portal_improvements.sql` después de las migraciones de Horas extras y permisos. Habilita el calendario desde **Configuración → Permisos**. El calendario registra fechas internas según su tipo. La aprobación por lote está desactivada por defecto y solo se habilita con el permiso **Aprobar o rechazar horas extras** en una cuenta asignable. Las vacantes por vencer en Inicio requieren la versión de `sql/interviews.sql` que agrega el vencimiento por periodo.

## Reporte semanal para Nóminas

En instalaciones existentes con Horas extras ejecuta `sql/prenomina.sql` en CHECADOR. Asigna los permisos de Reporte para Nóminas desde Configuración. El segundo permiso requiere el de captura y permite cambiar el día inicial para todo RH, cerrar y reabrir cortes. Las instalaciones nuevas con Horas extras ya incluyen el script.

Elige cualquier fecha de la semana. El corte inicial abarca viernes a jueves. Si cambia el inicio, se conservan los periodos guardados y la semana de transición puede ser más corta. Para las fuentes instaladas asigna consulta del checador y de vacaciones. Revisa las observaciones de vínculos faltantes y corrige extras sin identificador o monto antes de exportar.

Las horas extras suman el monto capturado sin requerir autorización. Se excluyen las eliminadas y las marcadas como rechazadas. El resumen muestra por defecto a quienes tienen pagos o descuentos. Usa el filtro para revisar movimientos sin importe y selecciona un nombre para justificar incidencias. El Excel incluye todos los movimientos del corte y omite a quienes no tienen actividad. Se vincula el PIN activo único del checador con el ID de ADMP24. Los retardos usan el importe del checador. Justificar una incidencia la conserva en el detalle y la excluye de los totales. Un descuento manual de concepto Retardo sustituye al automático del mismo día. Las faltas y omisiones no generan importes automáticos. Los días de vacaciones son fechas de calendario dentro del periodo autorizado. Los pagos vacacionales registrados se informan aparte para evitar duplicarlos.

El cierre congela los movimientos y la reapertura vuelve a consultar las fuentes y el personal activo. Descarga el Excel cerrado para entregar a Nóminas. La diferencia en MXN solo suma pagos adicionales y resta descuentos. No incluye sueldo ni impuestos.

## Horas extras

Desde **Horas extras**, el botón **Descargar Excel** exporta los registros visibles para la cuenta en las fechas elegidas. Usa la plantilla TV-PG-7.1.2-R04 incluida en `assets/overtime-report.xlsx`, con una hoja por departamento. Cada hoja incluye todas las fechas desde «Desde» hasta «Hasta», sin cortes semanales. En **Configurar semanas por departamento** puedes editar y eliminar reglas del historial inicial sin cambiar las fechas del Excel ni las horas guardadas. El servidor PHP requiere las extensiones `zip` y `dom` y permiso de escritura en su directorio temporal.

1. Después de instalar la tabla de permisos del portal, ejecuta `sql/overtime.sql` en la instancia SQL Server que contiene CHECADOR y H_EXTRAS. La cuenta SQL de CHECADOR requiere lectura y escritura en `H_EXTRAS.dbo.horas_extras` y `H_EXTRAS.dbo.rh_overtime_department_windows`, y lectura de `H_EXTRAS.dbo.rh_overtime_windows`. La conexión ADMP24 requiere lectura de `dbo.cat_empleados` y `dbo.cat_departamentos`.
2. Confirma los nombres de las columnas del catálogo ADMP24. Por defecto se usa `cat_empleados.id_empleado` y `cat_empleados.nombre`. Si difieren, configura `overtime_employee_id_column` y `overtime_employee_name_columns` en `config.php`. Esta última clave admite varias columnas, por ejemplo `['nombre', 'apellido_paterno', 'apellido_materno']`.
3. En **Administración**, habilita **Capturar horas extras** y asigna un departamento de ADMP24 a cada cuenta que capture. Otorga **Revisar horas extras** a RH y **Programar semanas de captura** a las cuentas de Administración que lo necesiten. La cuenta `admin` tiene acceso a revisión y programación.

Ejecuta también `sql/overtime_department_windows.sql` en H_EXTRAS. En **Programar semanas de captura** elige departamento, día de inicio, fecha de vigencia y si se abre la semana actual o también la anterior. Mantenimiento (ADMP24, ID 5) inicia el jueves y Neumáticos el lunes. Mientras un departamento no tenga una regla propia, conserva la cantidad de semanas vigente de la programación general anterior, con una semana como valor inicial. Las reglas aplican en horario de Ciudad de México. Se captura el monto manualmente y la duración se captura en horas o minutos y se guarda en horas decimales. El registro guarda el identificador de ADMP24 en `rh_admp_employee_id` y conserva la referencia histórica `id_empleado` para el catálogo local de H_EXTRAS. Las capturas existentes aparecen como pendientes hasta que RH las revise. La tabla `configuracion_periodos` se conserva para los consumidores existentes.

## Reporte y sincronización

- Reporte por fechas de las checadas de `att_punches`, agrupadas por empleado y día. Muestra entrada, salida y todas las marcas intermedias.
- El horario se obtiene primero de `att_day_details.shift_ID`; si no hay uno, usa la asignación por empleado, día de semana y vigencia de `rh_employee_schedule`.
- En **Horarios**, `admin` crea turnos en `att_shift` y los asigna por persona, días de semana y vigencia. Un par de marcas antes del fin del turno se clasifica como salida y regreso de comida; hasta que haya una checada cercana al fin del turno, la salida queda vacía. Las checadas posteriores se muestran como salida tardía o como entrada/salida extra, con la duración extra calculada. La heurística usa una ventana de 90 minutos al cierre del turno; si hay varias checadas extra, se interpreta la primera y la última como entrada y salida extra.
- En **Empleados del checador**, `admin` captura el número de nómina en `hr_employee.emp_pin` (también es el PIN/ID del F19). El sistema genera `emp_code` aleatorio de cuatro dígitos. El sync envía el emp_code de cuatro dígitos como contraseña de marcación cuando es distinto del PIN. Para un usuario existente sin contraseña, ejecuta manualmente el puente con `--reparar-password-pin 1215` (sustituye el PIN según corresponda).
- La lista de empleados permite buscar por nómina, código o nombre; filtrar activos/inactivos; cambiar un estatus individualmente o seleccionar varios para actualizar en bloque. Los cambios de estatus requieren el permiso de alta/gestión de empleados.
- Tolerancia de 10 minutos; al llegar al minuto 11 se calcula $3 MXN por cada minuto completo de retardo. El cálculo es informativo y no se escribe como deducción de nómina.
- El sincronizador crea en el reloj los usuarios activos de SQL que aún faltan en el F19; también importa usuarios numéricos nuevos del reloj a `hr_employee` y sus checadas a `att_punches`.
- No copia huellas ni plantillas biométricas. Las huellas de las cuentas creadas en el reloj se registran directamente en el F19.

## Instalación inicial

1. Configura IIS o Apache para servir RH y usar `index.php` como documento inicial. El servidor necesita PHP 8.1+, `PDO_SQLSRV` y SQL Server ODBC Driver 18.
2. Configura la conexión PHP a SQL Server en `config.php` (copia `config.example.php`) o con las variables `CHECADOR_DSN`, `CHECADOR_SQL_USER` y `CHECADOR_SQL_PASSWORD`.
3. Ejecuta una vez `sql/sync_config.sql` en la base CHECADOR.
4. Ejecuta una vez `sql/schedule_assignments.sql` en CHECADOR para crear la tabla de asignación de horarios.
5. Ejecuta una vez `sql/expand_sys_user_password.sql` para ampliar `sys_user.user_pwd` a 255 caracteres y guardar hashes seguros.
6. Ejecuta `sql/branding.sql` para activar el editor de logo, nombre, colores y favicon, guardados en CHECADOR.
7. Ejecuta una vez `sql/favicon.sql` para agregar los campos del favicon a una tabla `rh_branding` ya existente. Si aún no habías creado esa tabla, `sql/branding.sql` ya incluye esos campos y este paso adicional no es necesario.
8. Ejecuta una vez `sql/user_permissions.sql` para crear la tabla de permisos por cuenta.
9. Inicia sesión usando la cuenta `admin` existente en `sys_user`. La contraseña se valida contra el valor actual de `user_pwd`.
10. Ejecuta `sql/legal_notifications_permissions.sql` en CHECADOR para agregar los permisos de Notificaciones legales al panel existente.
11. Ejecuta `sql/admp24_notificaciones_historial.sql` en ADMP24 para crear el historial inmutable de versiones. El usuario SQL configurado debe tener `SELECT`, `INSERT`, `UPDATE` y `DELETE` en `dbo.notificaciones_legales`, y `SELECT` e `INSERT` en `dbo.notificaciones_legales_historial`. La tabla `notificaciones_legales` debe estar en ADMP24 y el esquema admitido actualmente para el historial es `dbo`.
12. Abre **Configuración → Permisos** y habilita para cada usuario el módulo Checador y sus secciones, o Notificaciones legales y su nivel de consulta/administración. Las pestañas solo aparecen cuando el admin concedió ese acceso. La cuenta `admin` siempre conserva todos los permisos. En Notificaciones legales, administrar implica también poder consultar; la consulta sola no habilita captura, edición ni eliminación. En **Empleados del checador**, da de alta al personal con un PIN que no exista y pulsa **Sincronizar ahora** para enviarlo al reloj. En **Horarios**, crea turnos y asígnalos al personal activo. `users.php` es únicamente para cuentas de acceso a la plataforma.

Al publicar RH como raíz web, bloquea el acceso HTTP a `.git/`, `sync/`, `sql/`, `config.php`, `config.example.php`, `.gitignore`, `.gitattributes` y `README.md`. Se incluyen `.htaccess` y `web.config`; confirma las reglas de acuerdo con tu IIS/Apache.

## Configurar sincronización automática

Entra como `admin`, abre **Configuración**, deja activa la sincronización automática y selecciona 15 minutos (es el valor inicial). También puedes ajustar IP, puerto y clave de comunicación del F19. Esa clave no es el usuario ni la contraseña del sitio web.

Para que Windows revise el horario, instala Python 3.11+, ODBC Driver 18 y las dependencias del puente:

```powershell
py -m venv sync\.venv
sync\.venv\Scripts\python.exe -m pip install -r sync\requirements.txt
```

Define `PYTHON_EXECUTABLE` para el servicio PHP. Configura las variables `CHECADOR_SQL_SERVER`, `CHECADOR_SQL_DATABASE`, `CHECADOR_SQL_USER` y `CHECADOR_SQL_PASSWORD` para la cuenta Windows que usará la tarea (o usa autenticación integrada si esa cuenta tiene permiso en SQL). Después abre PowerShell con esa cuenta y ejecuta:

```powershell
.\sync\install-task.ps1
```

El instalador solicita la cuenta de Windows que ejecutará la tarea. El Programador de tareas despierta el puente cada minuto; el intervalo efectivo (15, 30 o 60 minutos) lo consulta desde `rh_sync_config`. Al guardar un nuevo intervalo, la próxima ejecución se programa desde ese momento. Puedes pausar la tarea desde Configuración sin quitar la tarea de Windows. Para desinstalarla: `Unregister-ScheduledTask -TaskName RH_F19_Synchronization -Confirm:$false`.

El proceso de Windows necesita acceso a SQL Server y al puerto configurado del reloj. La cuenta SQL requiere `SELECT` en `hr_employee`, `att_terminal`, `att_punches` y `sys_user`; `INSERT` en `hr_employee`, `att_punches` y `sys_logs_auditoria`; además de `SELECT`/`UPDATE` en `rh_sync_config`. La aplicación PHP requiere `SELECT` en tablas de reporte, `sys_user`, `sys_logs_auditoria`, `rh_sync_config`, `rh_branding`, `att_shift`, `rh_employee_schedule` y `rh_user_permissions`; `INSERT` en `hr_employee`, `sys_logs_auditoria` y `rh_user_permissions`; `UPDATE` en `hr_employee`, `rh_user_permissions` y `rh_branding`; para administrar cuentas `INSERT`/`UPDATE` en `sys_user`; y para horarios `INSERT` en `att_shift` más `SELECT`/`INSERT`/`DELETE` en `rh_employee_schedule`.

El puente usa [`pyzk`](https://github.com/fananimi/pyzk), librería comunitaria no oficial. Verifica primero la clave de comunicación y la conectividad del F19. La ruta web `/csl/check` de la captura no se usa.


## Aviso de licencias y aptos por Telegram

1. Ejecuta `sql/credentials_telegram.sql` en CHECADOR. La cuenta SQL del portal necesita `SELECT` y `UPDATE` en `dbo.rh_credentials_telegram`, además de los permisos de lectura que ya usa Licencias y aptos en ADMP24.
2. Crea un bot en Telegram con BotFather. Abre el chat con el bot y pulsa **Iniciar**, o añade el bot al grupo que recibirá el aviso.
3. En RH, entra como admin y abre **Licencias y aptos → Configurar Telegram**. Captura el token y el ID numérico del chat principal. Agrega los IDs adicionales, uno por línea o separados por comas, para que también reciban el aviso diario. Guarda y usa **Probar resumen de las 9:00** para comprobar el mensaje y sus botones, incluso con el aviso diario pausado. Deja el token en blanco al editar otros campos para conservar el token guardado.
4. Desde la carpeta de RH en el servidor Windows, ejecuta el instalador de la tarea con la ruta al PHP del servidor. Ese PHP debe tener `curl` y `pdo_sqlsrv`, y acceso a SQL Server y a `api.telegram.org`.

```powershell
.\sync\install-credentials-telegram-task.ps1 -PhpPath 'C:\xampp\php\php.exe'
```

La tarea `RH_Credentials_Telegram` envía a las 9:00 a. m., hora de Ciudad de México. La tarea `RH_Credentials_Telegram_Responses` escucha las selecciones del bot. Si ya instalaste el aviso, vuelve a aplicar `sql/credentials_telegram.sql` y ejecuta el instalador otra vez para registrar ambas tareas. Usa un bot dedicado al portal, ya que Telegram admite un solo receptor de actualizaciones para ese bot.

En el mensaje, selecciona **Licencias vencidas**, **Licencias por vencer**, **Aptos vencidos** o **Aptos por vencer**. Después elige **Operadores**, **Taller** o **Administrativo**, según los resultados de esa categoría. La lista aparece en el mismo chat con el nombre y la fecha de vencimiento. El resumen usa las vigencias del personal activo y el plazo de 90 días del módulo. Configura únicamente chats autorizados para consultar esos datos.

## Vacaciones

Ejecuta `sql/vacations_permissions.sql` en CHECADOR y `sql/vacations_admp24.sql` en ADMP24. Otorga gestión desde **Configuración → Permisos**. La cuenta SQL de ADMP24 requiere lectura de catálogos y lectura/escritura en `vacaciones_saldos`, `vacaciones_periodos` y `vacaciones_pagos`.

Abre **Vacaciones → Personal activo** y elige un colaborador. Captura el saldo inicial, crea solicitudes y autorízalas desde su ficha. El portal usa P (pendiente), A (autorizada) y C (cancelada) en solicitudes nuevas. El tipo se asigna según los días de goce y pago: GOCE, PAGO o MIXTO. La autorización reserva los días del saldo y registra un pago solo si se confirma su importe y fecha. Marcar el goce no vuelve a descontar días. El reporte de programación admite un rango Desde/Hasta y muestra los días de goce de las solicitudes mixtas.

Los saldos y movimientos anteriores del portal en CHECADOR no se migran automáticamente. Se conservan para consulta en `vacaciones_saldos.php`.

## Instalación desde cero

En una copia nueva del portal sin `config.php`, abre `http://localhost/rh/instalar.php` desde la PC donde corre el servidor web. Ajusta la ruta si la carpeta tiene otro nombre. El asistente solo admite acceso local. El asistente primero pide la instancia, luego deja elegir los módulos y al final solicita las credenciales SQL y la contraseña inicial de admin (12 a 72 bytes). Requiere `pdo_sqlsrv`, una instancia con certificado TLS de confianza y un usuario SQL con permiso para crear las bases.

Se crea CHECADOR para cuentas y configuración, más ADMP24 y H_EXTRAS solo cuando los módulos elegidos los requieren. Los nombres de destino deben estar libres. El instalador usa tablas vacías adaptadas al portal y crea únicamente la cuenta inicial y los ajustes necesarios. Al terminar escribe `config.php` sin reemplazar un archivo existente. Protege ese archivo con los permisos del sistema operativo.

La sincronización automática queda desactivada hasta configurar el reloj. La tarea de Windows conserva su configuración independiente. Si SQL Server falla después de crear las bases, el instalador revierte la transacción de tablas. Las bases creadas pueden quedar vacías porque CREATE DATABASE se ejecuta fuera de esa transacción.
