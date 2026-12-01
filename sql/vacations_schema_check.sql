USE [ADMP24];
GO
SELECT estatus, tipo_vacaciones, COUNT(*) AS registros,
       COUNT(inicio_autorizado) AS con_inicio_autorizado,
       COUNT(NULLIF(LTRIM(RTRIM(motivo_cancelacion)), '')) AS con_motivo_cancelacion
FROM dbo.vacaciones_periodos
GROUP BY estatus, tipo_vacaciones
ORDER BY estatus, tipo_vacaciones;

SELECT OBJECT_NAME(c.object_id) AS tabla, c.name AS columna,
       c.is_identity, c.is_computed, d.definition AS valor_por_defecto
FROM sys.columns c LEFT JOIN sys.default_constraints d ON d.object_id = c.default_object_id
WHERE c.object_id IN (OBJECT_ID(N'dbo.vacaciones_periodos'), OBJECT_ID(N'dbo.vacaciones_saldos'), OBJECT_ID(N'dbo.vacaciones_pagos'))
ORDER BY tabla, c.column_id;
GO
