<?php
declare(strict_types=1);

function jornada_limite(int $year): int
{
    return 48 - 2 * min(4, max(0, $year - 2026));
}

function jornada_horas(int $seconds): string
{
    return sprintf('%02d:%02d:%02d', intdiv($seconds,3600), intdiv($seconds%3600,60), $seconds%60);
}

function jornada_resumen(array $rows, DateTimeImmutable $start): array
{
    $end = $start->modify('+7 days');
    $duration = static fn($a,$b) => max(0, min($end,$b)->getTimestamp() - max($start,$a)->getTimestamp());
    $groups = [];
    foreach ($rows as $row) {
        $id = $row['employee_id'];
        $groups[$id] ??= [
            'nombre'=>$row['empleado'], 'pin'=>$row['pin'], 'depto'=>$row['departamento'],
            'total'=>0, 'comida'=>0, 'dias'=>[], 'avisos'=>[],
        ];
        $g = &$groups[$id];
        $day = $row['fecha'];
        if (empty($row['intervalos'])) {
            if ($row['estado']==='Ausentismo') $g['avisos'][]="$day · Sin marcas";
            continue;
        }
        [[$in,$out],[$leave,$back],[$extra,$finish]] = $row['intervalos'];
        if (!$in || !$out || $out <= $in) {
            $g['avisos'][]="$day · Entrada o salida pendiente de revisar";
            continue;
        }
        $seconds = $duration($in,$out);
        $used = 2;
        if ($leave && $back && $leave >= $in && $back > $leave && $back <= $out) {
            $g['comida'] += $duration($leave,$back);
            $used += 2;
        }
        if ($extra && $finish && $extra >= $out && $finish > $extra) {
            $seconds += $duration($extra,$finish);
            $used += 2;
        }
        if (count($row['marcas_originales']) !== $used) $g['avisos'][]="$day · Marcas sin clasificar";
        $g['total'] += $seconds;
        if ($seconds) $g['dias'][]=$in->format('d/m').' · '.jornada_horas($seconds);
    }
    unset($g);
    uasort($groups,static fn($a,$b)=>$b['total']<=>$a['total']);
    return $groups;
}
