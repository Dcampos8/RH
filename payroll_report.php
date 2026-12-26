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

function payroll_tables(array $entries): array
{
    $summary = [['ID ADMP','Empleado','Departamento','Pagos MXN','Descuentos MXN','Diferencia MXN']];
    $detail = [['Fecha','ID ADMP','Empleado','Departamento','Concepto','Motivo','Horas','Pagos MXN','Descuentos MXN','Origen']];
    $groups = [];
    $payments = $discounts = 0;
    foreach ($entries as $entry) {
        [$date,$id,$name,$area,$concept,$reason,$hours,$pay,$discount,$source] = $entry;
        $groups[$id] ??= [$id,$name,$area,0,0];
        $groups[$id][3] += $pay;
        $groups[$id][4] += $discount;
        $payments += $pay;
        $discounts += $discount;
        $detail[] = [$date,$id,$name,$area,$concept,$reason,$hours,$pay/100,$discount/100,$source];
    }
    foreach ($groups as [$id,$name,$area,$p,$d]) {
        $summary[] = [$id,$name,$area,$p/100,$d/100,($p-$d)/100];
    }
    $summary[] = ['','Total','',$payments/100,$discounts/100,($payments-$discounts)/100];
    return ['Resumen'=>$summary,'Movimientos'=>$detail];
}

function payroll_sources(PDO $pdo, string $from, string $to): array
{
    [$id,$name] = overtime_employee_columns(true);
    $catalog = [];
    $sql = "SELECT $id AS code, $name AS person, d.departamento AS area FROM dbo.cat_empleados e
        LEFT JOIN dbo.cat_departamentos d ON d.id_departamento=e.id_departamento ORDER BY person";
    foreach (db_admp24()->query($sql) as $row) {
        $catalog[(string)$row['code']] = [$row['person'],(string)$row['area']];
    }
    $active = $pdo->query("SELECT COL_LENGTH('H_EXTRAS.dbo.horas_extras','rh_deleted_at')")->fetchColumn()
        ? ' AND rh_deleted_at IS NULL' : '';
    $stmt = $pdo->prepare("SELECT id, CONVERT(char(10),fecha,23) AS dia, rh_admp_employee_id AS code,
        nombre_empleado, horas, monto, motivo FROM H_EXTRAS.dbo.horas_extras
        WHERE fecha >= ? AND fecha < DATEADD(day,1,CAST(? AS date)) AND rh_review_status='approved'
        $active ORDER BY fecha,id");
    $stmt->execute([$from,$to]);
    $entries = $issues = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $key = (string)$row['code'];
        if (!isset($catalog[$key]) || $key === '' || $row['monto'] === null) {
            $issues[] = "Extra #{$row['id']} de {$row['nombre_empleado']} sin ID válido o monto. Revisa Horas extras.";
            continue;
        }
        $entries[] = [$row['dia'],$key,...$catalog[$key],'Horas extras',$row['motivo'],
            (float)$row['horas'],payroll_cents((string)$row['monto']),0,'Extra #'.$row['id']];
    }
    return [$catalog,$entries,$issues];
}
