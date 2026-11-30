<?php
declare(strict_types=1);

function calendar_mexico_dates(int $year): array
{
    $dates = [];
    $add = static function (string $date, string $name, bool $mandatory) use (&$dates): void {
        $dates[$date] = ['fecha' => $date, 'nombre' => $name, 'no_laborable' => $mandatory, 'predefinido' => true];
    };
    foreach (['01-01' => 'Año Nuevo', '05-01' => 'Día del Trabajo', '09-16' => 'Independencia de México',
        '12-25' => 'Navidad'] as $day => $name) {
        $add(sprintf('%04d-%s', $year, $day), $name, true);
    }
    foreach ([2 => ['first', 'Constitución mexicana'], 3 => ['third', 'Natalicio de Benito Juárez'],
        11 => ['third', 'Revolución mexicana']] as $month => [$ordinal, $name]) {
        $first = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
        $add($first->modify($ordinal . ' monday of this month')->format('Y-m-d'), $name, true);
    }
    if ($year >= 2024 && ($year - 2024) % 6 === 0) {
        $add($year . '-10-01', 'Transmisión del Poder Ejecutivo Federal', true);
    } elseif ($year >= 1970 && $year <= 2018 && (2018 - $year) % 6 === 0) {
        $add($year . '-12-01', 'Transmisión del Poder Ejecutivo Federal', true);
    }
    // Cálculo gregoriano de Pascua (Meeus/Jones/Butcher).
    $golden = $year % 19;
    $century = intdiv($year, 100);
    $yearInCentury = $year % 100;
    $correction = intdiv($century - intdiv($century + 8, 25) + 1, 3);
    $moon = (19 * $golden + $century - intdiv($century, 4) - $correction + 15) % 30;
    $weekday = (32 + 2 * ($century % 4) + 2 * intdiv($yearInCentury, 4) - $moon - ($yearInCentury % 4)) % 7;
    $offset = $moon + $weekday - 7 * intdiv($golden + 11 * $moon + 22 * $weekday, 451) + 114;
    $easter = new DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, intdiv($offset, 31), $offset % 31 + 1));
    $festivities = [
        '01-06' => 'Día de Reyes', '02-14' => 'Día del Amor y la Amistad', '04-30' => 'Día de la Niñez',
        '05-05' => 'Batalla de Puebla', '05-10' => 'Día de las Madres', '05-15' => 'Día del Maestro',
        '09-15' => 'Grito de Independencia', '11-01' => 'Todos los Santos', '11-02' => 'Día de Muertos',
        '12-12' => 'Día de la Virgen de Guadalupe', '12-24' => 'Nochebuena', '12-31' => 'Fin de año',
        $easter->modify('-3 days')->format('m-d') => 'Jueves Santo',
        $easter->modify('-2 days')->format('m-d') => 'Viernes Santo',
    ];
    foreach ($festivities as $day => $name) {
        $date = sprintf('%04d-%s', $year, $day);
        if (!isset($dates[$date])) {
            $add($date, $name, false);
        }
    }
    ksort($dates);
    return $dates;
}
