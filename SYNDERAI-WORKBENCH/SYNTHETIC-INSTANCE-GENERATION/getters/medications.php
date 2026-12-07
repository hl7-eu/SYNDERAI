<?php

// ***
// *** get all random medications for this candidate
// ***
// open medications
$pdat->medications = NULL;
$medicationshandle = @fopen(SYNTHEADIR . "/medications.csv", "r");
$found = array();
$birthmeddropped = 0;
$birthmedunknown = 0;
$dayafterbirth = (new DateTimeImmutable(substr($pdat->birthdate, 0, 10)))->modify('+1 day')->format('Y-m-d');
lognl (1, "...... List of medications for this patient\n");
rewind($medicationshandle);
while (!feof($medicationshandle)) {
  $buffer = fgets($medicationshandle);
  if (strpos($buffer, $candid) !== FALSE) {
    $item = explode(",", $buffer);
    // var_dump($item);exit;
    // take condition if active
    if (strlen(trim($item[1])) === 0 and (strlen(trim($item[5])) > 0)) {
      $rxnorm = trim($item[5]);
      $rxnormDisplayRaw = trim($item[6]);
      // Normalize known invalid/mismatched Synthea CSV RXCUIs before mapping (#134)
      if ($rxnorm === "833036" && stripos($rxnormDisplayRaw, "rivastigmine") !== FALSE) {
        $rxnorm = "725021";
        $rxnormDisplayRaw = "24 HR rivastigmine 0.192 MG/HR Transdermal System";
      } elseif ($rxnorm === "1092710" && stripos($rxnormDisplayRaw, "carbidopa") !== FALSE) {
        $rxnorm = "197444";
        $rxnormDisplayRaw = "carbidopa 25 MG / levodopa 100 MG Oral Tablet";
      }
      // var_dump($cfound);exit;
      $themap = map_concept($rxnorm, "cm-rxnorm-snomed-ct");
      lognl(3, sprintf(
        "......... %-10s %s",
        $rxnorm,
        isset($themap["sourceDisplay"]) ? $themap["sourceDisplay"] : "???" . $rxnormDisplayRaw
      ));
      if ($themap !== NULL) {
        $snomedproperties = get_SNOMED_properties($themap["code"], $rxnormDisplayRaw);
        if ($snomedproperties["code"] !== $themap["code"]) $themap["code"] = $snomedproperties["code"]; // this is a replacement
        $routecode = map_concept($themap["code"], "cm-medication-to-route-of-administration");  // get route code for this medication
        $cfound = [
          "rxnorm" => [
            "code" => $rxnorm,
            "display" => $themap["sourceDisplay"],
          ],
          "snomed" => [
            "code" => $themap["code"],
            "display" => $themap["display"],
            // concept map display when the terminology server could not resolve the code
            "preferredTerm" => strlen($snomedproperties["preferredTerm"]) > 0 ? $snomedproperties["preferredTerm"] : $themap["display"],
          ],
          "activeIngredient" => [
            "code" => $snomedproperties["activeIngredientCode"],
            "display" => $snomedproperties["activeIngredient"]
          ],
          "manufacturedDoseForm" => [
            "code" => $snomedproperties["manufacturedDoseForm"],
            "display" => $snomedproperties["manufacturedDoseFormDisplay"]
          ],
          "routeOfAdministration" => [
            "code" => isset($routecode["code"]) ? $routecode["code"] : "",
            "display" => isset($routecode["display"]) ? $routecode["display"] : ""
          ],
          "start" => substr($item[0], 0, 10),
          "end" => "",
          "encounter" => trim($item[4]),
          "reason" => [
            "code" => trim($item[11]),
            "display" => trim($item[12])
          ],
          "sectionentryslicename" => "medicationStatementOrRequest"
        ];
        lognl(3, "............ " . "SNOMED " . $themap["code"] . " " . $themap["display"]);

      } else {
        lognlsev(1, ERROR, "......... Cannot map RXNORM $rxnorm " . $rxnormDisplayRaw);
        registerMapMissing("......... Cannot map RXNORM $rxnorm " . $rxnormDisplayRaw);
        $cfound = [
          "rxnorm" => [
            "code" => $rxnorm,
            "display" => $rxnormDisplayRaw,
          ],
          "snomed" => [
            "code" => "",
            "display" => "",
            "preferredTerm" => $rxnormDisplayRaw,
          ],
          "activeIngredient" => [
            "code" => "",
            "display" => ""
          ],
          "manufacturedDoseForm" => [
            "code" => "",
            "display" => ""
          ],
          "routeOfAdministration" => [
            "code" => "",
            "display" => ""
          ],
          "start" => substr($item[0], 0, 10),
          "end" => "",
          "reason" => [
            "code" => trim($item[11]),
            "display" => trim($item[12])
          ],
          "sectionentryslicename" => "medicationStatementOrRequest"
        ];
      }

      // Reason display from the terminology (FSN), as for procedures: Synthea's own
      // text can be outdated, e.g. "Chronic obstructive lung disease" for 13645005
      // or "Opioid abuse" for 5602001 (#135)
      if (strlen($cfound["reason"]["code"]) > 0) {
        $reasonproperties = get_SNOMED_properties($cfound["reason"]["code"], $cfound["reason"]["display"]);
        if (strlen($reasonproperties["code"]) > 0 && $reasonproperties["code"] !== $cfound["reason"]["code"])
          $cfound["reason"]["code"] = $reasonproperties["code"];   // replacement of an inactive concept
        if (strlen($reasonproperties["fullySpecifiedName"]) > 0)
          $cfound["reason"]["display"] = $reasonproperties["fullySpecifiedName"];
      }

      // Children's formulations are dropped for adults wherever they start
      // (e.g. loratadine 5 mg chewable since childhood, acetaminophen 160 mg chewable)
      $medtext = $cfound["snomed"]["preferredTerm"] . " " . $rxnormDisplayRaw;
      if ($pdat->age >= 18 && preg_match(PAEDIATRIC_FORMULATION, $medtext) === 1
          && preg_match(PAEDIATRIC_FORMULATION_EXCEPT, $medtext) !== 1) {
        lognlsev(2, WARNING, "......... +++ dropped children's formulation for an adult: " . $cfound["snomed"]["preferredTerm"] .
          " (since " . $cfound["start"] . ")");
        $birthmeddropped++;
        continue;
      }
      // Synthea starts some drugs on the day of birth, sometimes one day before it
      // (UTC shift): keep the drug with an unknown start date; for infants the
      // start is moved to the birthdate
      $atbirth = (strlen($cfound["start"]) > 0 && $cfound["start"] <= $dayafterbirth);
      if ($atbirth && $pdat->age < 1 && $cfound["start"] < $pdat->birthdate) {
        lognlsev(2, WARNING, "......... +++ start " . $cfound["start"] . " before birth moved to birthdate: " . $cfound["snomed"]["preferredTerm"]);
        $cfound["start"] = $pdat->birthdate;
      } elseif ($atbirth && $pdat->age >= 1) {
        lognlsev(2, WARNING, "......... +++ start date at birth (" . $cfound["start"] . ") set to unknown: " . $cfound["snomed"]["preferredTerm"]);
        $cfound["start"] = "";
        $cfound["startUnknown"] = TRUE;
        $birthmedunknown++;
      }

      // using AI: add condition as their displays for appropriate dosage findings
      if (USE_AI) {
        $conditions4ai = "";
        if ($pdat->conditions !== NULL) {
          foreach ($pdat->conditions as $c) {
            $conditions4ai .= " " . $c["code"]["display"] . ",";
          }
        }
        // var_dump($conditions4ai);exit;
        $md5 = md5($pdat->age . $pdat->gender . $cfound["snomed"]["preferredTerm"]);
        $fai = inCACHE('dosage', $md5);
        if ($fai !== FALSE) {
          // is in cache
          lognl(5, "......... MD5: $md5\n");
          $cfound["dosagefsh"] = applyCorrectionsOnAIflawsInFSH($fai);
        } else {
          lognl(3, "............ " . "Inventing appropiate dosage for " . $cfound["snomed"]["preferredTerm"]);
          // not in cache, ask AI if we have a medication as text
          $themed = $cfound["snomed"]["preferredTerm"];
          if (strlen($themed) === 0 && isset($themap["display"]))
            $themed = $themap["display"];
          if (strlen($themed) === 0)
            $themed = $cfound["rxnorm"]["display"];
          $AI = getAIsuggestedMedicationDosage ($pdat->age, $pdat->gender, $conditions4ai, $themed);
          if (isset($AI['text'])) {
            // double check doseQuantity.system is mentioned if doseQuantity.code is present
            if (str_contains($AI['text'], "dosage.doseAndRate.doseQuantity.code")) {
              if (!str_contains($AI['text'], "dosage.doseAndRate.doseQuantity.system"))
                $AI['text'] .= "\n* dosage.doseAndRate.doseQuantity.system = \$ucum";
            }
            $AI['text'] = applyCorrectionsOnAIflawsInFSH($AI['text']);
            // var_dump($AI); exit;
            // echo $AI['text'] . "\n";
            $cfound["dosagefsh"] = $AI['text']; // eliminate any " but add embracing " to dosage.text
            // var_dump($cfound); // exit;
            toCACHE('dosage', $md5, $AI['text']);
          }
        }
        $dosagedisplay = "";
        if (strlen($cfound["dosagefsh"]) > 0 && str_contains($cfound["dosagefsh"], "dosage.text")) {
          foreach (explode("\n", $cfound["dosagefsh"]) as $dl) {
            // evaluate dosage text for human read
            if (substr($dl, 0, 17) === '* dosage.text = "')
              $dosagedisplay = str_replace("\"", "", substr($dl, 17, strlen($dl) - 2)) . "\"";
            if (substr($dosagedisplay, strlen($dosagedisplay) - 1) === '"')
              $dosagedisplay = substr($dosagedisplay, 0, strlen($dosagedisplay) - 1);
          }
          $cfound["dosagedisplay"] = $dosagedisplay;
          lognl(3, "............ " . "Dosage: " . $dosagedisplay);
        }
      } else {
        $cfound["dosagefsh"] = "";
        $cfound["dosagedisplay"] = "";
      }
      if (strlen($cfound["routeOfAdministration"]["display"])> 0) lognl(3, "............ " . "Route: " . $cfound["routeOfAdministration"]["code"] . " " . $cfound["routeOfAdministration"]["display"]);
      // store the overall result in the array
      $found[] = $cfound;
    }
  }
}
fclose($medicationshandle);
if (count($found) === 0) {
  lognlsev (3, WARNING, "......... +++ No medications found\n");
  $pdat->medications = NULL;
} else {
  // store / handle result
  array_multisort(array_column($found, 'start'), SORT_DESC, $found); // sort by date and report
  $pdat->medications = $found;
}

if ($birthmeddropped + $birthmedunknown > 0)
  lognlsev(1, WARNING, "......... medications: $birthmeddropped children's formulation(s) dropped, $birthmedunknown start(s) at birth set to unknown\n");
lognl(1, "......... " . count($found) . " of medications for this patient\n");

?>