-- Opcional para el módulo de RH. Solo concede lectura al usuario existente.
USE [ctTRANSPORTES_VAL2];
GO
GRANT SELECT ON OBJECT::dbo.nom10002 (idperiodo,idtipoperiodo,ejercicio,numeroperiodo,fechainicio,fechafin,fechaPago,calculado,afectado) TO [readonly];
GRANT SELECT ON OBJECT::dbo.nom10010 (idperiodo) TO [readonly];
GRANT SELECT ON OBJECT::dbo.nom10025 (idperiodo) TO [readonly];
GO
-- Verifica los mismos campos que usa RH, sin cambiar datos de nómina.
EXECUTE AS USER = 'readonly';
BEGIN TRY
    SELECT DB_NAME() empresa, USER_NAME() usuario, p.idperiodo,p.ejercicio,p.numeroperiodo,
        p.fechainicio,p.fechafin,p.fechaPago,p.calculado,p.afectado,
        (SELECT COUNT_BIG(m.idperiodo) FROM dbo.nom10010 m WHERE m.idperiodo=p.idperiodo) dias_horas,
        (SELECT COUNT_BIG(s.idperiodo) FROM dbo.nom10025 s WHERE s.idperiodo=p.idperiodo) septimo_dia
    FROM dbo.nom10002 p WHERE p.ejercicio=2027 AND p.idtipoperiodo=2 AND p.numeroperiodo=3;
    REVERT;
END TRY
BEGIN CATCH
    REVERT;
    DECLARE @mensaje nvarchar(2048);
    SET @mensaje=ERROR_MESSAGE();
    RAISERROR(N'%s',16,1,@mensaje);
END CATCH;
GO
USE [ctTV1];
GO
GRANT SELECT ON OBJECT::dbo.nom10002 (idperiodo,idtipoperiodo,ejercicio,numeroperiodo,fechainicio,fechafin,fechaPago,calculado,afectado) TO [readonly];
GRANT SELECT ON OBJECT::dbo.nom10010 (idperiodo) TO [readonly];
GRANT SELECT ON OBJECT::dbo.nom10025 (idperiodo) TO [readonly];
GO
-- Verifica los mismos campos que usa RH, sin cambiar datos de nómina.
EXECUTE AS USER = 'readonly';
BEGIN TRY
    SELECT DB_NAME() empresa, USER_NAME() usuario, p.idperiodo,p.ejercicio,p.numeroperiodo,
        p.fechainicio,p.fechafin,p.fechaPago,p.calculado,p.afectado,
        (SELECT COUNT_BIG(m.idperiodo) FROM dbo.nom10010 m WHERE m.idperiodo=p.idperiodo) dias_horas,
        (SELECT COUNT_BIG(s.idperiodo) FROM dbo.nom10025 s WHERE s.idperiodo=p.idperiodo) septimo_dia
    FROM dbo.nom10002 p WHERE p.ejercicio=2027 AND p.idtipoperiodo=2 AND p.numeroperiodo=3;
    REVERT;
END TRY
BEGIN CATCH
    REVERT;
    DECLARE @mensaje nvarchar(2048);
    SET @mensaje=ERROR_MESSAGE();
    RAISERROR(N'%s',16,1,@mensaje);
END CATCH;
GO
