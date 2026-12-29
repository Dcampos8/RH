USE [CHECADOR];
GO
-- Solo lectura. Ambos indicadores deben dar 1 y ambos conteos de diferencias 0.
SELECT
    (SELECT COUNT(*) FROM sys.triggers WHERE object_id=OBJECT_ID('dbo.rh_capture_punch')
        AND parent_id=OBJECT_ID('dbo.att_punches') AND is_disabled=0) AS CapturaActiva,
    (SELECT COUNT(*) FROM sys.triggers WHERE object_id=OBJECT_ID('dbo.rh_history_guard')
        AND parent_id=OBJECT_ID('dbo.rh_punch_history') AND is_disabled=0) AS ProteccionActiva,
    COUNT_BIG(h.id) AS Archivadas,
    COUNT_BIG(p.id) AS Operativas,
    COUNT_BIG(CASE WHEN h.id IS NULL THEN 1 END) AS SinArchivar,
    COUNT_BIG(CASE WHEN p.id IS NULL OR p.emp_id<>h.emp_id
        OR (p.emp_id IS NULL AND h.emp_id IS NOT NULL)
        OR (p.emp_id IS NOT NULL AND h.emp_id IS NULL)
        OR CONVERT(datetime2,p.punch_time)<>h.punch_time THEN 1 END) AS AusentesOCambiadas
FROM dbo.att_punches p FULL JOIN dbo.rh_punch_history h ON h.id=p.id;
