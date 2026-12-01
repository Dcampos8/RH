<?php
declare(strict_types=1);
require_once __DIR__ . '/vacation_balances.php';
require_once __DIR__ . '/calendar_dates.php';

function vacation_calendar_settings(PDO $pdo): ?array
{
    if (!$pdo->query("SELECT OBJECT_ID(N'dbo.rh_vacation_calendar_settings', N'U')")->fetchColumn()) return null;
    $row = $pdo->query('SELECT omit_weekdays,use_lft,use_internal FROM dbo.rh_vacation_calendar_settings WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function vacation_calendar_rules(DateTimeImmutable $start, DateTimeImmutable $end): array
{
    $pdo = db();
    $rules = vacation_calendar_settings($pdo) ?? ['omit_weekdays'=>64,'use_lft'=>1,'use_internal'=>0];
    if ($rules['use_internal']) {
        $stmt = $pdo->prepare('SELECT CONVERT(char(10),fecha,23) FROM dbo.rh_calendar WHERE no_laborable=1 AND fecha BETWEEN ? AND ?');
        $stmt->execute([$start->format('Y-m-d'),$end->format('Y-m-d')]);
        $rules['internal'] = array_fill_keys($stmt->fetchAll(PDO::FETCH_COLUMN), true);
    }
    return $rules;
}

function vacation_working_days(DateTimeImmutable $start, DateTimeImmutable $end, array $rules = ['omit_weekdays'=>64,'use_lft'=>1]): array
{
    $holidayYears = [];
    $days = [];
    for ($day = $start; $day <= $end; $day = $day->modify('+1 day')) {
        $year = (int)$day->format('Y');
        $holidayYears[$year] ??= $rules['use_lft'] ? calendar_mexico_dates($year) : [];
        $date = $day->format('Y-m-d');
        if (!((int)$rules['omit_weekdays'] & (1 << ((int)$day->format('N') - 1)))
            && empty($holidayYears[$year][$date]['no_laborable']) && empty($rules['internal'][$date])) {
            $days[$date] = true;
        }
    }
    return $days;
}

function vacation_enjoyed_dates(array $inputs, string $start, string $end, int $count, string $today, ?array $rules = null): array
{
    $from = new DateTimeImmutable($start);
    $to = new DateTimeImmutable($end);
    $eligible = vacation_working_days($from,$to,$rules ?? vacation_calendar_rules($from,$to));
    $dates = [];
    foreach ($inputs as $value) {
        if ($value === '') continue;
        if (!vacation_date($value) || !isset($eligible[$value]) || $value > $today || isset($dates[$value])) {
            throw new InvalidArgumentException('Indica fechas distintas del periodo autorizado, que sean laborables según el calendario de Vacaciones y que no sean futuras.');
        }
        $dates[$value] = true;
    }
    if (count($dates) !== $count) {
        throw new InvalidArgumentException('Registra exactamente los días de goce autorizados.');
    }
    ksort($dates);
    return array_keys($dates);
}

function vacation_write_admp(PDO $pdo, int $employee, string $action, int $actor, string $username): void
{
    if ($action === 'saldo') {
        $year = vacation_integer($_POST['anio'] ?? null, 1900, 9998);
        $cutoff = vacation_date($_POST['corte'] ?? null);
        if (!$cutoff || $cutoff > new DateTimeImmutable('today')) throw new InvalidArgumentException('Selecciona una fecha de corte válida.');
        $values = [];
        foreach (['correspondientes','gozados','pagados','pendientes'] as $field) {
            $value = $_POST[$field] ?? '';
            $values[] = $field !== 'pendientes' && $value === '' ? null : vacation_integer($value, 0, 100000);
        }
        $stmt = $pdo->prepare('INSERT INTO dbo.vacaciones_saldos
            (id_empleado, anio_vigente, rh_correspondientes, rh_gozados_iniciales, rh_pagados_iniciales, saldo_pendiente_pen, rh_fecha_corte)
            SELECT ?, ?, ?, ?, ?, ?, ?
            WHERE NOT EXISTS (SELECT 1 FROM dbo.vacaciones_saldos WITH (UPDLOCK,HOLDLOCK) WHERE id_empleado=? AND anio_vigente=?)');
        $stmt->execute([$employee,$year,...$values,$cutoff->format('Y-m-d'),$employee,$year]);
        if ($stmt->rowCount() !== 1) throw new InvalidArgumentException('Ya existe un saldo para ese empleado y periodo.');
        return;
    }

    if ($action === 'solicitar') {
        $year = vacation_integer($_POST['anio'] ?? null, 1900, 9998);
        $start = vacation_date($_POST['desde'] ?? null);
        $end = vacation_date($_POST['hasta'] ?? null);
        $type = $_POST['tipo'] ?? '';
        $goce = vacation_integer($_POST['gozar'] ?? null, 0, 366);
        $pago = vacation_integer($_POST['pagar'] ?? null, 0, 366);
        if (!$start || !$end || $end < $start || $start->diff($end)->days > 366 || $goce + $pago === 0) {
            throw new InvalidArgumentException('Revisa las fechas y la cantidad de días a gozar y pagar.');
        }
        if ($goce > 0 && $goce > count(vacation_working_days($start,$end,vacation_calendar_rules($start,$end)))) {
            throw new InvalidArgumentException('El rango no tiene suficientes días de goce según el calendario de Vacaciones.');
        }
        $kind = $pago === 0 ? 'GOCE' : ($goce === 0 ? 'PAGO' : 'MIXTO');
        if ($type !== $kind) {
            throw new InvalidArgumentException('Goce requiere solo días a gozar, Pago solo días a pagar y Mixta requiere ambos.');
        }
        $note = trim((string)($_POST['observaciones'] ?? ''));
        if (preg_match_all('/./su', $note) > 250) throw new InvalidArgumentException('Las observaciones admiten hasta 250 caracteres.');
        $stmt = $pdo->prepare('SELECT saldo_pendiente_pen FROM dbo.vacaciones_saldos WHERE id_empleado=? AND anio_vigente=?');
        $stmt->execute([$employee,$year]);
        $balances = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $stmt->closeCursor();
        if (count($balances) !== 1 || $balances[0] === null || (int)$balances[0] < $goce + $pago) {
            throw new InvalidArgumentException('Captura un saldo suficiente en el periodo seleccionado.');
        }
        $pdo->prepare("INSERT INTO dbo.vacaciones_periodos
            (id_empleado,anio,inicio_solicitado,fin_solicitado,dias_solicitados,estatus,fecha_solicitud,tipo_vacaciones,dias_gozar,dias_pagar,rh_solicitud_id,rh_observaciones,rh_disponibles_formato)
            VALUES (?,?,?,?,?,'P',?,?,?,?,NEWID(),?,?)")->execute([$employee,$year,$start->format('Y-m-d'),$end->format('Y-m-d'),
                $goce+$pago,date('Y-m-d H:i:s'),$kind,$goce,$pago,$note,(int)$balances[0]]);
        return;
    }

    $id = (string)($_POST['solicitud'] ?? '');
    if (!preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $id)) {
        throw new InvalidArgumentException('Selecciona una solicitud válida.');
    }
    $stmt = $pdo->prepare("SELECT *, CONVERT(char(10),inicio_solicitado,23) AS desde, CONVERT(char(10),fin_solicitado,23) AS hasta,
        CONVERT(char(10),inicio_autorizado,23) AS goce_desde, CONVERT(char(10),fin_autorizado,23) AS goce_hasta
        FROM dbo.vacaciones_periodos WITH (UPDLOCK,HOLDLOCK) WHERE rh_solicitud_id=? AND id_empleado=?");
    $stmt->execute([$id,$employee]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt->closeCursor();
    if (!$row) throw new InvalidArgumentException('La solicitud ya no está disponible.');
    if ($action === 'gozada' && $row['estatus'] === 'A' && $row['fecha_regreso'] === null && (int)$row['dias_gozar'] > 0) {
        $inputs = $_POST['dias_gozados'] ?? [];
        $dates = vacation_enjoyed_dates(is_array($inputs) ? $inputs : [], $row['goce_desde'],
            $row['goce_hasta'], (int)$row['dias_gozar'], date('Y-m-d'));
        $insert = $pdo->prepare('INSERT INTO dbo.rh_vacaciones_dias_gozados (solicitud_id,fecha,registrado_por) VALUES (?,?,?)');
        foreach ($dates as $date) {
            $insert->execute([$id,$date,$actor]);
        }
        $pdo->prepare('UPDATE dbo.vacaciones_periodos SET fecha_regreso=? WHERE rh_solicitud_id=?')
            ->execute([date('Y-m-d'),$id]);
        return;
    }
    if ($row['estatus'] !== 'P') throw new InvalidArgumentException('La solicitud ya fue procesada.');
    if ($action === 'cancelar') {
        $reason = trim((string)($_POST['motivo'] ?? ''));
        if (!preg_match('/^.{1,200}$/uD', $reason)) throw new InvalidArgumentException('Indica el motivo de cancelación.');
        $pdo->prepare("UPDATE dbo.vacaciones_periodos SET estatus='C', motivo_cancelacion=? WHERE rh_solicitud_id=?")->execute([$reason,$id]);
        return;
    }
    if ($action !== 'autorizar') throw new InvalidArgumentException('Acción de vacaciones inválida.');
    $total = (int)$row['dias_solicitados'];
    $goce = (int)$row['dias_gozar'];
    $pago = (int)$row['dias_pagar'];
    if ($goce > 0) {
        $from = new DateTimeImmutable($row['desde']);
        $to = new DateTimeImmutable($row['hasta']);
        if ($goce > count(vacation_working_days($from,$to,vacation_calendar_rules($from,$to)))) {
            throw new InvalidArgumentException('El rango solicitado no tiene suficientes días de goce según el calendario de Vacaciones.');
        }
    }
    $balance = $pdo->prepare('UPDATE dbo.vacaciones_saldos WITH (UPDLOCK,HOLDLOCK)
        SET saldo_pendiente_pen=saldo_pendiente_pen-?
        WHERE id_empleado=? AND anio_vigente=? AND saldo_pendiente_pen>=?
          AND (rh_fecha_corte IS NULL OR rh_fecha_corte < ?)
          AND (SELECT COUNT(*) FROM dbo.vacaciones_saldos WHERE id_empleado=? AND anio_vigente=?)=1');
    $balance->execute([$total,$employee,$row['anio'],$total,$row['desde'],$employee,$row['anio']]);
    if ($balance->rowCount() !== 1) throw new InvalidArgumentException('No hay un saldo único y suficiente para ese periodo o la solicitud es anterior al corte.');
    if ($pago > 0) {
        $amount = (string)($_POST['monto'] ?? '');
        $paidOn = vacation_date($_POST['fecha_pago'] ?? null);
        if (!preg_match('/^\d{1,7}(?:\.\d{1,2})?$/D',$amount) || (float)$amount <= 0 || !$paidOn || $paidOn > new DateTimeImmutable('today')) {
            throw new InvalidArgumentException('Para confirmar días pagados, indica el monto y la fecha real del pago.');
        }
        $pdo->prepare('INSERT INTO dbo.vacaciones_pagos
            (id_empleado,anio,fecha_pago,monto_pago,observaciones,id_ingreso,fecha_ingreso,rh_dias_pagados)
            VALUES (?,?,?,?,?,?,?,?)')->execute([$employee,$row['anio'],$paidOn->format('Y-m-d'),$amount,
                'Solicitud ' . $id,mb_substr($username,0,25,'UTF-8'),date('Y-m-d H:i:s'),$pago]);
    }
    if ($goce > 0) {
        $stmt = $pdo->prepare("SELECT TOP (1) 1 FROM dbo.vacaciones_periodos WITH (UPDLOCK,HOLDLOCK)
            WHERE id_empleado=? AND estatus<>'C' AND inicio_autorizado < DATEADD(day,1,CONVERT(date,?))
            AND fin_autorizado>=?");
        $stmt->execute([$employee,$row['hasta'],$row['desde']]);
        if ($stmt->fetchColumn() !== false) throw new InvalidArgumentException('Las fechas se cruzan con otras vacaciones autorizadas.');
        $stmt->closeCursor();
    }
    $pdo->prepare("UPDATE dbo.vacaciones_periodos SET estatus='A', inicio_autorizado=?, fin_autorizado=?,
        dias_autorizados=?, rh_disponibles_formato=(SELECT saldo_pendiente_pen + ? FROM dbo.vacaciones_saldos WHERE id_empleado=? AND anio_vigente=?), id_autoriza=?, fecha_autoriza=? WHERE rh_solicitud_id=?")
        ->execute([$goce ? $row['desde'] : null,$goce ? $row['hasta'] : null,$total,$total,$employee,$row['anio'],$actor,date('Y-m-d H:i:s'),$id]);
}
