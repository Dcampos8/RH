USE [ctTRANSPORTES_VAL2];
GO
-- SSMS. Solo lectura de datos de NOMIPAQ. Periodo semanal 3 de 2027.
SET NOCOUNT ON;
SELECT DB_NAME() empresa, TABLE_NAME tabla, COLUMN_NAME columna, DATA_TYPE tipo
FROM INFORMATION_SCHEMA.COLUMNS
WHERE TABLE_SCHEMA='dbo' AND (TABLE_NAME='nom10002' OR COLUMN_NAME IN ('idperiodo','idperiodonomina'))
ORDER BY TABLE_NAME,ORDINAL_POSITION;
DECLARE @numero sysname, @sql nvarchar(max), @tabla sysname, @id bigint, @n int;
SELECT TOP 1 @numero=name FROM sys.columns WHERE object_id=OBJECT_ID('dbo.nom10002')
AND name IN ('numeroperiodo','numperiodo','periodo') ORDER BY CASE name WHEN 'numeroperiodo' THEN 0 WHEN 'numperiodo' THEN 1 ELSE 2 END;
IF @numero IS NOT NULL AND COL_LENGTH('dbo.nom10002','idperiodo') IS NOT NULL
AND COL_LENGTH('dbo.nom10002','ejercicio') IS NOT NULL AND COL_LENGTH('dbo.nom10002','idtipoperiodo') IS NOT NULL
BEGIN
    SET @sql=N'SELECT @n=COUNT(*),@id=MIN(idperiodo) FROM dbo.nom10002
        WHERE ejercicio=2027 AND idtipoperiodo=2 AND '+QUOTENAME(@numero)+N'=3';
    EXEC sys.sp_executesql @sql,N'@n int OUTPUT,@id bigint OUTPUT',@n OUTPUT,@id OUTPUT;
    SELECT DB_NAME() empresa, @n coincidencias, @id id_interno;
    IF @n=1 AND @id IS NOT NULL
    BEGIN
        DECLARE @conteos TABLE (tabla sysname, registros bigint);
        DECLARE tablas CURSOR LOCAL FAST_FORWARD FOR
        SELECT t.name FROM sys.tables t JOIN sys.columns c ON c.object_id=t.object_id
        WHERE t.schema_id=SCHEMA_ID('dbo') AND t.name LIKE 'nom%' AND t.name<>'nom10002'
        AND c.name='idperiodo' AND c.system_type_id IN (48,52,56,127);
        OPEN tablas;
        FETCH NEXT FROM tablas INTO @tabla;
        WHILE @@FETCH_STATUS=0
        BEGIN
            SET @sql=N'SELECT @nombre,COUNT_BIG(*) FROM dbo.'+QUOTENAME(@tabla)+N' WHERE idperiodo=@id';
            INSERT INTO @conteos EXEC sys.sp_executesql @sql,N'@nombre sysname,@id bigint',@nombre=@tabla,@id=@id;
            FETCH NEXT FROM tablas INTO @tabla;
        END;
        CLOSE tablas;
        DEALLOCATE tablas;
        SELECT DB_NAME() empresa,2027 ejercicio,3 semana,@id id_interno,tabla,registros
        FROM @conteos ORDER BY registros DESC,tabla;
    END;
END
ELSE SELECT DB_NAME() empresa, N'Revisar columnas de nom10002' aviso;
GO
USE [ctTV1];
GO
-- SSMS. Solo lectura de datos de NOMIPAQ. Periodo semanal 3 de 2027.
SET NOCOUNT ON;
SELECT DB_NAME() empresa, TABLE_NAME tabla, COLUMN_NAME columna, DATA_TYPE tipo
FROM INFORMATION_SCHEMA.COLUMNS
WHERE TABLE_SCHEMA='dbo' AND (TABLE_NAME='nom10002' OR COLUMN_NAME IN ('idperiodo','idperiodonomina'))
ORDER BY TABLE_NAME,ORDINAL_POSITION;
DECLARE @numero sysname, @sql nvarchar(max), @tabla sysname, @id bigint, @n int;
SELECT TOP 1 @numero=name FROM sys.columns WHERE object_id=OBJECT_ID('dbo.nom10002')
AND name IN ('numeroperiodo','numperiodo','periodo') ORDER BY CASE name WHEN 'numeroperiodo' THEN 0 WHEN 'numperiodo' THEN 1 ELSE 2 END;
IF @numero IS NOT NULL AND COL_LENGTH('dbo.nom10002','idperiodo') IS NOT NULL
AND COL_LENGTH('dbo.nom10002','ejercicio') IS NOT NULL AND COL_LENGTH('dbo.nom10002','idtipoperiodo') IS NOT NULL
BEGIN
    SET @sql=N'SELECT @n=COUNT(*),@id=MIN(idperiodo) FROM dbo.nom10002
        WHERE ejercicio=2027 AND idtipoperiodo=2 AND '+QUOTENAME(@numero)+N'=3';
    EXEC sys.sp_executesql @sql,N'@n int OUTPUT,@id bigint OUTPUT',@n OUTPUT,@id OUTPUT;
    SELECT DB_NAME() empresa, @n coincidencias, @id id_interno;
    IF @n=1 AND @id IS NOT NULL
    BEGIN
        DECLARE @conteos TABLE (tabla sysname, registros bigint);
        DECLARE tablas CURSOR LOCAL FAST_FORWARD FOR
        SELECT t.name FROM sys.tables t JOIN sys.columns c ON c.object_id=t.object_id
        WHERE t.schema_id=SCHEMA_ID('dbo') AND t.name LIKE 'nom%' AND t.name<>'nom10002'
        AND c.name='idperiodo' AND c.system_type_id IN (48,52,56,127);
        OPEN tablas;
        FETCH NEXT FROM tablas INTO @tabla;
        WHILE @@FETCH_STATUS=0
        BEGIN
            SET @sql=N'SELECT @nombre,COUNT_BIG(*) FROM dbo.'+QUOTENAME(@tabla)+N' WHERE idperiodo=@id';
            INSERT INTO @conteos EXEC sys.sp_executesql @sql,N'@nombre sysname,@id bigint',@nombre=@tabla,@id=@id;
            FETCH NEXT FROM tablas INTO @tabla;
        END;
        CLOSE tablas;
        DEALLOCATE tablas;
        SELECT DB_NAME() empresa,2027 ejercicio,3 semana,@id id_interno,tabla,registros
        FROM @conteos ORDER BY registros DESC,tabla;
    END;
END
ELSE SELECT DB_NAME() empresa, N'Revisar columnas de nom10002' aviso;
GO
