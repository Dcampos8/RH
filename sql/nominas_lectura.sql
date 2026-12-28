-- Solo para un login SQL readonly nuevo, creado previamente en SSMS sin roles adicionales.
USE [master];
SET XACT_ABORT ON;
BEGIN TRY
    IF NOT EXISTS (SELECT 1 FROM sys.sql_logins WHERE name=N'readonly' AND is_disabled=0)
        RAISERROR('Falta el login SQL readonly habilitado.',16,1);
    IF IS_SRVROLEMEMBER('sysadmin','readonly')=1
        RAISERROR('No usar una cuenta administradora.',16,1);
    BEGIN TRANSACTION;
    USE [ctTRANSPORTES_VAL2];
    IF USER_ID(N'readonly') IS NOT NULL
        RAISERROR('Ya existe readonly en ctTRANSPORTES_VAL2. Revisar antes de continuar.',16,1);
    CREATE USER [readonly] FOR LOGIN [readonly];
    GRANT SELECT ON OBJECT::dbo.nom10001
        (codigoempleado,nombre,apellidopaterno,apellidomaterno,estadoempleado,iddepartamento,idpuesto,idtipoperiodo)
        TO [readonly];
    GRANT SELECT ON OBJECT::dbo.nom10003 (iddepartamento,descripcion) TO [readonly];
    GRANT SELECT ON OBJECT::dbo.nom10006 (idpuesto,descripcion) TO [readonly];
    GRANT SELECT ON OBJECT::dbo.nom10023 (idtipoperiodo,nombretipoperiodo,diasdelperiodo) TO [readonly];

    USE [ctTV1];
    IF USER_ID(N'readonly') IS NOT NULL
        RAISERROR('Ya existe readonly en ctTV1. Revisar antes de continuar.',16,1);
    CREATE USER [readonly] FOR LOGIN [readonly];
    GRANT SELECT ON OBJECT::dbo.nom10001
        (codigoempleado,nombre,apellidopaterno,apellidomaterno,estadoempleado,iddepartamento,idpuesto,idtipoperiodo)
        TO [readonly];
    GRANT SELECT ON OBJECT::dbo.nom10003 (iddepartamento,descripcion) TO [readonly];
    GRANT SELECT ON OBJECT::dbo.nom10006 (idpuesto,descripcion) TO [readonly];
    GRANT SELECT ON OBJECT::dbo.nom10023 (idtipoperiodo,nombretipoperiodo,diasdelperiodo) TO [readonly];
    COMMIT;
    PRINT 'Permisos de consulta asignados en ambas empresas.';
END TRY
BEGIN CATCH
    IF XACT_STATE()<>0 ROLLBACK;
    DECLARE @msg nvarchar(2048);
    SET @msg=ERROR_MESSAGE();
    RAISERROR(N'%s',16,1,@msg);
END CATCH;
USE [master];
