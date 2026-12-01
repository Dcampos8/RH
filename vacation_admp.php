<?php
declare(strict_types=1);
require_once __DIR__ . '/vacation_balances.php';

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
        if (!$start || !$end || $end < $start || $goce > $start->diff($end)->days + 1 || $goce + $pago === 0) {
            throw new InvalidArgumentException('Revisa las fechas y la cantidad de días a gozar y pagar.');
        }
        $kind = $pago === 0 ? 'GOCE' : ($goce === 0 ? 'PAGO' : 'MIXTO');
        if ($type !== $kind) {
            throw new InvalidArgumentException('Goce requiere solo días a gozar, Pago solo días a pagar y Mixta requiere ambos.');
        }
        $pdo->prepare("INSERT INTO dbo.vacaciones_periodos
            (id_empleado,anio,inicio_solicitado,fin_solicitado,dias_solicitados,estatus,fecha_solicitud,tipo_vacaciones,dias_gozar,dias_pagar,rh_solicitud_id)
            VALUES (?,?,?,?,?,'P',?,?,?,?,NEWID())")->execute([$employee,$year,$start->format('Y-m-d'),$end->format('Y-m-d'),
                $goce+$pago,date('Y-m-d H:i:s'),$kind,$goce,$pago]);
        return;
    }

    $id = (string)($_POST['solicitud'] ?? '');
    if (!preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $id)) {
        throw new InvalidArgumentException('Selecciona una solicitud válida.');
    }
    $stmt = $pdo->prepare("SELECT *, CONVERT(char(10),inicio_solicitado,23) AS desde, CONVERT(char(10),fin_solicitado,23) AS hasta
        FROM dbo.vacaciones_periodos WITH (UPDLOCK,HOLDLOCK) WHERE rh_solicitud_id=? AND id_empleado=?");
    $stmt->execute([$id,$employee]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt->closeCursor();
    if (!$row) throw new InvalidArgumentException('La solicitud ya no está disponible.');
    if ($action === 'gozada' && $row['estatus'] === 'A' && $row['fecha_regreso'] === null && (int)$row['dias_gozar'] > 0) {
        if ($row['hasta'] > date('Y-m-d')) throw new InvalidArgumentException('El periodo de goce aún no termina.');
        $pdo->prepare('UPDATE dbo.vacaciones_periodos SET fecha_regreso=? WHERE rh_solicitud_id=?')->execute([date('Y-m-d'),$id]);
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
        dias_autorizados=?, id_autoriza=?, fecha_autoriza=? WHERE rh_solicitud_id=?")
        ->execute([$goce ? $row['desde'] : null,$goce ? $row['hasta'] : null,$total,$actor,date('Y-m-d H:i:s'),$id]);
}
