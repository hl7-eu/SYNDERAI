<?php

/**
 * Clinical story candidates: birthdates, birthdate matching and the
 * "no clinical date before birth" guard.
 *
 * Background
 *   A clinical story is the timeline of one Synthea patient. The getters copy
 *   its dates verbatim into the generated resources. The demographics patient
 *   it is paired with has a birthdate of its own. Matching used to compare
 *   whole years of age only and accepted candidates 1 to 4 years older than
 *   the patient, so the story's early events (infant immunizations, childhood
 *   conditions, first medications) could fall before the patient's birthdate,
 *   and every age at an event was off by the birthdate gap.
 *   Release 5.0.0 EPS: 357 resources in 164 of 313 bundles dated before birth.
 *
 * Fix
 *   1. Match on the birthdate itself, within a window of days that widens only
 *      when no candidate is found (see MATCH_BIRTHDATE_WINDOWS).
 *   2. The patient takes the candidate's birthdate. Names, address and ECI stay
 *      with the demographics record. Clinical dates stay as Synthea made them,
 *      so the timeline and the document date remain consistent.
 *   3. assertNoClinicalDatesBeforeBirth() counts any remaining violations.
 *   4. Re-runs: a replayed story without a birthdate in patients.csv keeps the
 *      demographics birthdate and is reported (ERROR per patient, summary at
 *      the end), instead of stopping the run. storyInCandidates() tells whether
 *      the story is missing from the Synthea output altogether.
 */


/**
 * Read the Synthea patients.csv and return a map of patient Id => birthdate.
 *
 * Columns are found by their header names (Id, BIRTHDATE), not by position.
 * Keys are UUID strings, so PHP integer key coercion does not apply.
 *
 * @param  string $file  Path to Synthea's patients.csv
 * @return array|null    [ "<uuid>" => "YYYY-MM-DD", ... ] or NULL if unreadable
 */
function loadCandidateBirthdates($file) {
    if (!is_file($file)) return NULL;
    $h = fopen($file, "r");
    if ($h === FALSE) return NULL;
    $header = fgetcsv($h, 0, ",", '"', '\\');
    if ($header === FALSE) { fclose($h); return NULL; }
    $header = array_map(fn($x) => strtoupper(trim($x, " \t\n\r\0\x0B\xEF\xBB\xBF")), $header);
    $ixid   = array_search("ID", $header, TRUE);
    $ixbd   = array_search("BIRTHDATE", $header, TRUE);
    if ($ixid === FALSE or $ixbd === FALSE) { fclose($h); return NULL; }
    $map = array();
    while (($row = fgetcsv($h, 0, ",", '"', '\\')) !== FALSE) {
        if (!isset($row[$ixid], $row[$ixbd])) continue;
        $bd = substr(trim($row[$ixbd]), 0, 10);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $bd)) $map[trim($row[$ixid])] = $bd;
    }
    fclose($h);
    return $map;
}


/**
 * Absolute difference between two ISO dates in days.
 */
function birthdateGapDays($a, $b) {
    $da = new DateTimeImmutable(substr($a, 0, 10), new DateTimeZone("UTC"));
    $db = new DateTimeImmutable(substr($b, 0, 10), new DateTimeZone("UTC"));
    return (int) $da->diff($db)->days;
}


/**
 * Age in completed years on a reference date (default: today).
 */
/*
 * Synthea starts some over-the-counter drugs (aspirin 81 mg, ibuprofen 100 mg,
 * acetaminophen 160 mg chewable) on the day of birth, sometimes one day before
 * it (UTC shift), and keeps children's formulations (loratadine 5 mg chewable)
 * active into adulthood. For adults children's formulations are dropped
 * wherever they start; any other drug started up to one day after birth keeps
 * the drug but loses the start date (see getters/medications.php).
 * Low-dose aspirin is no children's formulation even when chewable.
 */
const PAEDIATRIC_FORMULATION = '/p(a)?ediatric|\bchild|infant|chewable|ibuprofen 100 mg/i';
const PAEDIATRIC_FORMULATION_EXCEPT = '/aspirin|acetylsalicyl/i';

function ageOnDate($birthdate, $refdate = NULL) {
    $b = new DateTimeImmutable(substr($birthdate, 0, 10), new DateTimeZone("UTC"));
    $r = new DateTimeImmutable($refdate === NULL ? "today" : substr($refdate, 0, 10), new DateTimeZone("UTC"));
    return (int) $b->diff($r)->y;
}


/**
 * Count clinical dates that lie before the patient's birthdate.
 *
 * Walks the clinical properties of $pdat and compares every value stored
 * under a date key, plus date-shaped array keys (labobservations is keyed by
 * date). Returns [ count, [ "<path> <date>", ... up to 10 examples ] ].
 *
 * @param  object $pdat
 * @return array
 */
function assertNoClinicalDatesBeforeBirth($pdat) {
    $birth = isset($pdat->birthdate) ? substr($pdat->birthdate, 0, 10) : "";
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $birth)) return [0, []];

    $datekeys = ["start", "end", "date", "onset", "episodestart", "episodeend", "recorded", "effective"];
    $props    = ["conditions", "procedures", "inpatientencounters", "hospitalstays", "medications",
                 "immunizations", "allergiesintolerances", "careplans", "vitalsigns",
                 "labobservations", "pregnancies", "devices"];
    $count    = 0;
    $examples = array();

    $walk = function ($node, $path) use (&$walk, &$count, &$examples, $birth, $datekeys) {
        if (!is_array($node) and !is_object($node)) return;
        foreach ($node as $k => $v) {
            $p = "$path/$k";
            $iskeydate = (is_string($k) && preg_match('/^\d{4}-\d{2}-\d{2}/', $k) === 1);
            if ($iskeydate and substr($k, 0, 10) < $birth) {
                $count++;
                if (count($examples) < 10) $examples[] = "$path [key] $k";
            }
            if (is_string($v) and in_array((string) $k, $datekeys, TRUE)
                and preg_match('/^\d{4}-\d{2}-\d{2}/', $v) and substr($v, 0, 10) < $birth) {
                $count++;
                if (count($examples) < 10) $examples[] = "$p $v";
            }
            if (is_array($v) or is_object($v)) $walk($v, $p);
        }
    };
    foreach ($props as $prop) {
        if (isset($pdat->$prop) and $pdat->$prop !== NULL) $walk($pdat->$prop, $prop);
    }
    return [$count, $examples];
}


/**
 * Is a story ID present in the clinical candidates file (SYNTHEAPATIENTSTRATA)?
 *
 * Used only for the re-run diagnostics. The file is read once, on first use,
 * with its own handle, so the matcher's open handle is not disturbed.
 *
 * @param  string $storyid
 * @return bool
 */
function storyInCandidates($storyid) {
    static $ids = NULL;
    if ($ids === NULL) {
        $ids = array();
        $h = @fopen(SYNTHEAPATIENTSTRATA, "r");
        if ($h !== FALSE) {
            while (($row = fgetcsv($h, 10000, ",", '"', '\\')) !== FALSE) {
                if (isset($row[0])) $ids[trim($row[0])] = TRUE;
            }
            fclose($h);
        }
    }
    return isset($ids[trim($storyid)]);
}
