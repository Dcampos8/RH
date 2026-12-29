USE [ctTRANSPORTES_VAL2];
GO
-- Solo lectura. Orden de los campos del resultado anterior.
SELECT TABLE_NAME tabla, ORDINAL_POSITION posicion, COLUMN_NAME campo
FROM INFORMATION_SCHEMA.COLUMNS
WHERE TABLE_SCHEMA='dbo' AND TABLE_NAME IN ('nom10010','nom10014','nom10022')
ORDER BY TABLE_NAME,ORDINAL_POSITION;

-- Buscar el tipo de incidencia solo si existe una clave común reconocida.
DECLARE @clave sysname,@sql nvarchar(max);
SELECT TOP 1 @clave=a.name FROM sys.columns a
JOIN sys.columns b ON b.name=a.name AND b.object_id=OBJECT_ID('dbo.nom10022')
WHERE a.object_id=OBJECT_ID('dbo.nom10010')
AND a.name IN ('idtipoincidencia','idtipoincidencias','idtipoincidenciadyh');
IF @clave IS NOT NULL
BEGIN
    SET @sql=N'SELECT t.* FROM dbo.nom10022 t WHERE EXISTS (
        SELECT 1 FROM dbo.nom10010 m JOIN dbo.nom10002 p ON p.idperiodo=m.idperiodo
        WHERE p.idperiodo=219 AND p.ejercicio=2027 AND p.numeroperiodo=3
        AND p.idtipoperiodo=2 AND m.'+QUOTENAME(@clave)+N'=t.'+QUOTENAME(@clave)+N')';
    EXEC sys.sp_executesql @sql;
END
ELSE SELECT N'Verificar los nombres de las columnas en el primer resultado' aviso;
