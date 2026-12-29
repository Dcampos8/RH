-- Opcional para el módulo de RH. Solo concede lectura al usuario existente.
USE [ctTRANSPORTES_VAL2];
GO
GRANT SELECT ON OBJECT::dbo.nom10002 (idperiodo,idtipoperiodo,ejercicio,numeroperiodo,fechainicio,fechafin,fechaPago,calculado,afectado) TO [readonly];
GRANT SELECT ON OBJECT::dbo.nom10010 (idperiodo) TO [readonly];
GRANT SELECT ON OBJECT::dbo.nom10025 (idperiodo) TO [readonly];
GO
USE [ctTV1];
GO
GRANT SELECT ON OBJECT::dbo.nom10002 (idperiodo,idtipoperiodo,ejercicio,numeroperiodo,fechainicio,fechafin,fechaPago,calculado,afectado) TO [readonly];
GRANT SELECT ON OBJECT::dbo.nom10010 (idperiodo) TO [readonly];
GRANT SELECT ON OBJECT::dbo.nom10025 (idperiodo) TO [readonly];
GO
