<?php
declare(strict_types=1);

function portal_table_catalog(): array
{
    // Each group lists its tables in the existing connection and schema.
    return [
        'Plataforma' => ['main', ['sys_user','rh_user_permissions','sys_logs_auditoria','rh_branding']],
        'Checador' => ['main', ['att_punches','hr_employee','hr_department','att_terminal','att_shift','att_day_details','rh_employee_schedule','rh_attendance_settings','rh_sync_config']],
        'Calendario laboral' => ['main', ['rh_calendar','rh_vacation_calendar_settings']],
        'Personal y aniversarios' => ['admp', ['cat_empleados','cat_departamentos','cat_puestos']],
        'Licencias y aptos m?dicos' => ['admp', ['documentos_por_empleado','documentos_por_tipo_empleado']],
        'Entrevistas y vacantes' => ['admp', ['rh_entrevistas','rh_entrevistas_comentarios','rh_entrevistas_log','rh_vacantes','rh_vacante_periodos']],
        'Vacaciones' => ['admp', ['vacaciones_periodos','vacaciones_saldos','vacaciones_pagos','rh_vacaciones_dias_gozados']],
        'Notificaciones legales' => ['admp', ['notificaciones_legales','notificaciones_legales_historial']],
        'Horas extras' => ['extras', ['horas_extras','rh_overtime_windows','rh_overtime_department_windows']],
        'Accesos de Horas extras' => ['main', ['rh_overtime_employee_exceptions']],
    ];
}

function portal_editable_tables(): array
{
    return [
        'admp' => ['cat_empleados','cat_departamentos','cat_puestos','documentos_por_empleado','documentos_por_tipo_empleado'],
        'extras' => ['horas_extras'],
    ];
}

function portal_table_links(PDO $pdo): array
{
    if (!$pdo->query("SELECT OBJECT_ID(N'dbo.rh_table_links', N'U')")->fetchColumn()) return [];
    $links = $pdo->query('SELECT source_key, table_name FROM dbo.rh_table_links')->fetchAll(PDO::FETCH_KEY_PAIR);
    return array_filter($links, static fn(string $name): bool => (bool)preg_match('/^[a-zA-Z_][a-zA-Z0-9_]{0,127}$/D', $name));
}

function portal_table_schema(PDO $pdo, string $database, string $table): array
{
    $prefix = $database === 'extras' ? 'H_EXTRAS.' : '';
    $stmt = $pdo->prepare("SELECT c.name, c.system_type_id, c.user_type_id, c.max_length, c.precision, c.scale,
        c.is_nullable, c.is_identity, c.is_computed
        FROM {$prefix}sys.tables t JOIN {$prefix}sys.schemas s ON s.schema_id=t.schema_id
        JOIN {$prefix}sys.columns c ON c.object_id=t.object_id WHERE s.name='dbo' AND t.name=?");
    $stmt->execute([$table]);
    return $stmt->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
}

class PortalTablePDO extends PDO
{
    public string $portalConnection = 'main';

    private function mappedSql(string $sql): string
    {
        $connections = $this->portalConnection === 'admp' ? ['admp'=>'dbo.'] : ['extras'=>'H_EXTRAS.dbo.'];
        $replacements = [];
        foreach ($connections as $connection => $prefix) {
            foreach (portal_editable_tables()[$connection] as $table) {
                $replacements[$prefix . $table] = [$connection . ':' . $table, $prefix];
            }
        }
        $pattern = '~(?<![\w.])(?:' . implode('|', array_map(static fn(string $name): string => preg_quote($name, '~'), array_keys($replacements))) . ')(?!\w)~';
        if (!preg_match($pattern, $sql)) return $sql;
        static $links;
        $links ??= portal_table_links(db());
        return preg_replace_callback($pattern, static function (array $match) use ($links, $replacements): string {
            [$key, $prefix] = $replacements[$match[0]];
            return isset($links[$key]) ? $prefix . '[' . $links[$key] . ']' : $match[0];
        }, $sql);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare($this->mappedSql($query), $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        return parent::query($this->mappedSql($query), $fetchMode, ...$fetchModeArgs);
    }

    public function exec(string $statement): int|false
    {
        return parent::exec($this->mappedSql($statement));
    }
}
