<?php

// prepare Pregnancy History, see getters/pregnancies.php for the data

$FSHpregnan = "";
$HTMLpregnan = "";
$pdat->pregnancyentries = array();

if ($pdat->pregnancy === 1) {
  $pregnaninstanceid = uuid();
  list($tmpfsh, $tmphtml, $tmphead, $pregnaninstance) =
    twigit([
      "instanceid" => $pregnaninstanceid,
      "patient" => $pdat,
      "pregnant" => 1,
      "effective" => $pdat->pregnancysince
    ], "observation-pregnancy-status-eps");
  $FSHpregnan .= $tmpfsh;
  $HTMLpregnan .= $tmphtml;
  $pdat->pregnancyentries[] = [
    'id' => $pregnaninstanceid,
    'instance' => $pregnaninstance,
    "bundleentryslicename" => "observation-pregnancy-status",
    "sectionentryslicename" => "pregnancyStatus"
  ];
}

if ($pdat->childbirths > 0) {
  $pregnaninstanceid = uuid();
  list($tmpfsh, $tmphtml, $tmphead, $pregnaninstance) =
    twigit([
      "instanceid" => $pregnaninstanceid,
      "patient" => $pdat,
      "pregnancy" => [
        "code" => "11640-0",
        "system" => "\$loinc",
        "display" => "[#] Births total",
        "effective" => $pdat->childbirthslastdate,  // the count holds since the last birth
        "value" => $pdat->childbirths
      ]
    ], "observation-pregnancy-outcome-eps");
  $FSHpregnan .= $tmpfsh;
  $HTMLpregnan .= $tmphtml;
  $pdat->pregnancyentries[] = [
    'id' => $pregnaninstanceid,
    'instance' => $pregnaninstance,
    "bundleentryslicename" => "observation-pregnancy-outcome",
    "sectionentryslicename" => "pregnancyOutcome"
  ];
}

// non-mandatory section
if (count($pdat->pregnancyentries) > 0) {
  $sections['sectionPregnancyHx'] = [
    'title' => 'Pregnancy History',
    'code' => '$loinc#10162-6',
    'display' => "History of pregnancies Narrative",
    'text' => "<table class='hl7__ips'><tr><th>Pregnancy</th><th>Date</th><th>Value</th></tr>$HTMLpregnan</table>",
    'entries' => $pdat->pregnancyentries,
    'fsh' => $FSHpregnan
  ];
}

?>
