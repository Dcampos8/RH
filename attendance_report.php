<?php
declare(strict_types=1);
require_once __DIR__ . '/attendance_helpers.php';
require_once __DIR__ . '/jornada_calculo.php';

function attendance_location(array $p): array
{
    $saved = isset($p['distance_m'], $p['radius_m']);
    $radius = (int)($saved ? $p['radius_m'] : $p['site_radius']);
    $lat = (float)$p['lat'];
    $lon = (float)$p['lon'];
    if ($saved) {
        $distance = (float)$p['distance_m'];
    } else {
        $siteLat = (float)$p['site_lat'];
        $siteLon = (float)$p['site_lon'];
        $a = sin(deg2rad($lat-$siteLat)/2)**2
            + cos(deg2rad($lat))*cos(deg2rad($siteLat))*sin(deg2rad($lon-$siteLon)/2)**2;
        $distance = 12742000*asin(sqrt(max(0,min(1,$a))));
    }
    return [
        'hora'=>substr((string)$p['punch_time'],0,19),
        'coordenadas'=>sprintf('%.6F, %.6F',$lat,$lon),
        'sucursal'=>$p['site_name'], 'modo'=>strtoupper($p['modo']),
        'fuera'=>$distance > $radius, 'distancia'=>round($distance,1), 'radio'=>$radius,
        'precision'=>isset($p['accuracy_m']) ? round((float)$p['accuracy_m'],1) : null,
        'historico'=>$saved,
    ];
}

/**
 * Construye el reporte de checador (empleado/día) aplicando los filtros.
 * Lo usan index.php (tabla) y export_att.php (CSV) para que siempre coincidan.
 *
 * @param array{estado?:string,empleado?:string,departamento?:string} $filters
 * @return array{rows: list<array<string,mixed>>, departments: array<string,string>, grace_minutes: int}
 */
