<?php

/**
 * Therapeutic reference ranges that depend on the medication list (#150).
 *
 * Background
 *   The reference range of a lab value comes from the AI and the cache, keyed
 *   on LOINC, unit, age band and sex. For the INR (LOINC 6301-6) that is the
 *   population interval of about 0.9 to 1.2. Under a vitamin K antagonist the
 *   target is 2.0 to 3.0, so a well-controlled value got a false H flag.
 *   LAB 5.0.0 had 18 such flags. The medication list is not loaded for LAB
 *   (and the medications getter keeps only orders still active today), so the
 *   range could not see the anticoagulation.
 *
 * Rule
 *   INR measured while a vitamin K antagonist order of the clinical story is
 *   active (START <= lab date <= STOP, STOP empty = ongoing): range 2.0 to 3.0
 *   with referenceRange.type "therapeutic". The template derives no H/L flag
 *   from a therapeutic range. Otherwise the AI range applies as before.
 *   DOACs and heparins are not covered: they have no INR target.
 *
 * Data
 *   One pass over SYNTHEADIR/medications.csv on first use, keeping only VKA
 *   rows, so runs without an INR never read the file.
 */

const VKA_PATTERN = '/warfarin|phenprocoumon|acenocoumarol|coumadin|marcoumar|sintrom/i';
const INR_LOINC   = '6301-6';

/**
 * VKA order periods of one Synthea patient.
 *
 * @param  string $storyid  Synthea patient Id (the clinical story)
 * @return array            [ ["start" => "YYYY-MM-DD", "stop" => "YYYY-MM-DD"|""], ... ]
 */
function vkaPeriods($storyid) {
    static $map = NULL;
    if ($map === NULL) {
        $map = array();
        $file = SYNTHEADIR . "/medications.csv";
        $h = @fopen($file, "r");
        if ($h === FALSE) {
            lognlsev(1, WARNING, "... +++ $file not readable, no therapeutic INR ranges in this run\n");
            return array();
        }
        $header = fgetcsv($h, 0, ",", '"', '\\');
        $header = array_map(fn($x) => strtoupper(trim($x, " \t\n\r\0\x0B\xEF\xBB\xBF")), $header ?: array());
        $ixs = array_search("START", $header, TRUE);
        $ixe = array_search("STOP", $header, TRUE);
        $ixp = array_search("PATIENT", $header, TRUE);
        $ixd = array_search("DESCRIPTION", $header, TRUE);
        if ($ixs === FALSE or $ixe === FALSE or $ixp === FALSE or $ixd === FALSE) {
            fclose($h);
            lognlsev(1, WARNING, "... +++ $file lacks START/STOP/PATIENT/DESCRIPTION, no therapeutic INR ranges in this run\n");
            return array();
        }
        // cheap pre-filter on the raw line, CSV parsing only for VKA rows
        while (($line = fgets($h)) !== FALSE) {
            if (!preg_match(VKA_PATTERN, $line)) continue;
            $row = str_getcsv($line, ",", '"', '\\');
            if (!isset($row[$ixd]) or !preg_match(VKA_PATTERN, $row[$ixd])) continue;
            $map[trim($row[$ixp])][] = [
                "start" => substr(trim($row[$ixs]), 0, 10),
                "stop"  => substr(trim($row[$ixe]), 0, 10)
            ];
        }
        fclose($h);
        lognlsev(1, SUCCESS, "... vitamin K antagonist orders loaded for " . count($map) . " clinical stories\n");
    }
    return $map[trim((string) $storyid)] ?? array();
}

/**
 * Is a VKA order of this story active on the given date?
 */
function onVkaAt($storyid, $date) {
    $d = substr((string) $date, 0, 10);
    if ($storyid === NULL or $storyid === "" or $d === "") return FALSE;
    foreach (vkaPeriods($storyid) as $p)
        if ($p["start"] !== "" and $p["start"] <= $d and ($p["stop"] === "" or $d <= $p["stop"]))
            return TRUE;
    return FALSE;
}

/**
 * Medication-dependent reference range, or NULL when the regular AI/cache
 * range applies. The result has the same shape as a normalised AI range.
 *
 * @param string      $loinc    LOINC code of the observation
 * @param string      $unit     unit of the value (kept, so the unit guard passes)
 * @param string|null $storyid  Synthea patient Id ($pdat->match)
 * @param string      $date     lab date
 */
function therapeuticReferenceRange($loinc, $unit, $storyid, $date) {
    if ($loinc !== INR_LOINC) return NULL;
    if (!onVkaAt($storyid, $date)) return NULL;
    return [
        "low"     => 2.0,
        "high"    => 3.0,
        "unit"    => $unit,
        "display" => "INR target range on vitamin K antagonist",
        "text"    => NULL,
        "type"    => "therapeutic"
    ];
}
