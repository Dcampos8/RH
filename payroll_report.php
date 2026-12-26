<?php
declare(strict_types=1);

function payroll_cents(string $amount): int
{
    if (str_starts_with($amount, '.')) $amount = '0'.$amount;
    if (!preg_match('/^(\d{1,8})(?:\.(\d{1,2})0*)?$/D', trim($amount), $parts)) {
        throw new InvalidArgumentException('Importe inválido. Usa hasta dos decimales.');
    }
    return (int)$parts[1] * 100 + (int)str_pad($parts[2] ?? '', 2, '0');
}

function payroll_date(string $date): string
{
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if (!$parsed || $parsed->format('Y-m-d') !== $date) {
        throw new InvalidArgumentException('Fecha inválida.');
    }
    return $date;
}

function payroll_window(string $date, int $weekday, array $periods): array
{
    $week = overtime_week_start(new DateTimeImmutable(payroll_date($date)), $weekday);
    $from = $week->format('Y-m-d');
    $to = $week->modify('+6 days')->format('Y-m-d');
    foreach ($periods as $range) {
        if ($date >= $range['a'] && $date <= $range['b']) return [$range['a'],$range['b']];
        // Preserve saved periods and shorten the transition week after a cutoff change.
        if ($range['b'] < $date && $range['b'] >= $from) {
            $from = (new DateTimeImmutable($range['b']))->modify('+1 day')->format('Y-m-d');
        }
        if ($range['a'] > $date && $range['a'] <= $to) {
            $to = (new DateTimeImmutable($range['a']))->modify('-1 day')->format('Y-m-d');
        }
    }
    return [$from,$to];
}

function payroll_tables(array $entries, array $catalog = []): array
{
    $summary = [['ID ADMP','Empleado','Departamento','Pagos MXN','Descuentos MXN','Diferencia MXN','Retardos','Min. cobrables','Faltas','Sin entrada','Sin salida','Días en periodo vacacional','Horas extra capturadas','Retardos MXN','Horas extra MXN']];
    $detail = [['Fecha','ID ADMP','Empleado','Departamento','Concepto','Motivo','Horas','Pagos MXN','Descuentos MXN','Origen']];
    $groups = $counts = [];
    foreach ($catalog as $id=>[$name,$area]) $groups[$id] = [(string)$id,$name,$area,0,0];
    $totals = array_fill(0,9,0);
    $payments = $discounts = 0;
    foreach ($entries as $entry) {
        [$date,$id,$name,$area,$concept,$reason,$hours,$pay,$discount,$source] = $entry;
        $groups[$id] ??= [$id,$name,$area,0,0];
        $groups[$id][3] += $pay;
        $groups[$id][4] += $discount;
        $counts[$id] ??= array_fill(0,9,0);
        $index = array_search($concept,['Retardo',null,'Falta','Sin entrada','Sin salida','Vacaciones'],true);
        if ($index !== false && in_array($source,['Checador','ADMP24'],true)) {
            $counts[$id][$index]++;
            if ($index===0) {
                if ($discount) $counts[$id][1] += $entry[10] ?? 0;
                $counts[$id][7] += $discount;
            }
        }
        if (str_starts_with($source,'Extra #')) {
            $counts[$id][6] += (int)round($hours*100);
            $counts[$id][8] += $pay;
        }
        $payments += $pay;
        $discounts += $discount;
        $detail[] = [$date,$id,$name,$area,$concept,$reason,$hours,$pay/100,$discount/100,$source];
    }
    foreach ($groups as [$id,$name,$area,$p,$d]) {
        $values = $counts[$id] ?? array_fill(0,9,0);
        foreach ($values as $i=>$v) $totals[$i] += $v;
        $values[6] /= 100;
        $values[7] /= 100;
        $values[8] /= 100;
        $summary[] = [$id,$name,$area,$p/100,$d/100,($p-$d)/100,...$values];
    }
    $totals[6] /= 100;
    $totals[7] /= 100;
    $totals[8] /= 100;
    $summary[] = ['','Total','',$payments/100,$discounts/100,($payments-$discounts)/100,...$totals];
    return ['Resumen'=>$summary,'Movimientos'=>$detail];
}