function build_attendance_report(PDO $pdo, string $from, string $to, array $filters = []): array
{
    $filterStatus = (string)($filters['estado'] ?? 'todos');
    $filterEmployee = trim((string)($filters['empleado'] ?? ''));
    $filterDepartment = trim((string)($filters['departamento'] ?? ''));

    $start = DateTimeImmutable::createFromFormat('!Y-m-d', $from);
    $end = DateTimeImmutable::createFromFormat('!Y-m-d', $to);
    if (!$start || !$end || $start->format('Y-m-d') !== $from || $end->format('Y-m-d') !== $to || $end < $start || $start->diff($end)->days > 366) {
        throw new InvalidArgumentException('El rango de fechas no es válido o excede 367 días.');
    }

    $withLocations = !empty($filters['locations']) && $pdo->query("SELECT OBJECT_ID('dbo.rh_evidence','U')")->fetchColumn();
    $locationFields = $withLocations ? 'ev.lat, ev.lon, ev.modo, suc.nombre AS site_name,
        suc.lat AS site_lat,suc.lon AS site_lon,suc.radio AS site_radius,' : '';
    if ($withLocations && $pdo->query("SELECT COL_LENGTH('dbo.rh_evidence','distance_m')")->fetchColumn()) {
        $locationFields .= 'ev.distance_m,ev.radius_m,ev.accuracy_m,';
    }
    $locationJoin = $withLocations ? 'LEFT JOIN dbo.rh_evidence ev ON ev.punch=p.id
        LEFT JOIN dbo.rh_site suc ON suc.id=ev.site' : '';
    $activeOnly = empty($filters['include_inactive_marks']) ? 'e.emp_active = 1 AND' : '';
    $sql = <<<SQL
SELECT p.emp_id, e.emp_pin, e.emp_firstname, e.emp_lastname, e.emp_active,
       $locationFields
       COALESCE(d.dept_name, N'') AS departamento,
       CONVERT(char(10), p.punch_time, 23) AS fecha,
       p.punch_time, p.punch_type, p.workstate, p.workcode,
       p.terminal_id, t.terminal_name, s.shift_name,
       CONVERT(time(0), s.shift_start) AS hora_inicio,
       CONVERT(time(0), s.shift_end) AS hora_fin,
       ps.shift_name AS turno_anterior,
       CONVERT(time(0), ps.shift_start) AS inicio_anterior,
       CONVERT(time(0), ps.shift_end) AS fin_anterior
FROM dbo.att_punches AS p
$locationJoin
JOIN dbo.hr_employee AS e ON e.id = p.emp_id
LEFT JOIN dbo.hr_department AS d ON d.id = e.emp_dept
LEFT JOIN dbo.att_terminal AS t ON t.id = p.terminal_id
OUTER APPLY (
  SELECT TOP (1) detail.shift_ID
  FROM dbo.att_day_details AS detail
  WHERE detail.employee_id = p.emp_id
    AND CONVERT(date, detail.att_date) = CONVERT(date, p.punch_time)
  ORDER BY detail.sortindex
) AS dd
OUTER APPLY (
  SELECT TOP (1) assignment.shift_id
  FROM dbo.rh_employee_schedule AS assignment
  WHERE assignment.employee_id = p.emp_id
    AND assignment.valid_from <= CONVERT(date, p.punch_time)
    AND (assignment.valid_to IS NULL OR assignment.valid_to >= CONVERT(date, p.punch_time))
    AND assignment.weekday = (DATEDIFF(day, CONVERT(date, '19000101', 112), CONVERT(date, p.punch_time)) % 7) + 1
  ORDER BY assignment.valid_from DESC, assignment.id DESC
) AS es
LEFT JOIN dbo.att_shift AS s ON s.id = COALESCE(dd.shift_ID, es.shift_id)
OUTER APPLY (
  SELECT TOP (1) detail.shift_ID
  FROM dbo.att_day_details AS detail
  WHERE detail.employee_id = p.emp_id
    AND CONVERT(date, detail.att_date) = DATEADD(day, -1, CONVERT(date, p.punch_time))
  ORDER BY detail.sortindex
) AS prev_dd
OUTER APPLY (
  SELECT TOP (1) assignment.shift_id
  FROM dbo.rh_employee_schedule AS assignment
  WHERE assignment.employee_id = p.emp_id
    AND assignment.valid_from <= DATEADD(day, -1, CONVERT(date, p.punch_time))
    AND (assignment.valid_to IS NULL OR assignment.valid_to >= DATEADD(day, -1, CONVERT(date, p.punch_time)))
    AND assignment.weekday = (DATEDIFF(day, CONVERT(date, '19000101', 112), DATEADD(day, -1, CONVERT(date, p.punch_time))) % 7) + 1
  ORDER BY assignment.valid_from DESC, assignment.id DESC
) AS prev_es
LEFT JOIN dbo.att_shift AS ps ON ps.id = COALESCE(prev_dd.shift_ID, prev_es.shift_id)
WHERE $activeOnly p.punch_time >= :desde AND p.punch_time < :limite
ORDER BY e.emp_firstname, e.emp_lastname, p.punch_time, p.id
SQL;
    $graceMinutes = attendance_grace_minutes($pdo) ?? 10;
    $stmt = $pdo->prepare($sql);
    // Read one day on either side so a partial date filter does not split a night shift.
    $stmt->execute([
        ':desde' => $start->modify('-1 day')->format('Y-m-d'),
        ':limite' => $end->modify('+2 days')->format('Y-m-d'),
    ]);

    $groups = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $record) {
        [$record['hora_inicio'], $record['hora_fin']] = attendance_shift_times(
            $record['shift_name'] ?? null, $record['hora_inicio'] ?? null, $record['hora_fin'] ?? null
        );
        [$record['inicio_anterior'], $record['fin_anterior']] = attendance_shift_times(
            $record['turno_anterior'] ?? null, $record['inicio_anterior'] ?? null, $record['fin_anterior'] ?? null
        );
        $at = new DateTimeImmutable((string)$record['punch_time']);
        $previousKey = $record['emp_id'] . '|' . $at->modify('-1 day')->format('Y-m-d');
        $previousEntry = $groups[$previousKey][0] ?? null;
        $previousStart = $record['inicio_anterior'] ?? $record['hora_inicio'] ?? '';
        $previousEnd = $record['fin_anterior'] ?? $record['hora_fin'] ?? '';
        if ($previousEntry !== null) {
            // A weekend or assignment change can leave the prior evening without a schedule.
            if (empty($previousEntry['hora_inicio']) || empty($previousEntry['hora_fin'])) {
                $previousEntry['hora_inicio'] = $previousStart;
                $previousEntry['hora_fin'] = $previousEnd;
                $previousEntry['shift_name'] = $record['turno_anterior'] ?? $record['shift_name'];
            }
            if (belongs_to_previous_night_shift($at, $record, $previousEntry)) {
                $groups[$previousKey][0] = $previousEntry;
                $groups[$previousKey][] = $record;
                continue;
            }
        }

        $key = $record['emp_id'] . '|' . $record['fecha'];
        if (!isset($groups[$key]) && $previousEnd !== '' && $previousEnd < $previousStart
            && is_night_shift_exit_time($at, $record['hora_inicio'] ?? null, $previousEnd)) {
            $record['solo_salida'] = true;
            $record['shift_name'] = $record['turno_anterior'] ?? $record['shift_name'];
            $record['hora_inicio'] = $previousStart;
            $record['hora_fin'] = $previousEnd;
            $groups[$key . '|salida'][] = $record;
            continue;
        }
        $groups[$key][] = $record;
    }

    $toTime = static fn(array $punches, ?int $index): ?DateTimeImmutable =>
        $index !== null ? new DateTimeImmutable((string)$punches[$index]['punch_time']) : null;

    $allRows = [];
    $marked = [];
    $nightExits = [];
    $departments = [];
    foreach ($groups as $punches) {
        $first = $punches[0];
        // A morning checkout can belong to a shift that started the previous day.
        if (!empty($first['solo_salida'])) {
            $nightDate = (new DateTimeImmutable($first['fecha']))->modify('-1 day')->format('Y-m-d');
            $nightExits[$first['emp_id'] . '|' . $nightDate] = end($punches)['punch_time'];
        }
        if ($first['fecha'] > $to) {
            continue;
        }
        $firstAt = new DateTimeImmutable((string)$first['punch_time']);
        $scheduledStart = $first['hora_inicio'] ?? null;
        $scheduledEnd = $first['hora_fin'] ?? null;
        $overnight = $scheduledStart && $scheduledEnd && $scheduledEnd < $scheduledStart;
        $exitOnly = !empty($first['solo_salida']);
        if (!$exitOnly && count($punches) === 1 && $scheduledStart && $scheduledEnd && $scheduledEnd > $scheduledStart) {
            $expectedEnd = new DateTimeImmutable($first['fecha'] . ' ' . $scheduledEnd);
            $exitOnly = $firstAt >= $expectedEnd;
        }
        $summary = $exitOnly ? ['exit_index' => count($punches) - 1, 'labels' => [count($punches) - 1 => 'Salida']]
            : summarize_attendance_punches($punches);
        $exitAt = $toTime($punches, $summary['exit_index']);
        $reportDate = $first['fecha'];
        $entryOutsideRange = $reportDate < $from;
        if ($entryOutsideRange) {
            // Keep the checkout visible when the entry is outside the requested range.
            $exitDate = $exitAt?->format('Y-m-d');
            if ($exitDate === null || $exitDate < $from || $exitDate > $to) {
                continue;
            }
            $reportDate = $exitDate;
        }
        $marked[$first['emp_id'] . '|' . $reportDate] = true;
        if ($exitAt && $exitAt->format('Y-m-d') !== $reportDate) {
            $nightExits[$first['emp_id'] . '|' . $exitAt->format('Y-m-d')] = $exitAt->format('Y-m-d H:i:s');
        }
        $entryOnReportDate = !$exitOnly && $firstAt->format('Y-m-d') === $reportDate;
        $mealOut = $toTime($punches, $summary['meal_out_index'] ?? null);
        $mealBack = $toTime($punches, $summary['meal_back_index'] ?? null);
        $overtimeEntry = $toTime($punches, $summary['overtime_entry_index'] ?? null);
        $overtimeExit = $toTime($punches, $summary['overtime_exit_index'] ?? null);
        $lateMinutes = $exitOnly ? null : calculate_late_minutes($firstAt, (string)$first['fecha'], $first['hora_inicio'] ?? null, $graceMinutes);
        $status = $exitOnly ? 'Sin entrada' : ($lateMinutes === null ? 'Sin horario' : ($lateMinutes > 0 ? 'Retardo' : 'A tiempo'));
        $departureStatus = '—';
        if ($exitAt !== null) {
            $expectedEnd = $scheduledEnd ? new DateTimeImmutable($first['fecha'] . ' ' . $scheduledEnd) : null;
            if ($expectedEnd !== null && $overnight && !$exitOnly) {
                $expectedEnd = $expectedEnd->modify('+1 day');
            }
            $departureStatus = $expectedEnd === null ? 'Sin horario' : ($exitAt < $expectedEnd ? 'Salida anticipada' : 'A tiempo');
        }
        $overtimeMinutes = (int)($summary['overtime_minutes'] ?? 0);
        $mealMinutes = (int)($summary['meal_minutes'] ?? 0);
        $deptName = (string)$first['departamento'];
        if ($deptName !== '') {
            $departments[$deptName] = $deptName;
        }
        $visiblePunches = $entryOutsideRange
            ? array_filter($punches, static fn(array $punch): bool => $punch['fecha'] >= $from)
            : $punches;
        $effective=jornada_inicio($exitOnly ? null : $firstAt,$scheduledStart);
        $worked=jornada_tiempo($effective,$exitAt,$overtimeEntry,$overtimeExit);
        $allRows[] = [
            'inicio_computable'=>$effective,
            'inicio_conteo'=>$effective?->format('H:i:s')??'—',
            'trabajado'=>$worked===null?'—':jornada_horas($worked),
            'employee_id' => $first['emp_id'],
            'fin_programado' => $exitAt ? $expectedEnd : null,
            'intervalos' => [
                [$exitOnly ? null : $firstAt, $exitAt],
                [$mealOut, $mealBack],
                [$overtimeEntry, $overtimeEntry ? $overtimeExit : null],
            ],
            'diagnostico' => [
                'Entrada vinculada' => $exitOnly ? '—' : $firstAt->format('Y-m-d H:i:s'),
                'Inicio del conteo' => $effective?->format('Y-m-d H:i:s')??'—',
                'Salida vinculada' => $exitAt?->format('Y-m-d H:i:s') ?? '—',
                'Inicio programado' => $first['hora_inicio'] ?? '—',
                'Fin programado' => $first['hora_fin'] ?? '—',
                'Tolerancia (min)' => $graceMinutes,
                'Minutos cobrables' => $lateMinutes ?? '—',
                'Descuento' => '$' . number_format(($lateMinutes ?? 0) * 3, 2),
            ],
            'marcas_originales' => array_column($punches, 'punch_time'),
            'ubicaciones' => $withLocations ? array_map('attendance_location',
                array_filter($visiblePunches,static fn($p)=>isset($p['lat'],$p['lon']))) : [],
            'fecha' => $reportDate,
            'entrada_nocturna' => $overnight && $entryOnReportDate,
            'estado_salida' => $departureStatus,
            'total_marcas_turno' => count($punches),
            'jornada' => !empty($first['hora_inicio']) && !empty($first['hora_fin'])
                ? substr($first['hora_inicio'], 0, 5) . '-' . substr($first['hora_fin'], 0, 5)
                : ($first['shift_name'] ?? '—'),
            'entrada_fecha' => $exitOnly ? null : $firstAt->format('Y-m-d H:i:s'),
            'empleado' => trim($first['emp_firstname'] . ' ' . $first['emp_lastname']),
            'pin' => (string)$first['emp_pin'],
            'inactivo' => empty($first['emp_active']),
            'departamento' => $deptName,
            'horario' => $first['shift_name'] ?: ($first['hora_inicio'] ?: 'Sin horario'),
            'entrada' => $entryOnReportDate ? $firstAt->format('H:i:s') : '—',
            'salida_comida' => $mealOut?->format('H:i:s') ?? '—',
            'regreso_comida' => $mealBack?->format('H:i:s') ?? '—',
            'salida' => $exitAt?->format('H:i:s') ?? '—',
            'entrada_extra' => $overtimeEntry?->format('H:i:s') ?? '—',
            'salida_extra' => $overtimeExit?->format('H:i:s') ?? '—',
            'tiempo_extra' => format_attendance_duration($overtimeMinutes),
            'comida' => format_attendance_duration($mealMinutes),
            'estado' => $status,
            'has_overtime' => $overtimeMinutes > 0 || $overtimeEntry !== null || $overtimeExit !== null,
            'has_meal' => $mealMinutes > 0 || $mealOut !== null || $mealBack !== null,
            'minutos' => $lateMinutes,
            'descuento' => ($lateMinutes ?? 0) * 3,
            'cantidad' => count($visiblePunches),
            'detalle_marcas' => array_map(static function (array $punch, int $index) use ($summary, $first, $exitAt): string {
                $at = new DateTimeImmutable((string)$punch['punch_time']);
                $crossesMidnight = $exitAt !== null && $exitAt->format('Y-m-d') !== $first['fecha'];
                return $at->format($crossesMidnight ? 'd/m H:i:s' : 'H:i:s') . ' · ' . ($summary['labels'][$index] ?? 'Checada');
            }, $visiblePunches, array_keys($visiblePunches)),
        ];
    }

    if (in_array($filterStatus, ['todos', 'ausencia', 'sin_entrada', 'sin_checadas'], true)) {
        require_once __DIR__ . '/calendar_dates.php';
        $now = new DateTimeImmutable();
        $last = min($end, $now->setTime(0, 0));
        if ($last >= $start) {
            $stmt = $pdo->prepare(<<<'SQL'
WITH dias AS (
    SELECT CONVERT(date, ?) AS fecha
    UNION ALL SELECT DATEADD(day, 1, fecha) FROM dias WHERE fecha < CONVERT(date, ?)
)
SELECT CONVERT(char(10), dias.fecha, 23) AS fecha, e.id, e.emp_pin, e.emp_firstname, e.emp_lastname,
       d.dept_name AS departamento, s.shift_name,
       CONVERT(time(0), s.shift_start) AS inicio, CONVERT(time(0), s.shift_end) AS fin
FROM dias
CROSS JOIN dbo.hr_employee e
OUTER APPLY (
    SELECT TOP (1) detail.shift_ID
    FROM dbo.att_day_details detail
    WHERE detail.employee_id = e.id AND CONVERT(date, detail.att_date) = dias.fecha
    ORDER BY detail.sortindex
) dd
OUTER APPLY (
    SELECT TOP (1) a.shift_id
    FROM dbo.rh_employee_schedule a
    WHERE a.employee_id = e.id AND a.valid_from <= dias.fecha AND (a.valid_to IS NULL OR a.valid_to >= dias.fecha)
      AND a.weekday = DATEDIFF(day, CONVERT(date, '19000101', 112), dias.fecha) % 7 + 1
    ORDER BY a.valid_from DESC, a.id DESC
) a
LEFT JOIN dbo.att_shift s ON s.id = COALESCE(dd.shift_ID, a.shift_id)
LEFT JOIN dbo.hr_department d ON d.id = e.emp_dept
WHERE e.emp_active = 1
ORDER BY dias.fecha, e.id
OPTION (MAXRECURSION 367)
SQL);
            $holidays = [];
            for ($year = (int)$start->format('Y'); $year <= (int)$last->format('Y'); ++$year) {
                $holidays += calendar_mexico_dates($year);
            }
            if ($pdo->query("SELECT OBJECT_ID(N'dbo.rh_calendar', N'U')")->fetchColumn() !== null) {
                $daysOff = $pdo->prepare('SELECT CONVERT(char(10), fecha, 23) FROM dbo.rh_calendar WHERE no_laborable = 1 AND fecha BETWEEN ? AND ?');
                $daysOff->execute([$from, $last->format('Y-m-d')]);
                foreach ($daysOff->fetchAll(PDO::FETCH_COLUMN) as $dayOff) {
                    $holidays[$dayOff]['no_laborable'] = true;
                }
            }
            $stmt->execute([$from, $last->format('Y-m-d')]);
            $seen = $marked;
            while ($shift = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $day = $shift['fecha'];
                $key = $shift['id'] . '|' . $day;
                if (isset($seen[$key])) continue;
                $seen[$key] = true;
                [$entry] = attendance_shift_times($shift['shift_name'], $shift['inicio'], $shift['fin']);
                $deadline = $entry
                    ? (new DateTimeImmutable($day . ' ' . $entry))->modify('+' . $graceMinutes . ' minutes')
                    : null;
                $linkedExit = $nightExits[$key] ?? null;
                if ($linkedExit !== null) {
                    $status = 'Salida nocturna';
                    $reason = 'Salida vinculada al turno nocturno del ' . $linkedExit . '. Se contabiliza una sola vez.';
                } elseif (!empty($holidays[$day]['no_laborable'])) {
                    $status = 'No laborable';
                    $reason = 'Día no laborable en el calendario.';
                } elseif ($deadline !== null && $now <= $deadline) {
                    $status = 'Entrada pendiente';
                    $reason = 'Entrada pendiente hasta las ' . $deadline->format('H:i') . ' (incluye tolerancia).';
                } else {
                    $status = 'Ausentismo';
                    $reason = $deadline ? 'Sin checadas después de la tolerancia de entrada.' : 'Sin checadas ni hora de entrada asignada.';
                }
                $department = (string)$shift['departamento'];
                if ($department !== '') $departments[$department] = $department;
                $allRows[] = [
                    'employee_id' => $shift['emp_id'] ?? $shift['id'],
                    'fecha' => $day, 'entrada_fecha' => null, 'empleado' => trim($shift['emp_firstname'] . ' ' . $shift['emp_lastname']),
                    'pin' => $shift['emp_pin'], 'departamento' => $department, 'horario' => $shift['shift_name'] ?: ($entry ?: 'Sin horario'),
                    'estado' => $status, 'minutos' => null, 'descuento' => 0, 'cantidad' => 0,
                    'entrada' => '—', 'salida' => $linkedExit ? (new DateTimeImmutable($linkedExit))->format('d/m H:i:s') : '—', 'salida_comida' => '—', 'regreso_comida' => '—',
                    'entrada_extra' => '—', 'salida_extra' => '—', 'tiempo_extra' => '—', 'comida' => '—',
                    'has_meal' => false, 'has_overtime' => false, 'detalle_marcas' => [],
                    'marcas_originales' => [], 'diagnostico' => ['Motivo' => $reason],
                ];
            }
        }
    }

    $normalize = static function (string $value): string {
        $value = function_exists('mb_strtolower') ? mb_strtolower(trim($value), 'UTF-8') : strtolower(trim($value));
        if (class_exists('Normalizer')) {
            $value = Normalizer::normalize($value, Normalizer::FORM_D);
            $value = preg_replace('/\p{Mn}/u', '', $value) ?? $value;
        }
        return $value;
    };
    $normEmp = $normalize($filterEmployee);
    $normDept = $normalize($filterDepartment);

    $rows = [];
    foreach ($allRows as $r) {
        $keep = match ($filterStatus) {
            'sin_checadas' => $r['cantidad'] === 0 && $r['salida'] === '—',
            'sin_entrada' => $r['entrada'] === '—',
            'ausencia' => $r['estado'] === 'Ausentismo',
            'retardo' => $r['estado'] === 'Retardo',
            'a_tiempo' => $r['estado'] === 'A tiempo',
            'sin_horario' => $r['estado'] === 'Sin horario',
            'extras' => $r['has_overtime'],
            'comida' => $r['has_meal'],
            default => true,
        };
        if (!$keep) {
            continue;
        }
        if ($normEmp !== '' && !str_contains($normalize($r['empleado'] . ' ' . $r['pin']), $normEmp)) {
            continue;
        }
        if ($normDept !== '' && $normalize($r['departamento']) !== $normDept) {
            continue;
        }
        $rows[] = $r;
    }
    usort($rows, static fn(array $a, array $b): int =>
        [$a['fecha'], $a['entrada_fecha'] ?? $a['fecha'] . ' ' . $a['salida'], $a['empleado'], $a['pin']]
        <=> [$b['fecha'], $b['entrada_fecha'] ?? $b['fecha'] . ' ' . $b['salida'], $b['empleado'], $b['pin']]);
    natcasesort($departments);

    return ['rows' => $rows, 'departments' => $departments, 'grace_minutes' => $graceMinutes];
}
