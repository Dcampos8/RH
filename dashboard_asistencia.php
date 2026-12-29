<?php
declare(strict_types=1);

function dashboard_flags(array $row, array $incidents, array $vacations): array
{
    $kind=$incidents[$row['employee_id'].'|'.$row['fecha']]??null;
    $vacation=isset($vacations[trim((string)$row['pin']).'|'.$row['fecha']]);
    $absent=$row['estado']==='Ausentismo';
    $late=$row['estado']==='Retardo';
    return [
        'Con entrada'=>!empty($row['entrada_fecha']),
        'Faltas por revisar'=>$absent && !$vacation && !in_array($kind,['falta','permiso','incapacidad'],true),
        'Retardos por revisar'=>$late && !in_array($kind,['retardo','permiso','incapacidad'],true),
        'Sin salida'=>!empty($row['entrada_fecha']) && $row['salida']==='—',
        'Fuera de rango'=>(bool)array_filter(array_column($row['ubicaciones']??[],'fuera')),
        'Permisos'=>$kind==='permiso',
        'Incapacidades'=>$kind==='incapacidad',
        'Justificaciones'=>in_array($kind,['retardo','falta'],true),
        'Vacaciones'=>$vacation,
    ];
}

function dashboard_vacations(PDO $db,string $from,string $to): array
{
    $q=$db->prepare("SELECT id_empleado,CONVERT(char(10),inicio_autorizado,23) AS inicio,
        CONVERT(char(10),fin_autorizado,23) AS fin FROM dbo.vacaciones_periodos
        WHERE estatus='A' AND NULLIF(LTRIM(RTRIM(motivo_cancelacion)),'') IS NULL
        AND inicio_autorizado<DATEADD(day,1,CAST(? AS date)) AND fin_autorizado>=?
        AND COALESCE(dias_gozar,dias_autorizados,1)>0");
    $q->execute([$to,$from]);
    $days=[];
    while ($period=$q->fetch(PDO::FETCH_ASSOC)) {
        $last=min($to,$period['fin']);
        for ($d=max($from,$period['inicio']);$d<=$last;$d=date('Y-m-d',strtotime("$d +1 day"))) {
            $days[trim((string)$period['id_empleado']).'|'.$d]=true;
        }
    }
    return $days;
}