function payroll_sources(PDO $pdo, string $from, string $to): array
{
    [$id,$name] = overtime_employee_columns(true);
    $catalog = [];
    $sql = "SELECT $id AS code, $name AS person, d.departamento AS area FROM dbo.cat_empleados e
        LEFT JOIN dbo.cat_departamentos d ON d.id_departamento=e.id_departamento WHERE e.estatus = 'A' ORDER BY person, code";
    foreach (db_admp24()->query($sql) as $row) {
        if (isset($catalog[$row['code']])) throw new InvalidArgumentException('Número de nómina duplicado en ADMP24.');
        $catalog[(string)$row['code']] = [$row['person'],(string)$row['area']];
    }
    $active = $pdo->query("SELECT COL_LENGTH('H_EXTRAS.dbo.horas_extras','rh_deleted_at')")->fetchColumn()
        ? ' AND rh_deleted_at IS NULL' : '';
    $stmt = $pdo->prepare("SELECT id, CONVERT(char(10),fecha,23) AS dia, rh_admp_employee_id AS code,
        nombre_empleado, horas, monto, motivo FROM H_EXTRAS.dbo.horas_extras
        WHERE fecha >= ? AND fecha < DATEADD(day,1,CAST(? AS date)) AND (rh_review_status IS NULL OR rh_review_status <> 'rejected')
        $active ORDER BY fecha,id");
    $stmt->execute([$from,$to]);
    $entries = $issues = $notes = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $key = (string)$row['code'];
        if ($key !== '' && !isset($catalog[$key])) {
            $notes[] = "Extra #{$row['id']} excluida. Nómina $key sin empleado activo en ADMP24.";
            continue;
        }
        if ($key === '' || $row['monto'] === null) {
            $issues[] = "Extra #{$row['id']} de {$row['nombre_empleado']} sin ID válido o monto. Revisa Horas extras.";
            continue;
        }
        $entries[] = [$row['dia'],$key,...$catalog[$key],'Horas extras',$row['motivo'],
            (float)$row['horas'],payroll_cents((string)$row['monto']),0,'Extra #'.$row['id']];
    }
    return [$catalog,$entries,$issues,$notes];
}

function payroll_vacations(PDO $db, string $from, string $to, array $catalog): array
{
    $days = $paid = [];
    $stmt = $db->prepare("SELECT id_empleado,CONVERT(char(10),inicio_autorizado,23) AS first_day,
        CONVERT(char(10),fin_autorizado,23) AS last_day
        FROM dbo.vacaciones_periodos WHERE estatus='A'
        AND NULLIF(LTRIM(RTRIM(motivo_cancelacion)), '') IS NULL
        AND inicio_autorizado < DATEADD(day,1,CAST(? AS date)) AND fin_autorizado>=?
        AND COALESCE(dias_gozar,dias_autorizados,1)>0");
    $stmt->execute([$to,$from]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $id = (string)$r['id_empleado'];
        if (!isset($catalog[$id])) continue;
        $end = min($to,$r['last_day']);
        for ($day=max($from,$r['first_day']); $day <= $end; $day=date('Y-m-d',strtotime("$day +1 day"))) {
            $days["$id|$day"] = [$day,$id,...$catalog[$id],'Vacaciones','Periodo autorizado','',0,0,'ADMP24'];
        }
    }
    if ($db->query("SELECT OBJECT_ID('dbo.vacaciones_pagos','U')")->fetchColumn()) {
        $stmt = $db->prepare("SELECT id_empleado,CONVERT(char(10),fecha_pago,23) AS dia,monto_pago
            FROM dbo.vacaciones_pagos WHERE fecha_pago>=? AND fecha_pago<DATEADD(day,1,CAST(? AS date))
            ORDER BY fecha_pago,id_empleado,monto_pago");
        $stmt->execute([$from,$to]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $id = (string)$r['id_empleado'];
            if (isset($catalog[$id])) $paid[] = [$r['dia'],$id,...$catalog[$id],(float)$r['monto_pago']];
        }
    }
    ksort($days);
    return [$days,$paid];
}

function payroll_incidents(array $rows, array $catalog, array $duplicates, array $vacations,
    array $manual, array $excused, array &$notes): array
{
    $result = [];
    $covered = [];
    foreach ($manual as $m) {
        if ($m[8] > 0 && mb_strtolower(trim($m[4]))==='retardo') $covered[$m[1].'|'.$m[0]]=true;
    }
    foreach ($rows as $r) {
        $id = trim((string)$r['pin']);
        $day = $r['fecha'];
        $link = "$id|$day";
        $events = match ($r['estado']) {
            'Ausentismo'=>['Falta'], 'Retardo'=>['Retardo'], 'Sin entrada'=>['Sin entrada'], default=>[]
        };
        if ($r['entrada'] !== '—' && $r['salida']==='—' && $day < date('Y-m-d')) $events[]='Sin salida';
        if (($r['estado_salida'] ?? '')==='Salida anticipada') $events[]='Salida anticipada';
        if (!$events) continue;
        if ($id==='' || !isset($catalog[$id]) || isset($duplicates[$id])) {
            $notes[] = "$day · PIN $id · ".implode(', ',$events).' excluido por falta de vínculo activo único.';
            continue;
        }
        foreach ($events as $event) {
            if ($event==='Falta' && isset($vacations[$link])) continue;
            $key = "clock|$link|$event";
            $minutes = $event==='Retardo' ? (int)$r['minutos'] : 0;
            $cost = $minutes ? (int)round($r['descuento']*100) : 0;
            $reason = ($minutes ? "$minutes min · " : '').$r['entrada'].' / '.$r['salida'];
            $source = 'Checador';
            if (isset($vacations[$link]) || ($cost && isset($covered[$link]))) {
                $reason .= isset($vacations[$link]) ? ' · Vacaciones autorizadas' : ' · Importe manual';
                $cost = 0;
            }
            if (isset($excused[$key])) {
                $source = 'Justificado';
                $reason .= ' · '.$excused[$key];
                $cost = 0;
            }
            $result[$key] = [$day,$id,...$catalog[$id],$event,$reason,'',0,$cost,$source,$minutes];
        }
    }
    ksort($result);
    return $result;
}
