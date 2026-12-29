<?php
declare(strict_types=1);

function jornada_limite(int $year): int
{
    return 48 - 2 * min(4, max(0, $year - 2026));
}

function jornada_limite_extra(int $year): int
{
    return min(12, max(9, $year - 2018));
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
    $worked = [];
    $from = $start->format('Y-m-d');
    $threshold = jornada_limite_extra((int)$start->format('Y'));
    foreach ($rows as $row) {
        $id = $row['employee_id'];
        $day = $row['fecha'];
        [[$in,$out],[$leave,$back],[$extra,$finish]] = $row['intervalos'] ?? [[null,null],[null,null],[null,null]];
        if ($in && $out && $out > $in) {
            $worked[$id][$in->format('Y-m-d')] = true;
        }
        // La semana anterior aporta contexto para descansos y la salida del lunes.
        if ($day < $from && (!$in || !$out || max($out,$finish) <= $start)) continue;
        $groups[$id] ??= [
            'nombre'=>$row['empleado'], 'pin'=>$row['pin'], 'depto'=>$row['departamento'],
            'total'=>0, 'comida'=>0, 'dias'=>[], 'avisos'=>[],
            'extra'=>0, 'turnos_extra'=>[], 'racha'=>0,
        ];
        $g = &$groups[$id];
        if (empty($row['intervalos'])) {
            if ($row['estado']==='Ausentismo') $g['avisos'][]="$day · Sin marcas";
            continue;
        }
        if (!$in || !$out || $out <= $in) {
            $g['avisos'][]="$day · Entrada o salida pendiente de revisar";
            continue;
        }
        $seconds = $duration($in,$out);
        $scheduled = $row['fin_programado'] ?? null;
        $after = $scheduled ? max($scheduled,$in) : $out;
        $estimate = $duration($after,$out);
        $full = $out->getTimestamp()-$in->getTimestamp();
        $fullExtra = max(0,$out->getTimestamp()-$after->getTimestamp());
        if (!$scheduled) $g['avisos'][]="$day · Sin fin de turno para estimar extras";
        $used = 2;
        if ($leave && $back && $leave >= $in && $back > $leave && $back <= $out) {
            $g['comida'] += $duration($leave,$back);
            $used += 2;
        }
        if ($extra && $finish && $extra >= $out && $finish > $extra) {
            $seconds += $duration($extra,$finish);
            $estimate += $duration($extra,$finish);
            $full += $finish->getTimestamp()-$extra->getTimestamp();
            $fullExtra += $finish->getTimestamp()-$extra->getTimestamp();
            $used += 2;
        }
        if ($estimate > 0) {
            $g['extra'] += $estimate;
            $g['turnos_extra'][]=$in->format('d/m').' · '.jornada_horas($estimate);
        }
        if ($day >= $from && $day >= '2026-05-01') {
            if ($full > 12*3600) $g['avisos'][]="$day · Más de 12 h entre marcas";
            if ($fullExtra > 4*3600) $g['avisos'][]="$day · Más de 4 h extra estimadas";
        }
        if (count($row['marcas_originales']) !== $used) $g['avisos'][]="$day · Marcas sin clasificar";
        $g['total'] += $seconds;
        if ($seconds) $g['dias'][]=$in->format('d/m').' · '.jornada_horas($seconds);
    }
    unset($g);
    foreach ($groups as $id=>&$g) {
        $run=0;
        for ($date=$start->modify('-6 days'); $date<$end; $date=$date->modify('+1 day')) {
            $key=$date->format('Y-m-d');
            $run=isset($worked[$id][$key]) ? $run+1 : 0;
            if ($date >= $start && $run) {
                $g['racha']=max($g['racha'],$run);
                if ($run===7) $g['avisos'][]="$key · Revisar descanso semanal";
            }
        }
        if ($from >= '2026-05-01' && count($g['turnos_extra'])>4) $g['avisos'][]='Extras en más de cuatro turnos';
        if ($g['extra']>$threshold*3600) $g['avisos'][]="Extras estimadas superiores a $threshold h";
        if ($from >= '2026-05-01' && $g['extra']>($threshold+4)*3600) $g['avisos'][]='Exceso adicional superior a 4 h';
    }
    unset($g);
    uasort($groups,static fn($a,$b)=>$b['total']<=>$a['total']);
    return $groups;
}
