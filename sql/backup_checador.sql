-- Ejecutar en la instancia de CHECADOR con permisos de respaldo y verificación.
-- NULL usa la carpeta de respaldos de SQL Server. Para otra ruta incluir la barra final.
DECLARE @folder nvarchar(260) = NULL;
DECLARE @file nvarchar(400) = COALESCE(@folder,N'') + N'CHECADOR_'
    + CONVERT(char(8),GETDATE(),112) + N'_' + REPLACE(CONVERT(char(8),GETDATE(),108),':','')
    + N'_' + CONVERT(nvarchar(36),NEWID()) + N'.bak';
BACKUP DATABASE [CHECADOR] TO DISK = @file WITH COPY_ONLY, CHECKSUM, STOP_ON_ERROR;
IF @@ERROR <> 0 RETURN;
RESTORE VERIFYONLY FROM DISK = @file WITH CHECKSUM;
IF @@ERROR = 0 SELECT @file AS RespaldoVerificado;
