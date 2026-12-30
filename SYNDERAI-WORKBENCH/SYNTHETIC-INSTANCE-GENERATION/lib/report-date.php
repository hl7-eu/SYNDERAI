<?php

/**
 * Return the report date (Composition.date).
 *
 * The most recent clinical date of the patient: lab observations, conditions,
 * procedures, medications, immunizations, vital signs, allergies/intolerances,
 * care plans, devices and pregnancies (if present). Today if there is no clinical date at all.
 *
 * Only ISO dates and dateTimes are compared, empty dates (unknown start) are
 * ignored; the time of day of the latest value is kept. No clinical date of the bundle may lie after the report date (#183).
 */

function evaluateReportDate($pdat) {

    $dates = array();
    $add = function ($values) use (&$dates) {
        foreach ($values as $v) {
            $v = trim((string) $v);
            // keep the time of day (a lab result at 05:51 must not postdate a
            // report date of 00:00 the same day); "YYYY-MM-DD" sorts before
            // "YYYY-MM-DDThh:mm:ssZ" of the same day
            if (preg_match('/^\d{4}-\d{2}-\d{2}(T[\d:.]+(Z|[+-]\d{2}:\d{2})?)?$/', $v)) $dates[] = $v;
        }
    };
    $col = function ($list, ...$keys) use ($add) {
        if (!isset($list) || !is_array($list) || count($list) === 0) return;
        foreach ($keys as $k) $add(array_column($list, $k));
    };

    if (isset($pdat->labobservations) && is_array($pdat->labobservations))
        $add(array_keys($pdat->labobservations));
    $col($pdat->conditions    ?? NULL, 'start', 'end');
    $col($pdat->procedures    ?? NULL, 'date');
    $col($pdat->medications   ?? NULL, 'start', 'end');
    $col($pdat->immunizations ?? NULL, 'date');
    $col($pdat->allergies     ?? NULL, 'start', 'end');
    $col($pdat->careplans     ?? NULL, 'start', 'end');
    $col($pdat->devices       ?? NULL, 'start');
    if (isset($pdat->vitalsigns) && is_array($pdat->vitalsigns))
        $add(array_keys($pdat->vitalsigns));               // keyed by measurement date
    if (isset($pdat->childbirthslastdate)) $add([$pdat->childbirthslastdate]);
    if (isset($pdat->pregnancysince))      $add([$pdat->pregnancysince]);
    if (isset($pdat->vitalsignslastdate))
        $add([$pdat->vitalsignslastdate]);

    if (count($dates) === 0)
        return gmdate('Y-m-d\TH:i:s\Z');   // UTC, not local time with "Z" (#186)
    else
        return max($dates);
}
