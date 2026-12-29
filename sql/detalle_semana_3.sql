USE [ctTRANSPORTES_VAL2];
GO
SELECT DB_NAME() empresa, numeroperiodo,idperiodo,fechainicio,fechafin,fechaPago,
       calculado,afectado,diasdepago,septimos,
       (SELECT COUNT(*) FROM dbo.nom10010 m WHERE m.idperiodo=p.idperiodo) dias_horas,
       (SELECT COUNT(*) FROM dbo.nom10025 s WHERE s.idperiodo=p.idperiodo) septimo_dia
FROM dbo.nom10002 p
WHERE ejercicio=2027 AND idtipoperiodo=2 AND numeroperiodo BETWEEN 2 AND 4
ORDER BY numeroperiodo;
-- Detalle solo para revisión local. No compartir datos personales.
SELECT TOP (20) DB_NAME() empresa,m.*
FROM dbo.nom10010 m JOIN dbo.nom10002 p ON p.idperiodo=m.idperiodo
WHERE p.ejercicio=2027 AND p.idtipoperiodo=2 AND p.numeroperiodo=3 AND p.idperiodo=219;
GO
USE [ctTV1];
GO
SELECT DB_NAME() empresa, numeroperiodo,idperiodo,fechainicio,fechafin,fechaPago,
       calculado,afectado,diasdepago,septimos,
       (SELECT COUNT(*) FROM dbo.nom10010 m WHERE m.idperiodo=p.idperiodo) dias_horas,
       (SELECT COUNT(*) FROM dbo.nom10025 s WHERE s.idperiodo=p.idperiodo) septimo_dia
FROM dbo.nom10002 p
WHERE ejercicio=2027 AND idtipoperiodo=2 AND numeroperiodo BETWEEN 2 AND 4
ORDER BY numeroperiodo;
-- Detalle solo para revisión local. No compartir datos personales.
SELECT TOP (20) DB_NAME() empresa,m.*
FROM dbo.nom10025 m JOIN dbo.nom10002 p ON p.idperiodo=m.idperiodo
WHERE p.ejercicio=2027 AND p.idtipoperiodo=2 AND p.numeroperiodo=3 AND p.idperiodo=58;
GO
