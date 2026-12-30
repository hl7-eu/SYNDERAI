<?php

/*
 * Pregnancy and childbirth information for the EPS section "Pregnancy History".
 *
 * Read directly from the Synthea files and not from $pdat->procedures and
 * $pdat->conditions: the first holds one entry per code, so several births
 * would count as one, and the second holds disorders only, whereas
 * "Normal pregnancy" is a finding.
 *
 * Populates
 *   $pdat->childbirths          number of births, -1 if none is recorded
 *   $pdat->childbirthslastdate  date of the last birth, NULL if none
 *   $pdat->pregnancy            1 if currently pregnant, otherwise -1 (unknown, no entry)
 *   $pdat->pregnancysince       start date of the current pregnancy, NULL if none
 */

$pdat->childbirths = -1;
$pdat->childbirthslastdate = NULL;
$pdat->pregnancy = -1;
$pdat->pregnancysince = NULL;

if ($pdat->gender === "female") {

  // procedures with which the Synthea module pregnancy.json ends a pregnancy with a birth
  $BIRTHPROCEDURES = [
    "236973005",  // Delivery procedure
    "11466000",   // Cesarean section
    "386216000",  // Human parturition, function: normal birth in stories built before 2026-12
    "367494004"   // Premature birth of newborn: premature birth in stories built before 2026-12
  ];
  $PREGNANCYCONDITIONS = [
    "72892002",   // Normal pregnancy
    "47200007",   // High risk pregnancy
    "79586000"    // Tubal pregnancy
  ];

  $births = array();  // encounter id => date, there is one birth per encounter
  $handle = fopen(
    is_file(SYNTHEADIR . "/procedures/$candid") ?
      SYNTHEADIR . "/procedures/$candid" :
      SYNTHEADIR . "/procedures.csv",
    "r"
  );
  while (($item = fgetcsv($handle, 10000, ",", '"', '\\')) !== FALSE)
    if (isset($item[5]) && $item[2] === $candid && in_array(trim($item[5]), $BIRTHPROCEDURES, TRUE))
      $births[trim($item[3])] = substr($item[0], 0, 10);
  fclose($handle);
  if (count($births) > 0) {
    $pdat->childbirths = count($births);
    $pdat->childbirthslastdate = max($births);
  }

  // a pregnancy without an end that started within the last 300 days
  $earliest = date('Y-m-d', strtotime('-300 days'));
  $handle = fopen(
    is_file(SYNTHEADIR . "/conditions/$candid") ?
      SYNTHEADIR . "/conditions/$candid" :
      SYNTHEADIR . "/conditions.csv",
    "r"
  );
  while (($item = fgetcsv($handle, 10000, ",", '"', '\\')) !== FALSE)
    if (isset($item[5]) && $item[2] === $candid && in_array(trim($item[5]), $PREGNANCYCONDITIONS, TRUE)
        && strlen(trim($item[1])) === 0 && substr($item[0], 0, 10) >= $earliest) {
      $pdat->pregnancy = 1;
      $pdat->pregnancysince = substr($item[0], 0, 10);
    }
  fclose($handle);
}

lognl(3, "......... Pregnancy Information: births=$pdat->childbirths, currently pregnant=$pdat->pregnancy \n");

?>
