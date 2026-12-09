<?php
declare(strict_types=1);

function credential_employee_types(): array
{
    return [3 => 'Operador', 2 => 'Taller', 1 => 'Oficina'];
}

function credential_documents(int $employeeType, string $search, DateTimeImmutable $day): Generator
{
    $today = $day->format('Y-m-d');
    $soon = $day->modify('+90 days')->format('Y-m-d');
    $stmt = db_admp24()->prepare(<<<'SQL'
WITH documentos AS (
    SELECT doc.id_empleado, doc.id_tipo_documento, doc.vigencia,
        CASE
            WHEN etiqueta.nombre COLLATE Latin1_General_100_CI_AI LIKE N'%apto%'
              OR etiqueta.nombre COLLATE Latin1_General_100_CI_AI LIKE N'%aptitud%' THEN 'apto'
            WHEN etiqueta.nombre COLLATE Latin1_General_100_CI_AI LIKE N'%licencia%' THEN 'licencia'
        END AS tipo
    FROM dbo.documentos_por_empleado doc
    LEFT JOIN dbo.documentos_por_tipo_empleado t ON t.id_tipo_documento = doc.id_tipo_documento
    CROSS APPLY (SELECT CONCAT(t.nombre, N' ', t.nombre_corto, N' ', doc.nombre) AS nombre) etiqueta
), ordenados AS (
    SELECT *, ROW_NUMBER() OVER (PARTITION BY id_empleado, tipo ORDER BY vigencia DESC, id_tipo_documento) AS orden
    FROM documentos WHERE tipo IS NOT NULL
)
SELECT e.id_empleado, e.tipo_empleado, LTRIM(RTRIM(e.nombre)) AS empleado, dep.departamento, tipos.tipo,
    NULLIF(LTRIM(RTRIM(CASE tipos.tipo WHEN 'licencia' THEN e.licencia ELSE e.apto END)), '') AS folio,
    CASE WHEN tipos.tipo = 'licencia' THEN e.licencia_tipo END AS licencia_tipo,
    CONVERT(char(10), d.vigencia, 23) AS vigencia
FROM dbo.cat_empleados e
LEFT JOIN dbo.cat_departamentos dep ON dep.id_departamento = e.id_departamento
CROSS JOIN (VALUES ('licencia'), ('apto')) tipos(tipo)
LEFT JOIN ordenados d ON d.id_empleado = e.id_empleado AND d.tipo = tipos.tipo AND d.orden = 1
WHERE e.estatus = 'A'
  AND (d.id_empleado IS NOT NULL OR NULLIF(LTRIM(RTRIM(CASE tipos.tipo WHEN 'licencia' THEN e.licencia ELSE e.apto END)), '') IS NOT NULL)
  AND (? = 0 OR e.tipo_empleado = ?)
  AND (e.nombre LIKE ? OR dep.departamento LIKE ? OR CONVERT(varchar(20), e.id_empleado) = ?)
ORDER BY CASE WHEN d.vigencia IS NULL THEN 1 ELSE 0 END, vigencia, empleado, e.id_empleado, tipos.tipo
SQL);
    $stmt->execute([(int)$employeeType, (int)$employeeType, '%' . $search . '%', '%' . $search . '%', $search]);
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $expiration = $row['vigencia'];
        $row['estado'] = match (true) {
            $expiration === null => 'sin_fecha',
            $expiration < $today => 'vencido',
            $expiration <= $soon => 'proximo',
            default => 'vigente',
        };
        yield $row;
    }
}
