<?php
declare(strict_types=1);
require_once __DIR__.'/jornada_calculo.php';

function expediente_semanal(PDO $db, DateTimeImmutable $start, array $groups, array $rows, array $filters, array $companies): array
{
    $from=$start->format('Y-m-d');
    $to=$start->modify('+6 days')->format('Y-m-d');
    $staff=[];
    foreach ($groups as $id=>$g) {
        $company=$companies[$g['empresa_id']]??[];
        $staff[$id]=[
            'id'=>$id,'pin'=>$g['pin'],'nombre'=>$g['nombre'],'curp'=>null,
            'departamento'=>$g['depto'],'empresa_actual'=>$g['empresa'],'puesto_actual'=>$g['puesto'],
            'razon_social'=>$company['razon_social']??null,
            'rfc'=>$company['rfc']??null,'registro_patronal'=>$company['registro_patronal']??null,
            'entre_marcas'=>jornada_horas($g['bruto']),'tiempo_trabajado'=>jornada_horas($g['total']),'comida_detectada'=>jornada_horas($g['comida']),
            'extras_estimadas'=>jornada_horas($g['extra']),'racha_dias'=>$g['racha'],
            'avisos'=>$g['avisos'],'jornadas'=>[],'originales'=>[],
        ];
    }
    foreach ($rows as $r) {
        $id=$r['employee_id'];
        if (!isset($staff[$id])) continue;
        $spans=$r['intervalos']??[];
        if ($r['fecha']<$from && max($spans[0][1]??null,$spans[2][1]??null)<=$start) continue;
        $stamp=static fn($date)=>$date?->format('Y-m-d H:i:s');
        $staff[$id]['jornadas'][]=[
            'fecha'=>$r['fecha'],'turno'=>$r['jornada']??$r['horario'],'estado'=>$r['estado'],
            'inicio_conteo'=>$stamp($r['inicio_computable']??null),
            'entrada'=>$stamp($spans[0][0]??null),'salida'=>$stamp($spans[0][1]??null),
            'inicio_comida'=>$stamp($spans[1][0]??null),'fin_comida'=>$stamp($spans[1][1]??null),
            'entrada_extra'=>$stamp($spans[2][0]??null),'salida_extra'=>$stamp($spans[2][1]??null),
        ];
    }
    $enabled=(bool)$db->query("SELECT OBJECT_ID('dbo.rh_punch_correction','U')")->fetchColumn();
    $changes=[];
    if ($enabled) {
        $q=$db->prepare("SELECT c.punch AS folio,c.id,c.actor_id,c.actor,c.reason,c.restored,
            CONVERT(varchar(33),c.previous_time,126) AS anterior,
            CONVERT(varchar(33),c.corrected_time,126) AS documentada,
            CONVERT(varchar(33),c.created_utc,126) AS registro_utc
            FROM dbo.rh_punch_correction c JOIN dbo.rh_punch_history h ON h.id=c.punch
            WHERE h.punch_time>=? AND h.punch_time<? ORDER BY c.id");
        $q->execute([$from,$start->modify('+7 days')->format('Y-m-d')]);
        while ($change=$q->fetch(PDO::FETCH_ASSOC)) $changes[$change['folio']][]=$change;
    }
    $q=$db->prepare("SELECT id AS folio,emp_id,emp_pin,emp_firstname,emp_lastname,dept_name,
        CONVERT(varchar(33),punch_time,126) AS marca,terminal_id,terminal_name,punch_type,
        workstate,workcode,imported,CONVERT(varchar(33),archived_utc,126) AS archivo_utc
        FROM dbo.rh_punch_history WHERE punch_time>=? AND punch_time<? ORDER BY punch_time,id");
    $q->execute([$from,$start->modify('+7 days')->format('Y-m-d')]);
    while ($mark=$q->fetch(PDO::FETCH_ASSOC)) {
        $id=$mark['emp_id'];
        $mark['aclaraciones']=$changes[$mark['folio']]??[];
        if (isset($staff[$id])) $staff[$id]['originales'][]=$mark;
    }
    return [
        'desde'=>$from,'hasta'=>$to,'generado'=>date(DATE_ATOM),'zona'=>date_default_timezone_get(),
        'filtros'=>$filters,'periodo_abierto'=>date('Y-m-d')<=$to,
        'referencia_ordinaria_h'=>jornada_limite((int)substr($to,0,4)),
        'referencia_extra_h'=>jornada_limite_extra((int)$start->format('Y')),
        'notas'=>[
            $enabled?'Aclaraciones en orden de registro. No modifican los cálculos.':'Bitácora de aclaraciones no disponible.',
            'Revisión interna. CURP pendiente. Verificar empresa y puesto históricos, incidencias y descansos.',
            'Cálculos operativos con comida incluida. Extras estimadas. Validar contra los originales del periodo.',
            'Los turnos pueden cruzar el periodo. El total solo incluye el tramo semanal. Racha con 6 días previos.',
            'Carga inicial usa datos al importar. Las demás marcas conservan datos al registrarse en SQL.',
        ],
        'empleados'=>array_values($staff),
    ];
}

// PDF con fuentes estándar, sin enviar información del personal a servicios externos.
function expediente_pdf(array $data): string
{
    $objects=[1=>'<< /Type /Catalog /Pages 2 0 R >>',2=>'',
        3=>'<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding >>',
        4=>'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>'];
    $pages=[];
    $escape=static function(string $text): string {
        $text=preg_replace('/[\x00-\x1F\x7F]/',' ',$text);
        return strtr(iconv('UTF-8','Windows-1252//TRANSLIT',$text),['\\'=>'\\\\','('=>'\\(',')'=>'\\)']);
    };
    $period=$data['desde'].' al '.$data['hasta'].($data['periodo_abierto']?' | Periodo abierto':'');
    foreach ($data['empleados'] as $e) {
        $lines=[];
        $add=static function(string $line) use (&$lines,$escape) {
            foreach (mb_str_split($line,98) as $part) $lines[]=$escape($part);
        };
        $add('Empresa actual · '.$e['empresa_actual'].' | Puesto · '.($e['puesto_actual']?:'Pendiente'));
        $add('Razón social · '.($e['razon_social']?:'Pendiente').' | RFC · '.($e['rfc']?:'Pendiente').' | RP · '.($e['registro_patronal']?:'Pendiente'));
        $add('Departamento · '.$e['departamento'].' | CURP · Pendiente');
        $add('Trabajado '.$e['tiempo_trabajado'].' | Comida '.$e['comida_detectada'].' | Extras '.$e['extras_estimadas'].' | Racha '.$e['racha_dias'].' días');
        $add('Referencia semanal ordinaria '.$data['referencia_ordinaria_h'].' h | Extra '.$data['referencia_extra_h'].' h');
        foreach ($e['avisos'] as $notice) $add('! '.$notice);
        $add('JORNADAS  /  entrada y salida vinculadas');
        foreach ($e['jornadas'] as $j) {
            $add($j['fecha'].'  '.$j['turno'].'  '.$j['estado'].'  '.($j['entrada']??'-').' / '.($j['salida']??'-'));
            if ($j['inicio_conteo'] && $j['entrada']!==$j['inicio_conteo']) $add('  Inicio del conteo '.$j['inicio_conteo']);
            if ($j['inicio_comida'] || $j['fin_comida']) $add('  Comida  '.($j['inicio_comida']??'-').' / '.($j['fin_comida']??'-'));
            if ($j['entrada_extra']) $add('  Extra   '.$j['entrada_extra'].' / '.($j['salida_extra']??'-'));
        }
        $add('ORIGINALES  /  '.count($e['originales']).' marcas archivadas en el periodo');
        foreach ($e['originales'] as $m) {
            $add('#'.$m['folio'].'  '.$m['marca'].'  Tipo '.($m['punch_type']??'-').'  '.($m['terminal_name']?:'Sin terminal').'  '.($m['imported']?'Carga inicial':'Registro SQL'));
            foreach ($m['aclaraciones'] as $c) {
                $add('  #'.$m['folio'].($c['restored']?' Restauración':' Aclaración').' · '.$c['anterior'].' -> '.$c['documentada']);
                $add('  '.$c['registro_utc'].' UTC · '.$c['actor'].' · '.$c['reason']);
            }
        }
        foreach ($data['notas'] as $note) $add($note);
        foreach (array_chunk($lines,48) as $chunk) {
            $number=count($pages)+1;
            $title=$escape(mb_substr($e['pin'].'  '.$e['nombre'],0,69));
            $stream="0.08 0.16 0.26 rg 0 744 612 48 re f 1 1 1 rg BT /B 16 Tf 36 762 Td (Expediente de asistencia) Tj ET\n";
            $stream.="0.08 0.16 0.26 rg BT /B 12 Tf 36 720 Td ($title) Tj ET\n";
            $stream.="BT /C 9 Tf 36 702 Td ($period) Tj 13 TL 0 -21 Td\n";
            foreach ($chunk as $line) $stream.="($line) Tj T*\n";
            $stream.="ET BT /C 9 Tf 36 28 Td (RH  |  ".$data['generado']."  |  Confidencial  |  Pag. $number) Tj ET\n";
            $id=count($objects)+1;
            $pages[]="$id 0 R";
            $objects[$id]='<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /C 3 0 R /B 4 0 R >> >> /Contents '.($id+1).' 0 R >>';
            $objects[$id+1]='<< /Length '.strlen($stream)." >>\nstream\n".$stream."endstream";
        }
    }
    $objects[2]='<< /Type /Pages /Kids ['.implode(' ',$pages).'] /Count '.count($pages).' >>';
    $pdf="%PDF-1.4\n";
    $count=count($objects)+1;
    $xref="xref\n0 $count\n0000000000 65535 f \n";
    foreach ($objects as $id=>$obj) {
        $xref.=sprintf("%010d 00000 n \n",strlen($pdf));
        $pdf.="$id 0 obj\n$obj\nendobj\n";
    }
    return $pdf.$xref."trailer\n<< /Size $count /Root 1 0 R >>\nstartxref\n".strlen($pdf)."\n%%EOF\n";
}
