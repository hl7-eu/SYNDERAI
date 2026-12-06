<?php
/**
 * SynderAI v7 — Synthetic Patient Data Generator
 *
 * This is the main entry-point script for the SynderAI platform. It generates
 * synthetic, standards-compliant healthcare example files (FHIR Shorthand/FSH)
 * for one or more European health document artifact types from a pool of
 * pre-generated synthetic patients and clinical stories.
 *
 * ============================================================================
 * OVERVIEW
 * ============================================================================
 *
 * The script runs in three sequential phases:
 *
 *   Phase 0 — Setup & pre-compilation
 *     - Parse CLI options and apply run-time overrides
 *     - Load the patient demographics list (up to 25k+ entries)
 *     - Randomly downsample to $SELCOUNT patients (default 50)
 *     - Load mapping tables, encounter filters, and reference data
 *     - Optionally import manually crafted ISH files as additional HDR patients
 *     - Initialise the statistics output file
 *
 *   Phase I — Per-patient FSH generation
 *     For each patient in the list:
 *     a. Match a stratified clinical story (by birthdate within a widening
 *        window of days, and gender); the patient takes the story's birthdate
 *        from the 25k+ clinical-candidates pool, or replay a stored match
 *        when --rerun is used.
 *     b. Conditionally load clinical data components (conditions, medications,
 *        immunisations, procedures, allergies, care plans, vital signs,
 *        pregnancies, lab observations, devices, inpatient encounters).
 *     c. Amalgamate consecutive inpatient encounters into hospital stays and
 *        synthesise ISH discharge definitions for HDR artifacts.
 *     d. Locate the geographically nearest primary-care facility and hospital.
 *     e. Call emitFSH() for every requested artifact type and write FSH files
 *        to the output directory, or emitCDA if CDA is the output artifact
 *     f. Append a statistics record to the CSV stats file.
 *
 *   Phase II — Post-processing
 *     For each artifact type with a corresponding synderai-make-fhir.sh <ARTIFACT> 
 *     shell script, convert the emitted FSH files to FHIR JSON/XML by running that
 *     script via liveExecuteCommand().
 *
 * ============================================================================
 * SUPPORTED ARTIFACT TYPES
 * ============================================================================
 *
 *   HL7 Europe
 *   ----------
 *   EPS  — European Patient Summary (IPS-compliant), with Care Plans
 *          and randomly interspersed Clinical Research Study Data - FHIR
 *   LAB  — EU Laboratory Report (one FSH file per lab date) - FHIR
 *   HDR  — Hospital Discharge Report - FHIR
 * 
 *   HL7 Affiliates
 *   --------------
 *   AZ   - Acute Care, The Netherlands - CDA
 * 
 *   Projects
 *   --------
 *   PHX1 - PHOENIX Common Cancer Model, use case 1: prostate cancer
 *   MII1 - Medical Informatics Initiative / NUM, use case 1....
 *
 * ============================================================================
 * CLI OPTIONS
 * ============================================================================
 *
 *   --patient  <eci>         Process only the patient with this ECI.
 *                             May be repeated for multiple patients.
 *   --countries <cc>[,<cc>]  Comma-separated list of ISO 3166-1 alpha-2
 *                             country codes; restricts input to those countries.
 *   --count    <n>            Number of patients to process (default: 50).
 *   --artifacts <a>[,<a>]    Comma-separated artifact types to generate
 *                             (e.g. EPS,LAB,HDR). Required; script exits
 *                             without this option.
 *   --ish                    Also process manually crafted *.hdr.ish files
 *                             from the ish-input/ directory (HDR only).
 *   --rerun    <file>        Re-run using patient ECIs and story IDs from a
 *                             previously generated statistics CSV file.
 *                             Looks in the current directory first, then in
 *                             STATSDIR if not found.
 *   --nopost                 Prevents from running post-processing (only emits FSH)
 *   --novalidate             Post-processing runs SUSHI only, no validation
 *   --help                   Shows this page
 *
 * ============================================================================
 * KEY INPUT FILES (defined via constants in constants.php)
 * ============================================================================
 *
 *   SYNTHETICDATA European demographics,
 *   e.g. 25_tipster_eu_demographics_31k_202509
 *     Tab-separated synthetic EU patient demographics.
 *     Columns: language, given, family, gender, birthdate, age, eci,
 *              countrycode, street, housenumber, additional, city, postcode,
 *              country, phone, latitude, longitude
 *
 *   SYNTHETICDATA clinical candidates from Synthea,
 *   e.g. 25_tipster_clinicalcandidates_41k_202509
 *     Comma-separated clinical story candidates used for stratified matching.
 *     Col 0: candidate ID, Col 1: age, Col 2: gender (M/F)
 *   This file allows to select a generated clinical story from Synthea based on the stratum and
 *   associate it with a European citizen record to be used for demographics instead
 *   the Synthea based one.
 *
 *   SYNTHEADIR/<resource>.csv
 *     Synthea-generated clinical CSV files:
 *     encounters, conditions, procedures, immunizations, medications,
 *     allergies, supplies, careplans, imaging_studies, devices
 *
 *   ish-input/*.hdr.ish  (optional, requires --ish flag)
 *     Manually crafted HDR ISH definition files.
 *
 * ============================================================================
 * KEY OUTPUT FILES
 * ============================================================================
 *
 *   FSHOUTPUTDIR/<ARTIFACT>/__<eci>-<type>-example[-n-date].fsh
 *     FHIR Shorthand source files, one per patient per artifact (LAB: one per
 *     lab result date).
 *
 *   STATSDIR/STATSFILE-<YYYYMMDD-HHmm>.csv
 *     Per-run statistics file. Columns:
 *     gender;age;country;eci;storyid;lat;long;name;<ARTIFACT1>;<ARTIFACT2>;...
 *
 * ============================================================================
 * COMPONENT MAP  ($COMPONENTS)
 * ============================================================================
 *
 * Controls which data getters are loaded per artifact. Populated before
 * Phase I and consumed by includeConditionally() to avoid loading unused data.
 *
 * ============================================================================
 * GLOBAL VARIABLES
 * ============================================================================
 *
 *   $STARTTIMER                int     Unix timestamp at script start (for elapsed-time logging)
 *   $SELPATIENT                array   ECIs to process; empty = no filter
 *   $SELCOUNT                  int     Max patients to process (default: 50)
 *   $SELCOUNTRIES              array|null  Country codes to filter by; NULL = all
 *   $ARTIFACTS                 array|null  Artifact types requested on this run
 *   $PROCESSISH                bool    TRUE if --ish was passed
 *   $SELRERUN                  string  Path to stats file for --rerun
 *   $ISARERUN                  bool    TRUE when operating in re-run mode
 *   $STORYFOR                  array   Maps ECI => storyid for re-runs
 *   $COMPONENTS                array   Artifact → required component names map
 *   $PATIENTS                  array   Working patient list
 *   $SYNTHETICPROVIDERS        array   Loaded by getters/providers.php
 *   $CLINICALPROCEDUREENCOUNTERS array Loaded by getters/encounters.php
 *   $INPATIENTENCOUNTERS       array   Loaded by getters/encounters.php
 *   $THESTATSFILE              string  Path to the current run's stats CSV
 *   $TOTALEXAMPLEFILES         int     Running total of FSH files emitted
 *
 * ============================================================================
 * FUNCTION INDEX
 * ============================================================================
 *
 *   emitFSH($pdat, $thisartifact)      — generate FSH for one patient/artifact
 *   emitCDA($pdat, $thisartifact)      — generate CDA for one patient/artifact
 *   liveExecuteCommand($cmd)           — run a shell command with live output
 *   parseCLiOptions($shortOpts, $longOpts) — parse & validate CLI arguments
 *
 *
 * ============================================================================
 * EXTERNAL DEPENDENCIES
 * ============================================================================
 *
 *   constants.php          — all path, OID, and configuration constants
 *   lib/common-utils.php   — string helpers, logging, UUID, country normalisation
 *   lib/ai-utils.php       — OpenAI/Claude AI generation functions
 *   lib/proximity-utils.php — nearest-provider geospatial search
 *   lib/eci.php            — European Citizen Identifier generation
 *   lib/cache.php          — file-based key/value cache
 *   lib/snomed.php         — SNOMED CT concept property lookup
 *   lib/loinc.php          — LOINC concept property lookup
 *   lib/ish-parser.php     — ISH file parser
 *   lib/clinical-story-matcher.php — clinical story pre-selection helpers
 *   lib/bsn.php            — Dutch BSN utilities
 *   lib/filter-and-adapt-conditions.php — filter and adapt conditions for patient summaries
 *   lib/report-date.php    - evaluates the report date based on clinical findings
 *   twig/mstwiggy.php      — Twig template engine interface (twigit())
 *   config.php             — run-time configuration (AI keys, paths, flags)
 *   getters/*.php          — per-component data loaders (conditions, meds, etc.)
 *   sections/*.php         — per-section FSH/HTML assemblers
 */


// ============================================================================
// INITIALISATION
// ============================================================================

/*
 * Versioning: every change to this script bumps the version.
 *   MINOR (7.x.0) for new or changed behaviour, PATCH (7.x.y) for fixes only;
 *   $THISSCRIPTYEARMONTH is set to the month of the change.
 *
 * 7.7.2 (2026-12)
 *   - Report date (Composition.date) also covers vital signs, allergies/intolerances,
 *     care plans and devices (#183)
 *   - Synthetic intolerance 1343356001 gets an unknown onset instead of the run date (#183)
 *
 * 7.7.1 (2026-12)
 *   - AI dosage FSH: extension rules without an extension url are dropped
 *     (SUSHI: doseQuantity.extension.url minimum cardinality 1) (lib/ai-utils.php)
 *
 * 7.7.0 (2026-12)
 *   - Medications that Synthea starts on the day of birth: children's
 *     formulations are dropped for adults, other drugs keep an unknown start
 *     (data-absent-reason) instead of the birthdate
 *   - New option --novalidate: post-processing runs SUSHI only
 *     (SYNDERAI_NOVALIDATE=1 for synderai-make-fhir.sh)
 *
 * 7.6.1 (2026-12)
 *   - Procedures that belong to the other sex are dropped (mammography or
 *     pregnancy counselling in male stories, prostate items in female ones)
 *
 * 7.6.0 (2026-12)
 *   - Story matching by birthdate window, patient takes the story's birthdate;
 *     guard against clinical dates before birth; re-run fallback (#173)
 *   - Countries without provider data are dropped at load instead of being
 *     relocated to Germany (#175)
 *   - SNOMED codes unknown to the terminology server are kept (#174, lib)
 *   - Restored after overwrite: no blanket inpatient preselection for HDR,
 *     'procedures' in AZ components, HDR log severities, LAB annotation text
 */
$THISSCRIPTVERSION = "7.7.2";
$THISSCRIPTYEARMONTH = "2026-12";

/** Raise PHP memory limit to accommodate large CSV datasets and Twig caches. */
ini_set('memory_limit', '10G');

/** Set timezone explicitly to avoid ambiguous date/time offsets in output. */
date_default_timezone_set('Europe/Berlin');

/* CONSTANTS */
include_once("../CONSTANTS/constants.php");

/* GENERAL SYNDERAI INCLUDES */
include_once("lib/common-utils.php");
include_once("lib/ai-utils.php");
include_once("lib/proximity-utils.php");
include_once("lib/eci.php");
include_once("lib/cache.php");
include_once("lib/snomed.php");
include_once("lib/loinc.php");
include_once("lib/atc.php");
include_once("lib/ish-parser.php");
include_once("lib/hdr-vitalsigns.php");
include_once("lib/clinical-story-matcher.php");
include_once("lib/candidate-birthdates.php");
include_once("lib/sex-specific.php");
include_once("lib/bsn.php");
include_once("lib/filter-and-adapt-conditions.php");
include_once("lib/report-date.php");
include_once("lib/terminology-cache.php");

/* TWIG parts ( new style FSH and HTML Generation ) */
include_once("twig/mstwiggy.php");

/** Record script start time for elapsed-time logging via logmeterinit(). */
$STARTTIMER = time();

// ============================================================================
// CLI OPTION DEFAULTS
// ============================================================================

/** @var array $SELPATIENT  ECIs to restrict processing to. Empty = no filter. */
$SELPATIENT = array();

/** @var int $SELCOUNT  Maximum number of patients to process in this run. */
$SELCOUNT = 50;

/** @var array|null $SELCOUNTRIES  ISO 3166-1 alpha-2 country codes to filter
 *  by, or NULL meaning all countries are accepted. */
$SELCOUNTRIES = NULL;

/** @var array|null $ARTIFACTS  Artifact type codes requested for this run
 *  (e.g. ['EPS','LAB']). NULL until populated by --artifacts; script exits
 *  immediately if it remains NULL after CLI parsing. */
$ARTIFACTS = NULL;

/** @var bool $PROCESSISH  When TRUE, manually crafted *.hdr.ish files in
 *  ish-input/ are parsed and their patients prepended to the patient list.
 *  Only effective when HDR is in $ARTIFACTS. */
$PROCESSISH = FALSE;

/** @var string $SELRERUN  Resolved file path of the statistics file to replay,
 *  or an empty string when --rerun was not supplied. */
$SELRERUN = "";

/** @var bool $ISARERUN  TRUE when operating in re-run mode (--rerun used and
 *  the statistics file was successfully loaded). */
$ISARERUN = FALSE;

/** @var array $STORYFOR  Maps ECI (string) => storyid (string) for re-runs,
 *  populated from the statistics CSV when $ISARERUN is TRUE. */
$STORYFOR = array();

/**
 * @var bool $PERFORMPOSTPROCESSING default TRUE
 * post processing TRUE - FALSE
 *   FHIR: sushi + validate + concert xml/json - or only emit FSH
 *   CDA:  no effect yet, maybe validate in the future
 */
$PERFORMPOSTPROCESSING = TRUE;

/**
 * @var bool $PERFORMVALIDATION default TRUE
 * FALSE (--novalidate): post-processing runs SUSHI only; passed to
 * synderai-make-fhir.sh as environment variable SYNDERAI_NOVALIDATE=1
 */
$PERFORMVALIDATION = TRUE;

/* Announce the script version */
lognl(1, "SYNDERAI $THISSCRIPTVERSION as of $THISSCRIPTYEARMONTH");


// ============================================================================
// CLI PARSING
// Supported long options:
//   --patient   <eci>          ECI of a specific patient to process
//   --countries <cc>[,<cc>]    Comma-separated country codes
//   --count     <n>            Number of patients (integer)
//   --artifacts <a>[,<a>]      Comma-separated artifact types (EPS, LAB, HDR)
//   --ish                      Enable ISH file import (flag, no value)
//   --rerun     <file>         Path to statistics file for a re-run
//   --nopost                   Prevents post-processing (only emits FSH)
//   --novalidate               Post-processing runs SUSHI only, no validation
//   --help                     Help page
// ============================================================================

$longOpts = array(
    "patient:",     // required value: ECI of a specific patient
    "countries:",   // required value: comma-separated country codes
    "count:",       // required value: integer patient count
    "artifacts:",   // required value: comma-separated artifact type codes
    "ish",          // flag: also process manually crafted HDR ISH files
    "rerun:",       // required value: path to statistics file for a re-run
    "nopost",       // flag: prevents post-processing (only emits FSH)
    "novalidate",   // flag: post-processing without validation (SUSHI only)
    "help",         // flag: show help page and exit
);

try {
    $options = parseCLiOptions("", $longOpts);
} catch (\InvalidArgumentException $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . PHP_EOL);
    exit(1);
} catch (\RuntimeException $e) {
    fwrite(STDERR, 'Fatal: ' . $e->getMessage() . PHP_EOL);
    exit(2);
}

foreach ($options as $opt => $val) {

    if ($opt === 'patient') {
        // Accept one or more --patient options; each adds one ECI to the filter list
        if (isset($val) && !empty($val))
            $SELPATIENT[] = $val;

    } elseif ($opt === 'count') {
        // Override the default patient count; value must be a valid integer
        // and must be ge zero
        if (isset($val) && is_int(0 + $val))
            $SELCOUNT = $val < 0 ? 0 : $val;

    } elseif ($opt === 'countries') {
        // Parse a comma-separated list of country codes; normalise to upper case
        if (isset($val) && !empty($val)) {
            $clist = explode(',', $val);
            if (is_array($clist)) {
                $SELCOUNTRIES = array();
                foreach ($clist as $c)
                    $SELCOUNTRIES[] = strtoupper(trim($c));
            }
        }

    } elseif ($opt === 'artifacts') {
        // Parse a comma-separated list of artifact types; normalise to upper case
        if (isset($val) && !empty($val)) {
            $alist = explode(',', $val);
            if (is_array($alist)) {
                $ARTIFACTS = array();
                foreach ($alist as $a)
                    $ARTIFACTS[] = strtoupper(trim($a));
            }
        }

    } elseif ($opt === 'ish') {
        $PROCESSISH = TRUE;
    } elseif ($opt === 'nopost') {
        $PERFORMPOSTPROCESSING = FALSE;
    } elseif ($opt === 'novalidate') {
        $PERFORMVALIDATION = FALSE;
    } elseif ($opt === 'rerun') {
        // Resolve the statistics file path: check current directory first,
        // then STATSDIR. Load all ECI/storyid pairs if the file is found.
        if (isset($val) && !empty($val)) {
            $SELRERUN = $val;
            $SELRERUN = (is_file($SELRERUN))
                ? $SELRERUN
                : ((is_file(STATSDIR . $SELRERUN)) ? (STATSDIR . $SELRERUN) : $SELRERUN);

            if (is_file($SELRERUN)) {
                $ISARERUN = TRUE;
                $patienthandle = fopen($SELRERUN, "r");
                while (($csvline = fgetcsv($patienthandle, NULL, ";", '"', '\\')) !== FALSE) {
                    if (count($csvline) === 0 or startsWith($csvline[0], "#")) continue;
                    if (count($csvline) < 9)
                        lognlsev (2, WARNING, "... re-run file $SELRERUN is malformed.");
                    // var_dump($csvline);
                    $ceci = $csvline[3];  // ECI is in column 3
                    $stid = $csvline[4];  // story ID is in column 4
                    // Only import rows whose ECI matches the expected format (XXXX-XXXXXX-D)
                    if (preg_match('/^\d{4}-\d{6}-\d$/', $ceci)) {
                        $SELPATIENT[]    = $ceci;
                        $STORYFOR[$ceci] = $stid;
                    }
                }
                if (count($STORYFOR) === 0) {
                    lognlsev(1, ERROR, "... +++ statistics file $SELRERUN seems to be empty, running with defaults!\n");
                    $ISARERUN = FALSE;
                }
            } else {
                lognlsev(1, ERROR, "... +++ statistics file $SELRERUN not found, running with defaults!\n");
                $ISARERUN = FALSE;
            }
        }
    } elseif ($opt === 'help') {
        echo <<<HELP
SYNDERAI command line options
    --patient  <eci>         Process only the patient with this ECI.
                              May be repeated for multiple patients.
    --countries <cc>[,<cc>]  Comma-separated list of ISO 3166-1 alpha-2
                              country codes; restricts input to those countries.
    --count    <n>            Number of patients to process (default: 50).
    --artifacts <a>[,<a>]    Comma-separated artifact types to generate
                              (e.g. EPS,LAB,HDR). Required; script exits
                              without this option.
    --ish                    Also process manually crafted *.hdr.ish files
                              from the ish-input/ directory (HDR only).
    --rerun    <file>        Re-run using patient ECIs and story IDs from a
                              previously generated statistics CSV file.
                              Looks in the current directory first, then in
                              STATSDIR if not found.
    --nopost                 Prevents post-processing (only emits FSH)
    --novalidate             Post-processing runs SUSHI only, no validation
    --help                   Shows this page

HELP;
        exit;
    }
}

/* --artifacts is mandatory — exit immediately if not provided */
if ($ARTIFACTS === NULL) {
    lognlsev(1, ERROR, "... +++ No artifacts to generate specified (I'm ready!)\n");
    lognlsev(1, ERROR, "... +++ Use CLI --artifacts to specify one or more artifacts to process...\n");
    exit;
}

// ============================================================================
// COMPONENT MAP
// Maps each artifact type to the list of data components it requires.
// Used by includeConditionally() to load only the getters that are needed.
// ============================================================================

/** @var array $COMPONENTS  Artifact type => list of required component names. */
$COMPONENTS["EPS"] = [
    'encounters',
    'conditions',
    'medications',
    'immunizations',
    'procedures',
    'allergiesintolerances',
    'careplans',
    'vitalsigns',
    'pregnancies',
    'devices',
    'recentlabresults',
    'inpatientencounters'
];
$COMPONENTS["LAB"] = [
    'labresults',
    'annotations',
    'conditions'
];
$COMPONENTS["HDR"] = [
    'conditions',
    'procedures',
    'medications',
    'vitalsigns',
    'recentlabresults',
    'encounters',
    'inpatientencounters'
];
$COMPONENTS["AZ"] = [
    'conditions',
    'allergiesintolerances',
    'encounters',
    'medications',
    'procedures'
];

$targetpats = count($SELPATIENT) > 0 ? count($SELPATIENT) : $SELCOUNT;
lognl(1, "*** This run is for " . implode(", ", $ARTIFACTS) . " targeting $targetpats patient(s).");

if (USE_AI) {
    lognl(1, "*** This run uses AI for selected areas.");
}

// ============================================================================
// PHASE 0 — SETUP, TESTING AND PRE-COMPILATION
// ============================================================================

lognl(1, "*** Phase 0: Testing, collecting and pre-compiling meta data");

/*
 * Load runtime configuration (API keys, directory paths, feature flags).
 * Also performs additional internal checks.
 */
include_once("config.php");

/*
 * Verify that the OpenAI API is reachable if AI enrichment is enabled.
 * If unavailable, generation continues without AI calls.
 */
if (!testAIavailability() and USE_AI) {
    lognlsev(1, WARNING, "... +++ AI desired but not available, skipping all AI calls\n");
}

/*
 * Validate that all required Synthea CSV source files are present.
 * The script halts with an error if any file is missing.
 */
lognl(1, "... check base source data\n");
$DESIREDFILES = [
    'encounters', 'conditions', 'procedures', 'immunizations',
    'medications', 'allergies', 'supplies', 'careplans',
    'imaging_studies', 'devices'
];
foreach ($DESIREDFILES as $f) {
    if (!is_file(SYNTHEADIR . "/$f.csv")) {
        lognlsev(1, ERROR, "+++ No base data source file $f.csv in " . SYNTHEADIR . "\n");
        exit;
    }
}


// ============================================================================
// PATIENT LIST LOADING
// Read the synthetic patient demographics CSV and apply any pre-selection
// filters (--patient, --countries) to build the working patient list.
//
// CSV columns (tab-separated):
//   language, given, family, gender, birthdate, age, eci, countrycode,
//   street, housenumber, additional, city, postcode, country, phone, latitude, longitude
// ============================================================================

$preselectionineffect = FALSE;

$patienthandle = fopen(EUROPEDEMOGRAPHICS, "r");
$UNSUPPORTEDCOUNTRIES = array();  // "CC Name" => rows dropped, country not in VALID_INTL_COUNTRIES
$row           = 0;
$PATIENTS      = array();
$arnames       = array();
$preselectionineffect = ((count($SELPATIENT) > 0) or ($SELCOUNTRIES !== NULL));

while (($csvline = fgetcsv($patienthandle, NULL, "\t", '"', '\\')) !== FALSE) {
    $row++;
    $candiate = NULL;

    if ($row === 1) {
        // First row: capture column names to build associative arrays later
        for ($c = 0; $c < count($csvline); $c++)
            $arnames[] = $csvline[$c];
    } else {
        // Apply pre-selection filters when active
        if ($preselectionineffect) {
            if (count($SELPATIENT) > 0) {
                // Filter by specific ECI(s) from --patient or --rerun
                $thiseci = $csvline[6];
                if (in_array($thiseci, $SELPATIENT))
                    $candiate = array_combine($arnames, $csvline);
            }
            if ($SELCOUNTRIES) {
                // Filter by country code(s) from --countries
                $thiscountry = $csvline[7];
                if (in_array($thiscountry, $SELCOUNTRIES))
                    $candiate = array_combine($arnames, $csvline);
            } 
            if (!(count($SELPATIENT) > 0 or $SELCOUNTRIES)) {
                $candiate = array_combine($arnames, $csvline);
            }
        } else {
            // No pre-selection: accept all rows
            $candiate = array_combine($arnames, $csvline);
        }
    }

    if ($candiate) {
        // Only countries with provider data in synthea-international
        // (VALID_INTL_COUNTRIES). Others used to fall back to Germany silently.
        // by header name, positions 13/7 as in the --countries filter if absent
        $cname = $candiate["country"] ?? ($csvline[13] ?? "");
        $ccode = $candiate["countrycode"] ?? ($csvline[7] ?? "");
        $vcode = supportedCountryCode($cname) ?? supportedCountryCode($ccode);
        if ($vcode === NULL) {
            $key = strtoupper($ccode) . " " . $cname;
            $UNSUPPORTEDCOUNTRIES[$key] = ($UNSUPPORTEDCOUNTRIES[$key] ?? 0) + 1;
            $candiate = NULL;
        } else {
            // canonical name, so unifyCountryCodeName() resolves it later even
            // when the row spells it differently (e.g. "Czech Republic" + CZ)
            $candiate["country"] = VALID_INTL_COUNTRIES[$vcode];
        }
    }

    if ($candiate) {
        $candiate["preselected"]["inpatient"] = FALSE;  // default: not required to be an inpatient
        $candiate["given"] = [$candiate["given"]];      // correct given to be an array
        $PATIENTS[] = $candiate;
    }
}
fclose($patienthandle);
lognlsev(1, SUCCESS, "... patient list - EU demographics" . ($preselectionineffect ? " (pre-selections in effect): " : ": ") . count($PATIENTS) . " found");
if (count($UNSUPPORTEDCOUNTRIES) > 0) {
    ksort($UNSUPPORTEDCOUNTRIES);
    $unsupportedlist = array();
    foreach ($UNSUPPORTEDCOUNTRIES as $k => $n) $unsupportedlist[] = "$k: $n";
    lognlsev(1, WARNING, "... " . array_sum($UNSUPPORTEDCOUNTRIES) . " demographics rows dropped, country without provider data " .
        "(not in VALID_INTL_COUNTRIES): " . implode(", ", $unsupportedlist));
}


// ============================================================================
// RANDOM DOWNSAMPLING
// Randomly delete patients from the list until exactly $SELCOUNT remain.
// Skipped when specific patients were requested (--patient / --rerun).
// ============================================================================

if ($SELCOUNT == 0) {
    // no patients (maybe only ish processing)
    $PATIENTS = array();
} else {
    $todelete = count($PATIENTS) - $SELCOUNT;
    while ($todelete > 0) {
        $rix = rand(0, count($PATIENTS) - 1);
        if (isset($PATIENTS[$rix])) {
            array_splice($PATIENTS, $rix, 1);
            $todelete--;
        }
    }
}

lognlsev(1, SUCCESS, "... # of selected patients for this run: " . count($PATIENTS));


// ============================================================================
// PRE-REQUISITE DATA LOADING
// Unconditional and conditional getter includes.
// Conditional includes use includeConditionally() to check whether the
// component is needed by at least one of the requested $ARTIFACTS.
// ============================================================================

/** Loads $SYNTHETICPROVIDERS array — always required for provider lookups. */
include("getters/providers.php");

/** Loads vital sign codes in order to place correct * category[VSCat].coding = $observation-category#vital-signs in LAB */
include("getters/vitalsignscodes.php");

/**
 * Encounter class filters (needed by EPS and HDR).
 * Populates:
 *   $CLINICALPROCEDUREENCOUNTERS — clinical encounters used to filter procedures
 *   $INPATIENTENCOUNTERS         — inpatient encounters with valid admission/discharge info
 */
$CLINICALPROCEDUREENCOUNTERS = array();
$INPATIENTENCOUNTERS         = array();
if (includeConditionally("encounters"))
    include("getters/encounters.php");

// ============================================================================
// STATISTICS FILE INITIALISATION
// Creates the output statistics CSV with a timestamped filename.
// Header format: gender;age;country;eci;storyid;lat;long;name;<ART1>;<ART2>;...
// ============================================================================

if (!(is_dir(STATSDIR))) mkdir(STATSDIR);
$THESTATSFILE = STATSDIR . STATSFILE . "-" . date("Ymd-Hi") . ".csv";
$firststat    = "gender;age;country;eci;storyid;lat;long;name;";
foreach ($ARTIFACTS as $a) $firststat .= "$a;";
$firststat    = before_last(";", $firststat) . "\n";
file_put_contents($THESTATSFILE, $firststat);
lognlsev(1, SUCCESS, "... recordings/statistics to file $THESTATSFILE");


// ============================================================================
// ISH FILE IMPORT (optional — requires --ish and HDR in $ARTIFACTS)
// Parses all *.hdr.ish files in ish-input/ and adds their patients to the
// end of the patient list. Each ISH patient receives a freshly generated ECI.
// ============================================================================

if (in_array("HDR", $ARTIFACTS) && $PROCESSISH) {

    lognl(1, "... Reading/importing and parsing *.hdr.ish files");

    $count = 0;
    foreach (glob("ish-input/*.hdr.ish") as $hdrfile) {
        lognl(1, "...... file $hdrfile");
        $ish = parse_ish_file($hdrfile);
        // var_dump($ish);exit;

        /*
         * check ISH data completeness
         * Patient must have gender (male|female), given, family, birthdate, longitude and latitude
         */
        // var_dump($ish["section"]);exit;
        $isherror = FALSE;  // assume all is ok for now
        if (!(
            isset($ish["patient"]["given"]) &&
            is_array($ish["patient"]["given"]) && 
            strlen(implode(" ", $ish["patient"]["given"])) > 0
        )) $isherror = "no given";
        if (!(
            isset($ish["patient"]["family"]) &&
            strlen($ish["patient"]["family"]) > 0
        )) $isherror = "no family";
        if (!(
            isset($ish["patient"]["gender"])
        )) $isherror = "no gender";
        else {
            if (!(
                $ish["patient"]["gender"] === "male" or $ish["patient"]["gender"] === "female"
            )) $isherror = "no good gender code";
        }
        if (!(
            isset($ish["patient"]["country"]) && 
            strlen($ish["patient"]["country"]) > 0
        )) $isherror = "no country";
        if (!(
            isset($ish["patient"]["birthdate"]) && 
            validateYmd($ish["patient"]["birthdate"])
        )) $isherror = "no or incorrect birthdate";
        if (!(
            isset($ish["patient"]["latitude"]) &&
            preg_match('/^\d+\.\d+$/', $ish["patient"]["latitude"])
        )) $isherror = "no or incorrect latitude";
        if (!(
            isset($ish["patient"]["longitude"]) &&
            preg_match('/^\d+\.\d+$/', $ish["patient"]["longitude"])
        )) $isherror = "no or incorrect longitude";
        if (!(
            isset($ish["encounter"]["procedure"]) && 
            is_array($ish["encounter"]["procedure"]) && 
            count($ish["encounter"]["procedure"]) > 0
        )) $isherror = "no encounter procedure";
        if (!(
            isset($ish["encounter"]["reason"]) && 
            is_array($ish["encounter"]["reason"]) && 
            count($ish["encounter"]["reason"]) > 0
        )) $isherror = "no encounter reason";
        // get all conditions as preselection criteria
        $hdrconditions = NULL;
        if (isset($ish["section"])) {
            foreach ($ish["section"] as $s) {
                if (!(
                    isset($s["type"]) && 
                    strlen($s["type"]) > 0
                )) $isherror = "section with no type";
                if (isset($s["entry"])) {
                    foreach ($s["entry"] as $e) {
                        if (!(
                            isset($e["type"]) && 
                            strlen($e["type"]) > 0
                        )) $isherror = "entry with no type";
                        if (isset($e["type"]) && $e["type"] === "condition") {
                            // var_dump($e["code"]);
                            $hdrconditions[] = $e["code"][0]["code"];  // store SNOMED code of condition form later preselect
                        }
                    }
                }
            }
        }
        
        if ($isherror === FALSE) {
            // store ISH patient and data
            $hdrpatient                    = $ish["patient"]; // assign read-only shortcut again, for simpler expressions
            // complete name
            $ish["patient"]["name"]        = implode(" ", $hdrpatient["given"]) . " " . $hdrpatient["family"];
            // calculate current age from birthdate (31 556 926 seconds per Julian year)
            $ish["patient"]["age"]         = floor((time() - strtotime($hdrpatient["birthdate"])) / 31556926);
            $ish["patient"]["instanceid"]  = uuid();
            // ISH patients do not have a pre-existing ECI, assign one based on md5 of some data
            $md5 = md5($ish["patient"]["name"] . $ish["patient"]["birthdate"]);
            $ish["patient"]["eci"]         = generateECImd5($md5); 
            // set preselected array
            $ish["patient"]["preselected"] = [
                "inpatient" => TRUE,
                "diagnosis" => $hdrconditions
            ];
            $hdrpatient                    = $ish["patient"];  // reassign shortcut again
            // is there already a hospital in ISH? If not, find an appropriate one
            if (!isset($ish["hospital"])) {
                lognl(2, "......... Finding a close-by provider (hospital) for " . 
                    $hdrpatient["name"] . ", " . $ish["patient"]["country"] . ", " .
                    " latitude: " . $ish["patient"]["latitude"] .
                    " longitude: " . $ish["patient"]["longitude"] . "...");
                $hdrhospital = getClosestProvider(
                    $ish["patient"]["country"],
                    $ish["patient"]["latitude"],
                    $ish["patient"]["longitude"], 
                    "hospitals");
                lognl(2, "............ closest hospital: " . $hdrhospital['name'] . " in " .
                    $hdrhospital['postcode'] . " " . $hdrhospital['city'] .
                    " (" . round($hdrhospital['distance']) . " km away)");
                if (!(isset($ish["practitioner"]) or isset($ish["provider"]))) {
                    // for the newly found hospital there is obviously no practitioner/provider in ISH, 
                    // use the one found in hospital which is already present in $hdrhospital
                } else {
                    // otherwise ISH specified a practitioner/provider, use it
                    $hdrhospital["practitioner"] = 
                        isset($ish["provider"]) ? $ish["provider"] : 
                            (isset($ish["practitioner"]) ? $ish["practitioner"] : $ish["practitioner"]);
                }
                lognl(2, "............ practitioner/provider: " . 
                    implode(" ", $hdrhospital["practitioner"]["given"]) . " " .
                    $hdrhospital["practitioner"]["family"]);
                $ish["hospital"] = $hdrhospital;
            }
            // create the whole set and assign it to $PATIENTS, patient primary info is on root level
            $newpatient = $ish["patient"];
            foreach ($ish as $ikey => $iary) {
                if ($ikey !== "patient") $newpatient = array_merge($newpatient, [ $ikey => $iary ]);
            }
            $PATIENTS[] = $newpatient;
            $count++;
        } else {
            lognlsev(1, ERROR, "... Processing ish file $hdrfile throws errors ($isherror), skipping...");
        }

    }

    lognl(1, "...... $count ish file(s) are added to the set of patients of this run.");

}


// ============================================================================
// CONVERT PATIENT LIST TO OBJECT ARRAY
// json_encode → json_decode converts the plain associative arrays produced by
// fgetcsv() into stdClass objects, enabling property-style access ($pdat->eci)
// throughout the rest of the script.
// ============================================================================

$PATIENTS = json_decode(json_encode($PATIENTS));
if (json_last_error() !== JSON_ERROR_NONE) {
    lognlsev(2, ERROR, "............ JSON encode+decode patient failed: " . json_last_error_msg());
}
// var_dump($PATIENTS[0]);exit;


// ============================================================================
// EMPTY ARTIFACT OUTPUT DIRECTORIES
// Clear previously generated FSH files before the new run so stale examples
// are not mixed with freshly generated ones.
// ============================================================================

lognl(1, "... Emptying artifact result directories");
foreach ($ARTIFACTS as $a) {
    $fn = FSHOUTPUTDIR . "/$a/__*";
    foreach (glob($fn) as $f) unlink($f);
    lognl(1, "...... $a now empty");
}


// ============================================================================
// OPEN CLINICAL CANDIDATES FILE
// Remains open for the entire Phase I loop; rewound at the start of each
// candidate-search iteration.
// ============================================================================

$cstories = count(explode("\n", file_get_contents(SYNTHEAPATIENTSTRATA)));
lognlsev(1, SUCCESS, "... synthetic clinical stories: " . $cstories . " found");
$clinicalcandidateshandle = fopen(SYNTHEAPATIENTSTRATA, "r");

/*
 * Birthdates of the clinical story candidates (Synthea patients.csv).
 * Needed for birthdate matching and for handing the story's birthdate to the
 * patient, so no clinical date can precede birth. Not needed in ISH mode.
 * MATCH_BIRTHDATE_WINDOWS: accepted birthdate gap in days, tried in order;
 * a wider window is used only if the narrower one yields no candidate.
 */
if (!defined("MATCH_BIRTHDATE_WINDOWS")) define("MATCH_BIRTHDATE_WINDOWS", [183, 365, 730]);
$CANDIDATEBIRTHDATES = array();
$STORIESWITHOUTBIRTHDATE = array();  // re-run only: ECI + story ID without a birthdate in patients.csv
if (!$PROCESSISH and count($PATIENTS) > 0) {
    $CANDIDATEBIRTHDATES = loadCandidateBirthdates(SYNTHEADIR . "/patients.csv");
    if ($CANDIDATEBIRTHDATES === NULL or count($CANDIDATEBIRTHDATES) === 0)
        lognlsev(1, FATAL, "... +++ No candidate birthdates: " . SYNTHEADIR . "/patients.csv missing, unreadable or without Id/BIRTHDATE columns");
    lognlsev(1, SUCCESS, "... clinical story candidate birthdates: " . count($CANDIDATEBIRTHDATES) . " found");
}


// ============================================================================
// PHASE I — PER-PATIENT FSH GENERATION
// Iterate over every patient in the working list, find a matching clinical
// story, collect clinical data, and emit FSH example files.
// ============================================================================

if ($PROCESSISH) {
    lognl(1, "*** Phase I: Processing synthetic patient`s clinical story based on ISH, emitting FSH");
} else {
    lognl(1, "*** Phase I: Pairing clinical stories and demographics data using stratification,");
    lognl(1, "             Processing synthetic patient`s clinical stories, emitting FSH");
}

$round             = 0;
$TOTALEXAMPLEFILES = 0;

foreach ($PATIENTS as $pdat) {

    $age    = $pdat->age;
    $gender = $pdat->gender;

    /* Normalise country field to consistent [code, name] pair */
    list($pdat->country, $pdat->countryname) = unifyCountryCodeName($pdat->country);

    lognlsev(1, INFO, "... Processing example #" . ++$round . " '" .
        implode(" ", $pdat->given) . " " . $pdat->family . "' age $age yr, $pdat->gender, from " . $pdat->countryname .
        " (ECI: " . $pdat->eci . ")...\n");

    /*
     * REMOVED 2026-09-30 — the blanket inpatient preselection.
     *
     * This used to read:
     *     if (in_array("HDR", $ARTIFACTS)) {
     *         $pdat->preselected->inpatient = TRUE;
     *     }
     * It tested the artifact set of the WHOLE RUN, not the artifact being
     * emitted, and it sat inside the per-patient loop. So "--artifacts EPS,LAB,HDR"
     * restricted EVERY patient to one with an inpatient episode, and EPS, LAB and
     * MPD inherited a filter that only HDR needs.
     *
     * Measured on EPS 4.0.1: 100% of its 250 patients had an inpatient encounter
     * against 23% of the living population, which alone lifted apparent COPD
     * prevalence from 5.5% to 24.8%. The cohort is now drawn for EPS, the
     * flagship, and HDR is emitted for the patients whose data supports one -
     * which the code below already handles, logging and continuing when it does
     * not. The three artifacts still share one patient list.
     *
     * Consequence for run sizing: HDR yield is ~37% of the citizen-record list
     * (measured 2026-09-30), so ~410 patients give ~150 HDR bundles alongside
     * ~410 EPS and ~330 LAB.
     */

    $findacandidaterounds = 10;  // maximum attempts to find a matching clinical story
    $matchcount           = 0;
    $pdat->match          = NULL;

    /*
     * For non-ISH patients: If patient has preselection criteria (e.g. required diagnoses,
     * medications, or inpatient status), first narrow the candidate pool.
     */
    if (!$PROCESSISH and isset($pdat->preselected)) {
        lognl(2, "...... Collecting candidates that matches pre-selection criteria\n");
        $matchingpreselectioncriteriacandidates = getClinicalStoryCandidatesWithMatchingPreselections($pdat->preselected);
    } else {
        $matchingpreselectioncriteriacandidates = NULL;  // no constraints; all candidates are eligible
    }
    if ($matchingpreselectioncriteriacandidates === NULL) {
        lognl(2, "...... No pre-selection criteria\n");
    } else {
        lognl(2, "......... Candidates matching pre-selection criteria: " . count($matchingpreselectioncriteriacandidates) . "\n");
    }

    // -------------------------------------------------------------------------
    // CLINICAL STORY MATCHING
    // Re-run mode: use the storyid stored in the statistics file.
    // ISH mode: the patient has all definition already defined by ISH
    // Normal mode: scan the candidates CSV for gender + age-band matches,
    //   optionally filtered by preselection criteria, and pick one at random.
    //
    // Matching criteria (normal mode):
    //   - Gender must match exactly.
    //   - Candidate birthdate within N days of the patient's birthdate, N taken
    //     from MATCH_BIRTHDATE_WINDOWS in order (narrowest first).
    //   - The patient then takes the candidate's birthdate (see below).
    //   - If preselection criteria were specified, the candidate must satisfy all.
    // -------------------------------------------------------------------------
    $candid = NULL;
    if ($PROCESSISH) {
        lognl(2, "...... Using clinical story of ISH patient $pdat->name\n");
    } else if ($ISARERUN) {
        $eci           = $pdat->eci;
        $candid        = $STORYFOR[$eci];
        lognl(2, "...... Using stored clinical story candidate for this patient: $candid\n");
        $pdat->match   = $candid;
    } else {
        lognl(2, "...... Finding clinical story candidates that matches stratification criteria\n");
        // One scan per window, narrowest first. The former age rule (candidate
        // 1 to 4 years older) let story dates precede the patient's birthdate.
        $birthwindows = MATCH_BIRTHDATE_WINDOWS;
        $findacandidaterounds = count($birthwindows);
        $windowix = 0;
        while ($findacandidaterounds-- > 0) {
            $window  = $birthwindows[$windowix++];
            $matches = array();
            rewind($clinicalcandidateshandle);
            while (($mdat = fgetcsv($clinicalcandidateshandle, 10000, ",", '"', '\\')) !== FALSE) {
                $mgender   = $mdat[2] === "M" ? "male" : "female";
                $mbirth    = $CANDIDATEBIRTHDATES[trim($mdat[0])] ?? NULL;
                $matchingagerange   = ($mbirth !== NULL and birthdateGapDays($mbirth, $pdat->birthdate) <= $window);
                $matchinggender     = ($mgender === $gender);
                $matchingpreselectioncriteria =
                    $matchingpreselectioncriteriacandidates === NULL
                    ? TRUE
                    : in_array($mdat[0], $matchingpreselectioncriteriacandidates);

                // if ($matchingagerange and $matchinggender) echo "K:" . ($matchingagerange ? "+" : "-") . ($matchinggender ? "+" : "-") . (in_array($mdat[0], $matchingpreselectioncriteriacandidates) ? "+" : "-") . "\n";
                if ($matchingagerange and $matchinggender and $matchingpreselectioncriteria)
                    $matches[] = $mdat;
            }
            $matchcount = count($matches);
            // var_dump($matchingpreselectioncriteriacandidates);

            if ($matchcount > 0) {
                $cand          = rand(0, $matchcount - 1);
                $candid        = $matches[$cand][0];
                $pdat->match   = $candid;

                if ($candid === NULL) { 
                    // should never happen
                    var_dump($matches); 
                    exit; 
                }

                $candidateage = $matches[$cand][1];
                lognl(1, "......... clinical story match #$cand out of $matchcount stories chosen: $candid ($candidateage yr, birthdate window $window days)\n");
                $findacandidaterounds = -1;  // signal success; exit the retry loop
            }
        }
    }
    
    if ($candid === NULL) lognlsev(1, FATAL, "... No clinical story match found, check 25_tipster_clinicalcandidates and matching preselection criteria"); 

    // -------------------------------------------------------------------------
    // BIRTHDATE FROM THE CLINICAL STORY
    // The story's dates are used as Synthea made them, so the patient takes the
    // story's birthdate. This keeps every age at an event and rules out clinical
    // dates before birth. Names, address and ECI stay with the demographics
    // record. Applies to normal and re-run mode, not to ISH patients.
    // -------------------------------------------------------------------------
    if (!$PROCESSISH) {
        $storybirth = $CANDIDATEBIRTHDATES[trim($candid)] ?? NULL;
        $pdat->birthdatedemographics = $pdat->birthdate;
        $pdat->agedemographics       = $pdat->age;
        if ($storybirth === NULL and $ISARERUN) {
            // A re-run replays story IDs from an earlier statistics file. Such a
            // story may be missing from the current Synthea patients.csv, e.g.
            // when the Synthea output was regenerated since that run. The run
            // continues with the demographics birthdate (the pre-patch
            // behaviour for this one patient); the guard after the getters then
            // reports any clinical date before birth. Listed again at the end.
            $instrata = storyInCandidates($candid);
            if (!$instrata) {
                // The story is gone from the Synthea output altogether: there
                // is no clinical data to replay, and the getters are not built
                // for an empty story (count() on NULL in conditions.php). Skip
                // the patient; it is listed again at the end of the run.
                lognlsev(1, ERROR, "... +++ Clinical story $candid is neither in patients.csv nor in the clinical " .
                    "candidates file, patient " . $pdat->eci . " skipped\n");
                $STORIESWITHOUTBIRTHDATE[] = $pdat->eci . " " . $candid . " (story missing, skipped)";
                continue;
            }
            lognlsev(1, ERROR, "... +++ No birthdate for clinical story $candid in patients.csv, " .
                "keeping demographics birthdate " . $pdat->birthdate . "\n");
            $STORIESWITHOUTBIRTHDATE[] = $pdat->eci . " " . $candid . " (demographics birthdate kept)";
            $storybirth = $pdat->birthdate;
        } else if ($storybirth === NULL) {
            // Normal mode matches on candidate birthdates, so this cannot happen
            lognlsev(1, FATAL, "... +++ No birthdate for clinical story $candid in patients.csv");
        }
        if ($storybirth !== $pdat->birthdate) {
            lognl(2, "...... Birthdate taken from clinical story: $storybirth (demographics: " . $pdat->birthdate .
                ", gap " . birthdateGapDays($storybirth, $pdat->birthdate) . " days)\n");
        }
        $pdat->birthdate = $storybirth;
        $pdat->age       = ageOnDate($storybirth);
        $age             = $pdat->age;
    }

    // -------------------------------------------------------------------------
    // CLINICAL DATA LOADING
    // get clinical data, from patient's clinical story candidate
    // or – if patient has already ISH defined items – from the ISH items.
    // Each getter is included only when required by the active artifact set.
    // Getters either read from the Synthea CSV files or from ISH data
    // and populate properties on $pdat.
    // -------------------------------------------------------------------------

    if (includeConditionally("conditions"))
        include("getters/conditions.php");
    if (includeConditionally("procedures"))
        include("getters/procedures.php");
    if (includeConditionally("inpatientencounters"))
        include("getters/inpatientencounters.php");

    if (!$PROCESSISH) {
        // non-ISH patients must get these information from their clinical story candidate
        if (includeConditionally("medications"))
            include("getters/medications.php");
        if (includeConditionally("immunizations"))
            include("getters/immunizations.php");
        if (includeConditionally("allergiesintolerances"))
            include("getters/allergiesintolerances.php");
        if (includeConditionally("careplans"))
            include("getters/careplans.php");
        if (includeConditionally("vitalsigns"))
            include("getters/vitalsigns.php");
        if (includeConditionally("pregnancies"))
            include("getters/pregnancies.php");
    }

    // -------------------------------------------------------------------------
    // HOSPITAL STAY ASSEMBLY (HDR prerequisite)
    // When the patient has inpatient encounters, merge consecutive encounter
    // periods into unified hospital stays.
    //
    // Two encounters are considered consecutive when the start of the second
    // equals the end of the first (e.g. a patient transferred between wards
    // on the same day produces two linked encounter records).
    //
    // Result: $pdat->hospitalstays — array of stay records, each containing:
    //   episodestart  — ISO date of first encounter in the cluster
    //   episodeend    — ISO date of last encounter in the cluster
    //   encounters    — array of individual encounter records in the cluster
    //   hospitalCourse — AI-generated narrative
    //
    // -------------------------------------------------------------------------
    $pdat->hospitalstays = array();
    if (isset($pdat->inpatientencounters) && ($pdat->inpatientencounters !== NULL)) {

        $maxix           = count($pdat->inpatientencounters) - 1;
        $stays           = array();
        $staycount       = 0;
        $thisencounterset = array();

        lognl(2, "...... Detecting consecutive encounters, creating stay period(s)");
        if ($maxix >= 0) {
            // start of the very first encounter
            $hxstart           = $pdat->inpatientencounters[0]["start"];
            $stays[$staycount] = ["episodestart" => $hxstart];

            for ($ii = 0; $ii <= $maxix; $ii++) {
                $hxend             = $pdat->inpatientencounters[$ii]["end"];
                $thisencounterset[] = $pdat->inpatientencounters[$ii];

                if ($ii < $maxix) {
                    // there is still a next encounter
                    if ($pdat->inpatientencounters[$ii + 1]["start"] === $hxend) {
                        // Consecutive encounter: continue building this stay cluster
                        // $hxnextstart = $pdat->inpatientencounters[$ii + 1]["start"];
                        // $hxnextend   = $pdat->inpatientencounters[$ii + 1]["end"];
                    } else {
                        // Gap detected: close the current stay and start a new one
                        $stays[$staycount] = array_merge(
                            $stays[$staycount],
                            ["episodeend" => $hxend, "encounters" => $thisencounterset]
                        );
                        $staycount++;
                        $stays[$staycount] = ["episodestart" => $pdat->inpatientencounters[$ii + 1]["start"]];
                        $thisencounterset  = array();
                    }
                }
            }
            // Close the final stay
            $stays[$staycount] = array_merge(
                $stays[$staycount],
                ["episodeend" => $hxend, "encounters" => $thisencounterset]
            );
        }

        // var_dump($stays);exit;/*üüüüü*/

        // Attach a short hospital course narrative to each stay - if not ish
        if (!$PROCESSISH) {
            lognl(2, "...... Getting hospital course and invented procedures per stay");
            for ($ii = 0; $ii <= count($stays) - 1; $ii++) {
                $md5 = md5(
                    $pdat->eci . 
                    $pdat->inpatientencounters[$ii]["procedure"]["code"] . 
                    $stays[$ii]["episodestart"] . 
                    $stays[$ii]["episodeend"]);
                $hcipai = inCACHE("hospitalcourse", "$md5.json");  // look for hospital course and invented procedures in cache first
                if ($hcipai !== FALSE) {
                    // hooray, in cache
                    $thishcipai = json_decode($hcipai, TRUE);
                    $stays[$ii] = array_merge($stays[$ii], $thishcipai);
                    // echo "-----$md5\n";var_dump($stays[$ii]);exit;
                } else {
                    $tmp = (USE_AI ? getAIHospitalCourse($pdat->age, $pdat->gender, $stays[$ii], TRUE) : NULL);
                    // includeProcedures = TRUE|FALSE
                    if ($tmp !== NULL && 200 === $tmp["code"]) {
                        /*
                        * now we have the hospital course text between %%TEXT%% tags and
                        * optional procedures between %%PROCEDURES%% - split them up
                        * example
                        * %%TEXT%%
                        * Dear Colleague, I am writing to inform you regarding the discharge of your patient, an 84-year-old male, ...
                        * %%TEXT%%
                        * %%PROCEDURES%%
                        * diagnostic|2026-03-16|Clinical knee examination with valgus stress testing|5880005|Physical examination procedure
                        * therapeutic|2026-03-16|Postoperative analgesia administration|18629005|Administration of drug or medicament
                        * %%PROCEDURES%%
                        */
                        $theText = trim(after("%%TEXT%%", before_last("%%TEXT%%", $tmp["text"])));
                        $theProcedureLines = trim(after("%%PROCEDURES%%", before_last("%%PROCEDURES%%", $tmp["text"])));
                        $theProcedures = array();
                        foreach (explode("\n", $theProcedureLines) as $line) {
                            $line = trim($line);
                            if ($line === "") continue;
                            $items = explode("|", $line);
                            // getAIHospitalCourse() validates every line before it
                            // returns, so five fields is what arrives. Checking
                            // anyway costs nothing and turns a format change into
                            // a log line instead of "Undefined array key 4".
                            if (count($items) !== 5) {
                                registerMapMissing("+++ Procedure line has " . count($items)
                                    . " fields instead of 5: " . substr($line, 0, 80));
                                continue;
                            }
                            // correct the codes if needed
                            $snomed = trim($items[3]);
                            // The display comes from the procedure value set, not
                            // from the model and not from a variable that was read
                            // before it was ever assigned - which is what stood
                            // here and left the first procedure of every stay with
                            // an empty display.
                            $snomeddisplay = procedureDisplay($snomed) ?? trim($items[4]);
                            $snomedproperties = get_SNOMED_properties($snomed, $snomeddisplay);
                            if ($snomedproperties["code"] !== $snomed) {
                                // An inactive concept was replaced. The replacement
                                // is a different concept and has to clear the same
                                // gate, otherwise a retired procedure is swapped for
                                // something that is not a procedure at all.
                                $replacement = $snomedproperties["code"];
                                if (strlen($replacement) > 0 && !procedureIsKnown($replacement)) {
                                    registerMapMissing("+++ SNOMED replacement $replacement for $snomed "
                                        . "is not in " . PROCEDURE_VALUESET . ", procedure dropped");
                                    continue;
                                }
                                $snomed = $replacement;
                                $snomeddisplay = procedureDisplay($snomed) ?? $snomeddisplay;
                            }
                            if (strlen($snomedproperties["fullySpecifiedName"]) > 0)
                                $snomeddisplay = $snomedproperties["fullySpecifiedName"];
                            if (strlen($snomed) > 0)
                                $theProcedures[] = [
                                    "type" => trim($items[0]),
                                    "date" => trim($items[1]),
                                    "text" => trim($items[2]),
                                    "code" => [
                                        "code" => $snomed,
                                        "system" => "\$sct",
                                        "display" => $snomeddisplay,
                                        "preferredTerm" => $snomedproperties["preferredTerm"],
                                    ]
                                ];
                        }
                        $stays[$ii] = array_merge($stays[$ii], [
                            "hospitalCourse" => $theText,
                            "inventedProcedures" => $theProcedures
                        ]);
                        // var_dump($stays[$ii]);exit;
                        toCACHE("hospitalcourse", "$md5.json", json_encode([
                            "hospitalCourse" => $theText,
                            "inventedProcedures" => $theProcedures
                        ]));
                        lognl(3, "......... Hospital course: " . substr($theText, 0, 61) . " ...");
                    } else {
                        $stays[$ii] = array_merge($stays[$ii], [
                            "hospitalCourse" => NULL,
                            "inventedProcedures" => NULL
                        ]);
                    }
                }
            }
        }

        // echo "------------------\n";var_dump($stays);/*üüüüü*/

        $pdat->hospitalstays = $stays;
    }

    // -------------------------------------------------------------------------
    // LAB OBSERVATION and DEVICES LOADING - if not an ISH patient
    // Uses ALLLABS mode to retrieve every lab result for EPS, LAB, and HDR.
    // -------------------------------------------------------------------------
    if (!$PROCESSISH) {
        $LABRESULTTYPE = "ALLLABS";
        if (includeConditionally("labresults") or includeConditionally("recentlabresults")) {
            include("getters/validlabcodes.php");
            include("getters/labobservations.php");
        }
        if (includeConditionally("devices")) include("getters/devices.php");
    }

    // -------------------------------------------------------------------------
    // MINIMUM DATA VALIDATION
    // Warn (but do not abort) when a patient lacks the minimum clinical data
    // required for a complete artifact of the requested type.
    // -------------------------------------------------------------------------
    if (in_array("EPS", $ARTIFACTS)) {
        if ($pdat->conditions === NULL)
                lognlsev(2, WARNING, "...... +++ Patient's clinical story candidate has missing conditions for a proper EPS, continuing anyway\n");
        if ($pdat->medications === NULL)
                lognlsev(2, WARNING, "...... +++ Patient's clinical story candidate has missing medications for a proper EPS, continuing anyway\n");
        if ($pdat->immunizations === NULL)
                lognlsev(2, WARNING, "...... +++ Patient's clinical story candidate has missing immunizations for a proper EPS, continuing anyway\n");
        if ($pdat->procedures === NULL)
                lognlsev(2, WARNING, "...... +++ Patient's clinical story candidate has missing procedures for a proper EPS, continuing anyway\n");
    }
    if (in_array("LAB", $ARTIFACTS)) {
        if ($pdat->labobservations === NULL)
                lognlsev(2, ERROR, "...... +++ Patient's clinical story candidate has missing lab observations for a proper LAB, which is undesireable\n");
    }
    if (in_array("HDR", $ARTIFACTS)) {
        if (!isset($pdat->conditions) or $pdat->conditions === NULL)
                lognlsev(2, WARNING, "...... +++ Patient's clinical story candidate has missing conditions for a proper HDR, continuing anyway\n");
        if (!isset($pdat->procedures) or $pdat->procedures === NULL)
                lognlsev(2, WARNING, "...... +++ Patient's clinical story candidate has missing procedures for a proper HDR, continuing anyway\n");
        if (!isset($pdat->inpatientencounters) or $pdat->inpatientencounters === NULL)
                lognlsev(2, WARNING, "...... +++ Patient's clinical story candidate has missing inpatient encounters for a proper HDR, which is undesireable\n");
    }
    
    if ($pdat->match === NULL)
        lognl(1, "+++ No match found or stored for age=$age and gender=$gender\n");

    // Guard: no clinical date may precede the patient's birthdate
    list($beforebirth, $beforebirthexamples) = assertNoClinicalDatesBeforeBirth($pdat);
    if ($beforebirth > 0) {
        lognlsev(1, ERROR, "...... +++ $beforebirth clinical date(s) before birthdate " . $pdat->birthdate . ": " .
            implode("; ", $beforebirthexamples) . "\n");
    }

    // -------------------------------------------------------------------------
    // NEAREST PRIMARY-CARE PROVIDER LOOKUP
    // Find the geographically closest primary-care facility to the patient.
    // Result stored in $pdat->provider; may be NULL if none is found.
    // -------------------------------------------------------------------------
    $pdat->provider = NULL;
    if (strlen($pdat->country) > 0) {
        lognl(2, "...... Finding a close-by provider (primary care facility) for " . 
            implode(" ", $pdat->given) . " " . $pdat->family . " in " . $pdat->city . 
            " (" . $pdat->countryname . "), latitude: $pdat->latitude longitude: $pdat->longitude ...");
        $pdat->provider = getClosestProvider(
            $pdat->country, $pdat->latitude, $pdat->longitude, "primary_care_facilities"
        );
        if ($pdat->provider !== NULL)
            lognl(2, "......... closest primary care facility: " . $pdat->provider['name'] . " in " .
                $pdat->provider['postcode'] . " " . $pdat->provider['city'] .
                " (" . round($pdat->provider['distance']) . " km away)");
    }

    // -------------------------------------------------------------------------
    // HDR ISH GENERATION (from clinical data, not from pre-existing ISH files)
    // When generating HDR and the patient does not already have ISH definitions
    // (i.e. was not imported from a *.hdr.ish file), synthesise ISH definitions
    // from the patient's clinical story data by:
    //   1. Extracting medications, conditions and procedures per hospital stay.
    //   2. Finding the nearest hospital via getClosestProvider().
    //   3. Rendering a generic-hdr Twig template to produce an ISH string.
    //   4. Parsing the ISH string via parse_ish() and storing on $pdat->ish[].
    // If this is an ISH patient, simpy, assign his data so far to $pdat->ish[]
    // -------------------------------------------------------------------------
    if (in_array("HDR", $ARTIFACTS) and !$PROCESSISH) {

        lognl(2, "...... Inventing HDR by creating and parsing ISH information " .
            "based on the hospital stay(s) clinical story for " . implode(" ", $pdat->given) . " " . $pdat->family);

        for ($i = 0; $i < count($pdat->hospitalstays); $i++) {
            $thisstay  = $pdat->hospitalstays[$i];
            $start     = $thisstay["episodestart"];
            $end       = $thisstay["episodeend"];
            // Admission reason comes from the first encounter in the cluster
            $reason    = $thisstay["encounters"][0]["reason"];
            // Discharge information comes from the first encounter (searching in order) that has it
            $discharge = NULL;
            foreach ($thisstay["encounters"] as $eeii) {
                if (isset($eeii["discharge"]["text"])) {
                    $discharge = $eeii["discharge"];
                    break;
                }
            }

            lognl(2, sprintf(
                "......... Hospital stay from %s to %s (encounter phases: %s), admission reason: %s",
                $start, $end, count($thisstay["encounters"]), $reason["display"]
            ));
            lognl(2, sprintf("............ discharge information: %s", $discharge["display"]));

            // Collect medications, conditions and procedures linked to this stay's encounters
            $thisencountermedications = array();
            if ($pdat->medications !== NULL)
                foreach ($pdat->medications as $m)
                    if (isset($m["encounter"]))
                        foreach ($thisstay["encounters"] as $eeii)
                            if ($m["encounter"] === $eeii["encounterid"])
                                $thisencountermedications[] = $m;

            $thisencounterconditions = array();
            if ($pdat->conditions !== NULL)
                foreach ($pdat->conditions as $m)
                    if (isset($m["encounter"]))
                        foreach ($thisstay["encounters"] as $eeii)
                            if ($m["encounter"] === $eeii["encounterid"])
                                $thisencounterconditions[] = $m;

            $thisencounterprocedures = array();
            if ($pdat->procedures !== NULL)
                foreach ($pdat->procedures as $m)
                    if (isset($m["encounter"]))
                        foreach ($thisstay["encounters"] as $eeii)
                            if ($m["encounter"] === $eeii["encounterid"])
                                $thisencounterprocedures[] = $m;
            // if we did not find any generated procedures, out the procedures invented by AI on the list
            if (count($thisencounterprocedures) === 0 && isset($thisstay["inventedProcedures"])) {
                foreach($thisstay["inventedProcedures"] as $sp) {
                    $thisencounterprocedures[] = [
                        "type" => $sp["type"],
                        "date" => isset($sp["date"]) ? $sp["date"] : $end,
                        "code" => [
                            "code" => $sp["code"]["code"],
                            "system" => "\$sct",
                            "display" => $sp["text"],
                            "preferredTerm" => $sp["code"]["display"]
                        ]
                    ];    
                }
            }
            // ----------------------------------------------------------------
            // Vital signs for this stay.
            //
            // Collect every reading whose encounter belongs to the stay, then
            // hand the lot to hdrSelectVitalSigns() in lib/hdr-vitalsigns.php,
            // which applies what the HDR profile asks of sectionVitalSigns:
            // only the codes that section is for, and "the most recent" plus
            // "the baseline" rather than the whole stay.
            //
            // What stood here discarded everything unless the stay had more
            // than 15 readings, which emptied the section in 55 of 61 reports.
            // The selection rule is in the library, with the profile text it
            // comes from; this loop only gathers.
            // ----------------------------------------------------------------
            $collectedvitalsigns = array();
            $overallvitals = 0;
            if ($pdat->vitalsigns !== NULL) {
                foreach ($pdat->vitalsigns as $dkey => $vpd) {
                    foreach ($vpd as $lkey => $n) {
                        if (!isset($n["encounter"])) continue;
                        foreach ($thisstay["encounters"] as $eeii) {
                            if ($n["encounter"] === $eeii["encounterid"]) {
                                $collectedvitalsigns[$dkey][] = $n;
                                $overallvitals++;
                                break;   // one stay encounter is enough; without
                                         // this the reading is appended once per
                                         // matching encounter
                            }
                        }
                    }
                }
            }
            $thisencountervitalsigns = hdrSelectVitalSigns($collectedvitalsigns);
            lognl(2, sprintf(
                "......... vital signs: %d collected, %d day block(s) selected, %d reported",
                $overallvitals,
                $thisencountervitalsigns === NULL ? 0 : count($thisencountervitalsigns),
                $thisencountervitalsigns === NULL ? 0
                    : array_sum(array_map("count", $thisencountervitalsigns))));

            // Find the nearest hospital for this stay
            lognl(2, "......... Finding a close-by provider (hospital) for " . 
                implode(" ", $pdat->given) . " " . $pdat->family .
                " in " . $pdat->city . " " . $pdat->country .
                " latitude: $pdat->latitude longitude: $pdat->longitude ...");
            $hdrhospital = getClosestProvider($pdat->country, $pdat->latitude, $pdat->longitude, "hospitals");
            lognl(2, "............ closest hospital: " . $hdrhospital['name'] . " in " .
                $hdrhospital['postcode'] . " " . $hdrhospital['city'] .
                " (" . round($hdrhospital['distance']) . " km away)");
            if ($hdrhospital["practitioner"] !== NULL)
                lognl(2, "............ practitioner: " . 
                    implode(" ", $hdrhospital["practitioner"]["given"]) . " " .
                    $hdrhospital["practitioner"]["family"]);

            // Render the generic-hdr ISH template and parse the result
            $ISHHDR = twigit([
                "patient"   => $pdat,
                "encounter" => $thisstay,
                "hospital"  => $hdrhospital,
                "reason"    => $reason,
                "discharge" => $discharge,
                "medication" => $thisencountermedications,
                "condition"  => $thisencounterconditions,
                "procedure"  => $thisencounterprocedures,
                "vitalsigns" => $thisencountervitalsigns,
            ], "generic-hdr");

            // var_dump($thisencountervitalsigns);//var_dump($ISHHDR);exit;
            // var_dump($ISHHDR);

            $thisish       = parse_ish($ISHHDR);

            $pdat->ish[]   = json_decode(json_encode($thisish));
            if (json_last_error() !== JSON_ERROR_NONE) {
                lognlsev(2, ERROR, "............ JSON encode+decode ish for patient failed: " . json_last_error_msg());
            }
            // echo "---------------\n";var_dump($ISHHDR);echo "---------------\n";var_dump($pdat->ish);
        }
    }

    // get all Laboratory Categories from CS/CM
    $tmplabels = codesystem_designations("cs-synthea-laboratory-category", "synonym");
    static $LABORATORYCATEGORIES = array();
    foreach (codesystem_codes("cs-synthea-laboratory-category") as $code => $category) {
        $loinc = map_concept($code, "cm-laboratory-category-to-loinc");
        $LABORATORYCATEGORIES[$category] = [
            $labels[$code][0] ?? $category,
            $loinc['code'] ?? '',
            $loinc['display'] ?? '',
        ];
    }


    // -------------------------------------------------------------------------
    // FSH/CDA EMISSION
    // Call emitFSH() for each requested artifact type. Track per-artifact
    // counts for the statistics file and running totals.
    // -------------------------------------------------------------------------
    lognl(2, "...... emitting artifact(s)\n");
    $allcount = 0;
    $stat     = array();
    foreach ($ARTIFACTS as $a) {
        lognl(2, "......... for $a\n");
        if ($a === "AZ") {
            $count = emitCDA($pdat, $a);
        } else {
            $count = emitFSH($pdat, $a);
        }
        $allcount += $count;
        lognl(3, "............ # of examples emitted: $count\n");
        $stat[$a] = $count;
    }

    // -------------------------------------------------------------------------
    // STATISTICS RECORD
    // Append one row per patient to the run's statistics CSV.
    // Format: gender;age;country;eci;storyid;lat;long;name;<ART1_count>;...
    // NOTE: $pdat->match appears twice in the current format — this is a known
    // bug; the second occurrence should be a separate storyid-related field.
    // -------------------------------------------------------------------------
    $statline = "$pdat->gender;$pdat->age;$pdat->country;$pdat->eci;$pdat->match;$pdat->match;$pdat->latitude;$pdat->longitude;$pdat->name;";
    foreach ($ARTIFACTS as $a) {
        if (isset($stat[$a])) $statline .= $stat[$a];
        $statline .= ";";
    }
    $statline = before_last(";", $statline) . "\n";
    file_put_contents($THESTATSFILE, $statline, FILE_APPEND);

    /* Log per-patient success or failure */
    if ($allcount > 0) {
        lognlsev(1, SUCCESS, "... *** round #$round: $allcount example file" .
            ($allcount === 1 ? "" : "s") .
            " for " . implode(" ", $pdat->given) . " " . $pdat->family .
            " (" . $pdat->age . " yr) with ECI " . $pdat->eci . " emitted.");
        $TOTALEXAMPLEFILES += $allcount;
    } else {
        lognlsev(1, ERROR, "... +++ round #$round: NO example file" .
            ($allcount === 1 ? "" : "s") .
            " for " . implode(" ", $pdat->given) . " " . $pdat->family .
            " (" . $pdat->age . " yr) with ECI " . $pdat->eci . " emitted.");
    }
}

/* Close the clinical candidates file after the patient loop */
fclose($clinicalcandidateshandle);

if (count($STORIESWITHOUTBIRTHDATE) > 0) {
    lognlsev(1, ERROR, "... +++ " . count($STORIESWITHOUTBIRTHDATE) .
        " re-run patient(s) without a story birthdate in patients.csv: " .
        implode("; ", $STORIESWITHOUTBIRTHDATE));
}


// ============================================================================
// PHASE II — POST-PROCESSING
// For each artifact type, run the corresponding synderai-make-fhir.sh <ARTIFACT>
// shell script (if it exists) to compile FSH → FHIR JSON/XML.
// Only executed when at least one FSH file was emitted in Phase I.
// ============================================================================

if ($TOTALEXAMPLEFILES > 0 and $PERFORMPOSTPROCESSING) {
    lognl(1, "*** Phase II: post-processing by creating FHIR from FSH and copy results" .
        ($PERFORMVALIDATION ? "" : " (SUSHI only, validation disabled)"));
    foreach ($ARTIFACTS as $a) {
        if (is_file("synderai-make-fhir.sh")) {
            $result = liveExecuteCommand(($PERFORMVALIDATION ? "" : "SYNDERAI_NOVALIDATE=1 ") . "sh synderai-make-fhir.sh $a");
            if ($result['exit_status'] === 0) {
                lognlsev(1, SUCCESS, "... post-processing for $a succeeded");
            } else {
                lognlsev(1, ERROR, "... post-processing for $a failed");
            }
        } else {
            lognlsev(1, WARNING, "... no post-processing instructions for $a yet (missing synderai-make-fhir.sh)");
        }
    }
    lognlsev(1, SUCCESS, "*** konec");
} else {
    lognl(1, "+++ Phase II: post-processing omitted as there were no example files emitted for any candidate or post-processing was disabled");
    if ($PERFORMPOSTPROCESSING)
        lognlsev(1, ERROR, "*** konec (with errors)");
    else
        lognlsev(1, SUCCESS, "*** konec");
}

exit;


// ============================================================================
// FUNCTIONS
// ============================================================================


/**
 * Generate FSH/CDA example file(s) for a single patient and one artifact type.
 *
 * This function is the core FSH assembly engine. It is called once per patient
 * per artifact type and handles the three supported artifact types (HDR, EPS,
 * LAB) through separate code paths. Each path:
 *   1. Assembles section data by including section/*.php assemblers.
 *   2. Calls twigit() to render Twig templates into FSH strings.
 *   3. Concatenates all FSH fragments into a single output string.
 *   4. Writes the output to FSHOUTPUTDIR/<ARTIFACT>/__<eci>-<type>-example.fsh.
 *
 * ---- HDR path ---------------------------------------------------------------
 * Iterates over $pdat->ish (one entry per hospital stay). For each stay:
 *   - Initialises encounter, hospital, author, and requester instance IDs.
 *   - Includes sections/hdr.php to populate $sections[].
 *   - Renders patient, encounter, hospital, composition, provenance, and
 *     device Twig templates.
 *   - Writes one .fsh file per stay.
 *
 * ---- EPS path ---------------------------------------------------------------
 * Single pass per patient:
 *   - Finds the nearest individual practitioner from $SYNTHETICPROVIDERS and
 *     adds their name to $pdat->provider.
 *   - Includes all EPS section assemblers (condition, medication, immunization,
 *     procedure, allergyintolerance, careplan, vitalsign, pregnancy,
 *     recentlabobservationEPS, device).
 *   - Renders composition, bundle, provenance, patient, and PCP Twig templates.
 *   - Uses the most recent lab observation date as the composition date.
 *   - Writes one .fsh file.
 *
 * ---- LAB path ---------------------------------------------------------------
 * One FSH file per distinct lab result date:
 *   - For each date in $pdat->labobservations:
 *     - Emits patient, requester, service request, and lab observation FSH.
 *     - Optionally appends an AI-generated lab conclusion as an annotation
 *       section (when $pdat->labconclusion[$date] is set).
 *     - Creates a laboratory organisation FSH fragment.
 *     - Renders diagnostic report, composition, provenance, device, and
 *       bundle Twig templates.
 *     - Writes one .fsh file per date, named with a sequential counter and
 *       the date suffix.
 *
 * @global array $COMPONENTS          Artifact → required component names map.
 * @global array $SYNTHETICPROVIDERS  Synthetic practitioner records.
 *
 * @param  object $pdat          Patient data object (stdClass). Must have at
 *                                minimum: eci, given, family, age, gender,
 *                                country, countryname, latitude, longitude,
 *                                instanceid (set inside this function).
 *                                Additional properties are set by getter includes.
 * @param  string $thisartifact  Artifact type code: "HDR", "EPS", or "LAB".
 *
 * @return int  Number of FSH files written for this patient/artifact combination.
 */
function emitFSH($pdat, $thisartifact) {

    global $COMPONENTS;
    global $SYNTHETICPROVIDERS;
    global $PROCESSISH;
    global $LABORATORYCATEGORIES;

    $sections    = array();

    // Build composite patient name for convenient use in templates
    $pdat->name = (is_array($pdat->given) ? implode(" ", $pdat->given) : $pdat->given) . " " . $pdat->family;

    // =========================================================================
    // HDR ARTIFACT PATH
    // Process each ISH definition stored in $pdat->ish (one per hospital stay).
    // =========================================================================
    if ($thisartifact === "HDR") {

        // emit all HDRs
        $outputcount = 0;

        if ($PROCESSISH) {
            // all the pdat collected so far is "the ISH"
            $allishdat = json_decode(json_encode( [ $pdat ] ));
            if (json_last_error() !== JSON_ERROR_NONE) {
                lognlsev(2, ERROR, "............ JSON encode+decode ish for patient failed: " . json_last_error_msg());
            }
        } else {
            $allishdat = isset($pdat->ish) ? $pdat->ish : NULL;
        }

        if ($allishdat) {
            foreach ($allishdat as $thisStayISH) {

                // Assign fresh UUIDs to all FHIR resource instances for this stay
                $pdat->instanceid = uuid();

                $hdrencounter = $thisStayISH->encounter;
                $hdrencounter->instanceid = uuid();
                $hdrencounter->instancerole = uuid();

                $hdrhospital = $thisStayISH->hospital;
                $hdrhospital->instanceid = uuid();
                $hdrhospital->instancerole = uuid();
                $hdrhospital->instancepractitioner = uuid();
                $hdrhospital->instanceorganization = uuid();
                // var_dump($hdrhospital);

                // Build HDR sections from the ISH definition
                lognl(2, "............ " . "Hospital Dicharge Report " .
                    $hdrencounter->start . " to " . $hdrencounter->end . "\n");
                $sections = array();
                include("sections/hdr.php");

                // Render core FHIR resource FSH strings
                list($FSHPAT) = twigit([
                    "patient" => $pdat
                ], "patient-eu-core");
                list($FSHENC) = twigit([
                    "patient" => $pdat,
                    "encounter" => $hdrencounter,
                    "hospital" => $hdrhospital
                ], "encounter-eu-hdr");
                list($FSHHOS) = twigit([
                    "patient" => $pdat,
                    "encounter" => $hdrencounter,
                    "hospital" => $hdrhospital
                ], "provider-as-hospital");

                // Provenance: covers patient, hospital role, practitioner, organisation
                $targets = [];
                $targets[] = $pdat->instanceid;
                $targets[] = $hdrhospital->instancerole;
                $targets[] = $hdrhospital->instancepractitioner;
                $targets[] = $hdrhospital->instanceorganization;
                $provenance = [
                    "deviceid" => uuid(),
                    "provenanceid" => uuid(),
                    "date" => date('Y-m-d\TH:i:s\Z'),
                    "targets" => $targets
                ];
                list($FSHPROVDEV) = twigit(["provenance" => $provenance], "device-and-provenance");

                // var_dump($hdrencounter);

                $composition = [
                    "instanceid" => uuid(),
                    "identifier" => uuid(),
                    "date" => $hdrencounter->end
                ];
                // NOTE: composition-eu-hdr template is used here — should be a HDR-specific template
                list($FSHCMP) = twigit([
                    "patient" => $pdat,
                    "provider" => $hdrhospital,
                    // CompositionEuHdr requires encounter 1..1; the template
                    // could not set it because it never received the encounter
                    "encounter" => $hdrencounter,
                    "sections" => $sections,
                    "composition" => $composition
                ], "composition-eu-hdr");

                // Prepare Bundle metadata
                $bundle = [
                    "instanceid" => uuid(),
                    "identifier" => uuid()
                ];

                // Render the HDR FHIR Bundle
                list($FSHBNDL) = twigit([
                    "patient" => $pdat,
                    "bundle" => $bundle,
                    "composition" => $composition,
                    "hospital" => $hdrhospital,
                    "encounter" => $hdrencounter,
                    "sections" => $sections,
                    "provenance" => $provenance
                ], "bundle-eu-hdr");
                //var_dump($sections["sectionSignificantResults"]["entries"]);exit;
                //var_dump($FSHBNDL);//exit;

                $OUTFSH = $FSHBNDL . $FSHCMP . $FSHPAT . $FSHENC . $FSHHOS . $FSHPROVDEV;
                $OUTFSH = applyCorrectionsOnAIflawsInFSH($OUTFSH);
                if (!is_dir(FSHOUTPUTDIR . "/$thisartifact"))
                    mkdir(FSHOUTPUTDIR . "/$thisartifact");
                $outputcount++;
                $fn = FSHOUTPUTDIR . "/$thisartifact/__" . $pdat->eci .
                    "-hdr-example-$outputcount-" . substr($hdrencounter->end, 0, 10) . ".fsh";
                file_put_contents($fn, $OUTFSH);
            }
        } else
            lognlsev(2, WARNING, "............ No hospital stay detectable, skipping HDR for this patient.");
    }

    // =========================================================================
    // EPS ARTIFACT PATH
    // Single FSH file per patient covering all EPS sections.
    // =========================================================================
    if ($thisartifact === "EPS") {

        // count all emited all EPSs
        $outputcount = 0;

        /**
         * Condition summarisation for the patient summary.
         *
         * @see lib/filter-and-adapt-conditions.php
         * @see https://synderai.net/index.php?menu=epsca
         */
        
        // Assign a fresh resource instance ID for this EPS
        $pdat->instanceid = uuid();
        list($FSHPAT) = twigit(["patient" => $pdat], "patient-eps");

        // Locate and enrich the primary-care provider record with instance IDs
        if ($pdat->provider !== NULL) {
            $pdat->provider["instancerole"]     = uuid();
            $pdat->provider["instanceroleorg"]  = uuid();
            $pdat->provider["orgidentifier"]    = uuid();
            $pdat->provider["providerorgname"]  = $pdat->provider["name"];
            $pdat->provider["instanceprovider"] = uuid();

            // Find the nearest individual practitioner from the global provider list
            $providerdistkm        = 384400;  // initialise to lunar distance
            $closestproviderperson = NULL;
            foreach ($SYNTHETICPROVIDERS as $sp) {
                $dist = distance($pdat->latitude, $pdat->longitude, $sp["lat"], $sp["long"]);
                if ($dist < $providerdistkm) {
                    $providerdistkm        = $dist;
                    $closestproviderperson = $sp;
                }
            }
            $hprovider = NULL;
            if ($closestproviderperson !== NULL) {
                $hprovider = [
                    "prefix"   => $closestproviderperson["prefix"],
                    "given"    => $closestproviderperson["given"],
                    "family"   => $closestproviderperson["family"],
                    "distance" => round($providerdistkm),
                ];
            }
            $pdat->provider["providernameprefix"] = $hprovider["prefix"];
            $pdat->provider["providernamegiven"]  = $hprovider["given"];
            $pdat->provider["providernamefamily"] = $hprovider["family"];

            list($FSHPCP) = twigit(["provider" => $pdat->provider], "provider-as-primarycarephysician-eps");
        } else {
            $FSHPCP = "";
            lognlsev(3, WARNING, "......... +++ No provider as primary care physician found for " . $pdat->name . "\n");
        }

        // Include all EPS section assemblers
        include("sections/condition.php");
        $thispatientid = $pdat->instanceid;
        include("sections/medication.php");
        include("sections/immunization.php");
        include("sections/procedure.php");
        include("sections/allergyintolerance.php");
        include("sections/careplan.php");
        include("sections/vitalsign.php");
        include("sections/pregnancy.php");
        include("sections/recentlabobservationEPS.php");
        include("sections/device.php");

        // Include randomly Clinical Research Study Data 
        // fake research study if about diabetes mellitus type 2
        // so only include patients that have a diagnosis of diabetes mellitus type 2
        // which is SNOMED 44054006 Diabetes mellitus type 2 (disorder)
        // and only 50/50 of them, not everybody
        $doresearchstudyaddition = FALSE;
        foreach ($pdat->conditions as $sdata) {
            if ($sdata["code"]["code"] === "44054006") {
                // var_dump($sdata);
                if (rand(1, 100) > 50) {
                    lognl(2, "............ patient elegible for research study...");
                    $doresearchstudyaddition = TRUE;
                }
            }
        }
        if ($doresearchstudyaddition)
            include("sections/researchstudyandsubject.php");

        // evaluate the report date
        $maxfoundix = evaluateReportDate($pdat);

        $composition = [
            "instanceid" => uuid(),
            "identifier" => uuid(),
            "date"       => $maxfoundix
        ];
        list($FSHCMP) = twigit([
            "patient"     => $pdat,
            "provider"    => $pdat->provider,
            "sections"    => $sections,
            "composition" => $composition
        ], "composition-eu-eps");

        // Concatenate all section FSH
        $FSHSEC = "";
        foreach ($sections as $section) $FSHSEC .= $section["fsh"];

        // Provenance covers patient, composition, and provider roles
        $targets   = [];
        $targets[] = $pdat->instanceid;
        $targets[] = $composition["instanceid"];
        $targets[] = $pdat->provider["instancerole"];
        $targets[] = $pdat->provider["instanceroleorg"];
        $targets[] = $pdat->provider["instanceprovider"];
        $provenance = [
            "deviceid"     => uuid(),
            "provenanceid" => uuid(),
            "date"         => $composition["date"],
            "targets"      => $targets
        ];
        list($FSHPROVDEV) = twigit(["provenance" => $provenance], "device-and-provenance");

        // Prepare Bundle metadata
        $bundle = ["instanceid" => uuid(), "identifier" => uuid()];

        // Render the EPS FHIR Bundle
        list($FSHBNDL) = twigit([
            "patient"     => $pdat,
            "bundle"      => $bundle,
            "composition" => $composition,
            "provider"    => $pdat->provider,
            "sections"    => $sections,
            "provenance"  => $provenance
        ], "bundle-eu-eps");

        $OUTFSH = $FSHBNDL . $FSHCMP . $FSHPAT . $FSHPCP . $FSHSEC . $FSHPROVDEV;
        $OUTFSH = applyCorrectionsOnAIflawsInFSH($OUTFSH);
        if (!is_dir(FSHOUTPUTDIR . "/$thisartifact")) mkdir(FSHOUTPUTDIR . "/$thisartifact");
        $fn = FSHOUTPUTDIR . "/$thisartifact/__" . $pdat->eci . "-eps-example.fsh";
        file_put_contents($fn, $OUTFSH);
        $outputcount++;

        lognl(3, "............ generated...");
    }

    // =========================================================================
    // LAB ARTIFACT PATH
    // One FSH file per distinct lab result date in $pdat->labobservations.
    // =========================================================================
    if ($thisartifact === "LAB") {

        // emit all EPSs
        $outputcount = 0;

        $overallsetofdates = $pdat->labobservations === NULL ? [] : array_keys($pdat->labobservations);

        foreach ($overallsetofdates as $thisroundate) {

            // Each lab report date gets a fresh patient instance ID
            $pdat->instanceid = uuid();
            list($FSHPAT) = twigit(["patient" => $pdat], "patient-eu-core");

            // Include the lab observation section assembler for this date
            $LABFILTERDATE = $thisroundate;
            include("sections/labobservation.php");
            $thisroundlabresultcount = count($pdat->labresults[$thisroundate]);

            // Emit the primary-care facility as the service requester (if available)
            if ($pdat->provider !== NULL) {
                $requester = [
                    "instancerole"  => uuid(),
                    "instanceorg"   => uuid(),
                    "orgidentifier" => uuid(),
                    "orgname"       => $pdat->provider["name"]
                ];
                list($FSHrequester) = twigit(
                    [
                        "requester" => $requester, 
                        "provider" => $pdat->provider
                    ], "provider-as-requester-eu-lab"
                );
            } else {
                $requester    = NULL;
                $FSHrequester = "";
                lognlsev(3, WARNING, "......... +++ No provider as requester found for " . $pdat->name . "\n");
            }

            // Render the FHIR ServiceRequest for this lab round
            $servicerequest["instanceid"] = uuid();
            list($FSHsvrq) = twigit([
                "instanceid"   => $servicerequest["instanceid"],
                "srvqidentifier" => uuid(),
                "requester"    => $requester,
                "patient"      => $pdat,
                "specimenids"  => array_unique($pdat->specimenids[$thisroundate]),
                "conditions"   => $pdat->conditions
            ], "servicerequest-eu-lab");
            // var_dump($FSHsvrq);

            // Optionally include an AI-generated lab conclusion as an annotation section
            if (isset($pdat->labconclusion["$thisroundate"])) {
                $HTMLannotations  = "<tr><th>Conclusion and Recommendations based on this report and previous findings known to us: </th></tr>";
                $HTMLannotations .= "<tr><td>" . $pdat->labconclusion["$thisroundate"] . "</td></tr>";
                $sections['annotations'] = [
                    'title'   => 'Annotation comment',
                    'code'    => '$loinc#48767-8',
                    'display' => "Annotation comment [Interpretation] Narrative",
                    'text'    => "<h3>Annotation</h3> <table class='hl7__eu__lab__report'>$HTMLannotations</table>",
                    'entries' => array()
                ];
                lognl(4, "......... Annotation (" . substr($thisroundate, 0, 10) . "): " .
                    "\n------------" . $pdat->labconclusion["$thisroundate"] . "------------");
            }

            // Create a fake laboratory organisation for this report
            $laboratory = [
                "instancerole"         => uuid(),
                "instancepractitioner" => uuid(),
            ];
            list($FSHlaboratory) = twigit(["laboratory" => $laboratory], "provider-as-laboratory");

            // Render the FHIR Composition and DiagnosticReport
            $composition = [
                "instanceid" => uuid(),
                "identifier" => uuid(),
                "date"       => isset($thisroundate)
                    ? date('Y-m-d\TH:i:s\Z', strtotime($thisroundate))
                    : date('Y-m-d\TH:i:s\Z')
            ];
            $diagnosticreport = ["instanceid" => uuid(), "identifier" => uuid()];

            // make specimen IDs unique as they are associated with the LOINC class
            // where different classes can have the same specimen id and thus are not unique
            $uniqspecimenids = array_unique($pdat->specimenids[$thisroundate]);
            list($FSHdiagreport) = twigit([
                "composition"      => $composition,
                "patient"          => $pdat,
                "diagnosticreport" => $diagnosticreport,
                "specimenids"      => $uniqspecimenids,
                "results"          => $pdat->labresults[$thisroundate]
            ], "diagnostic-report-lab-eu");

            list($FSHcomposition) = twigit([
                "composition"      => $composition,
                "patient"          => $pdat,
                "results"          => $pdat->labresults[$thisroundate],
                "categories"       => $LABORATORYCATEGORIES,
                "requester"        => $requester,
                "laboratory"       => $laboratory,
                "diagnosticreport" => $diagnosticreport,
                "additionalsections" => $sections,
                "servicerequest"   => $servicerequest,
            ], "composition-lab-report-eu");

            // Prepare the FHIR Bundle
            $bundle = ["instanceid" => uuid(), "identifier" => uuid()];

            // Provenance targets: patient, bundle, composition, laboratory, requester roles
            $targets   = [];
            $targets[] = $pdat->instanceid;
            $targets[] = $composition["instanceid"];
            $targets[] = $laboratory["instancerole"];
            $targets[] = $laboratory["instancepractitioner"];
            $targets[] = $requester["instancerole"];
            $targets[] = $requester["instanceorg"];
            $provenance = [
                "deviceid"     => uuid(),
                "provenanceid" => uuid(),
                "date"         => $composition["date"],
                "targets"      => $targets
            ];
            list($FSHPROVDEV) = twigit(["provenance" => $provenance], "device-and-provenance");

            // Render the FHIR Bundle
            list($FSHbundle) = twigit([
                "bundle"                   => $bundle,
                "patient"                  => $pdat,
                "composition"              => $composition,
                "diagnosticreport"         => $diagnosticreport,
                "servicerequest"           => $servicerequest,
                "requesterrole"            => $requester["instancerole"],
                "requesterorg"             => $requester["instanceorg"],
                "specimenids"              => $uniqspecimenids,
                "results"                  => $pdat->labresults[$thisroundate],
                "provenance"               => $provenance,
                "laboratory"               => $laboratory
            ], "bundle-lab-report-eu");

            // Assemble and write the final FSH output file for this date
            $OUTFSH = $FSHbundle . $FSHcomposition . $FSHdiagreport . $FSHrequester . $FSHsvrq . $FSHPAT . $FSHlaboratory . $FSHPROVDEV;
            $thislabresultdatafsh = "";
            foreach ($pdat->labresults[$thisroundate] as $t) $thislabresultdatafsh .= $t["fsh"];
            $OUTFSH .= "\n\n" . $thislabresultdatafsh . "\n\n" . $pdat->specimenfsh[$thisroundate];
            $OUTFSH = applyCorrectionsOnAIflawsInFSH($OUTFSH);

            if (!is_dir(FSHOUTPUTDIR . "/$thisartifact")) mkdir(FSHOUTPUTDIR . "/$thisartifact");
            $outputcount++;
            $fn = FSHOUTPUTDIR . "/$thisartifact/__" . $pdat->eci .
                  "-lab-example-$outputcount-" . substr($thisroundate, 0, 10) . ".fsh";
            file_put_contents($fn, $OUTFSH);

            lognl(3, "............ #$outputcount generated, $thisroundlabresultcount item" .
                ($thisroundlabresultcount === 1 ? "" : "s") . "...");
        }
    }

    

    return $outputcount;
}

function emitCDA($pdat, $thisartifact) {

    $outputcount = 0;

    // =========================================================================
    // AZ ARTIFACT PATH
    // Emit CDA fragments
    // =========================================================================
    // emit all AZs
    if ($thisartifact === "AZ") {

        // invent a test BSN
        $pdat->bsn = generateBSN9999();
        
        // Build composite patient name for convenient use in templates
        $pdat->name = (is_array($pdat->given) ? implode(" ", $pdat->given) : $pdat->given) . " XXX_" . $pdat->family;

        // evaluate the report date
        $maxfoundix = evaluateReportDate($pdat);

        // Include all AZ section assemblers
        include("sections/az.php");

        // validate and pretty print the data
        libxml_use_internal_errors(true);
        libxml_clear_errors();
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->preserveWhiteSpace = false;
        $dom->formatOutput = true;
        if (!$dom->loadXML($OUTCDA, LIBXML_NONET)) {
            $msg = [];
            foreach (libxml_get_errors() as $e) {
                $msg[] = sprintf('Line %d: %s', $e->line, trim($e->message));
            }
            libxml_clear_errors();
            lognlsev(3, ERROR, "......... +++ XML not well-formed:\n" . implode("\n", $msg));
        }
        /* schema validation disabled for now
        if (!$dom->schemaValidate(__DIR__ . '/schema/CDA.xsd')) {
            $msg = [];
            foreach (libxml_get_errors() as $e) {
                $msg[] = sprintf('Zeile %d: %s', $e->line, trim($e->message));
            }
            libxml_clear_errors();
            throw new RuntimeException("Schemaverletzung:\n" . implode("\n", $msg));
        }
        */
        $xmlpretty = $dom->saveXML();
        if ($xmlpretty === false) {
            lognlsev(3, ERROR, "......... +++ XML serialization failed");
        } else {
            if (!is_dir(FSHOUTPUTDIR . "/$thisartifact"))
                mkdir(FSHOUTPUTDIR . "/$thisartifact");
            $fn = FSHOUTPUTDIR . "/$thisartifact/__" . $pdat->eci . "-az-example.cda.xml";
            file_put_contents($fn, $xmlpretty);
            // print_r($xmlpretty);
            $outputcount++;
        }
        
    }

    return $outputcount; 
}

/**
 * Execute a shell command and stream its output to the browser/console in real time.
 *
 * Opens the command via popen(), reads its combined stdout+stderr in 4 kB
 * chunks, echoes each chunk immediately, and collects the full output for
 * post-processing. The exit status is extracted from a sentinel "Exit status: N"
 * line appended to the command via shell parameter expansion.
 *
 * All existing output buffers are flushed before the command runs to ensure
 * live streaming is not blocked by PHP output buffering.
 *
 * @param  string $cmd  Shell command to execute (passed to popen via sh -c).
 *
 * @return array  Two-element associative array:
 *                  'exit_status' => int     Exit code of the executed command.
 *                  'output'      => string  Full command output with the
 *                                           "Exit status: N" sentinel removed.
 */
function liveExecuteCommand($cmd) {

    while (@ob_end_flush()); // flush all existing output buffers

    $proc = popen("$cmd 2>&1 ; echo Exit status: $?", 'r');

    $live_output     = "";
    $complete_output = "";

    while (!feof($proc)) {
        $live_output     = fread($proc, 4096);
        $complete_output = $complete_output . $live_output;
        echo "$live_output";
        @flush();
    }

    pclose($proc);

    // Extract the exit status appended as "Exit status: N"
    // var_dump($complete_output);
    preg_match('/[0-9]+$/', $complete_output, $matches);

    $matches0 = isset($matches[0]) ? intval($matches[0]) : 0;
    return array(
        'exit_status' => $matches0,
        'output'      => str_replace("Exit status: " . $matches0, '', $complete_output)
    );
}


/**
 * Parse CLI options and throw on any unrecognised flags.
 *
 * Wraps PHP's getopt() to add strict validation: any option present in $argv
 * that is not declared in $shortOpts or $longOpts causes an
 * InvalidArgumentException to be thrown, allowing the caller to display a
 * clean error message and exit rather than silently ignoring unknown flags.
 *
 * Short option syntax (same as getopt()):
 *   "v"   — flag, no value
 *   "o:"  — required value
 *   "f::" — optional value
 *
 * Long option syntax (same as getopt()):
 *   "verbose"   — flag, no value
 *   "output:"   — required value
 *   "format::"  — optional value
 *
 * @param  string   $shortOpts  Short option string passed directly to getopt().
 * @param  string[] $longOpts   Long option array passed directly to getopt().
 *
 * @return array  Parsed options in the same format as getopt(): keys are option
 *                names (without leading dashes), values are the option value or
 *                FALSE for flag options.
 *
 * @throws \InvalidArgumentException  If one or more unrecognised options are
 *                                    present in $argv.
 * @throws \RuntimeException          If getopt() itself fails (returns false).
 */
function parseCLiOptions($shortOpts, array $longOpts): array {

    $optind = 0;
    $parsed = getopt($shortOpts, $longOpts, $optind);

    if ($parsed === false) {
        throw new \RuntimeException('getopt() failed to parse arguments.');
    }

    // Build the set of allowed option strings by stripping ':' / '::' suffixes
    $allowedLong = array_map(
        fn(string $o): string => '--' . rtrim($o, ':'),
        $longOpts
    );

    $allowedShort = [];
    $len = strlen($shortOpts);
    for ($i = 0; $i < $len; $i++) {
        $char = $shortOpts[$i];
        if ($char === ':') continue;  // skip value markers
        $allowedShort[] = '-' . $char;
    }

    $allowed = array_merge($allowedLong, $allowedShort);

    // Scan $argv for what was actually passed, normalising to "--option" form
    $passedOptions = [];
    foreach (array_slice($GLOBALS['argv'], 1) as $arg) {
        if ($arg === '--') break;  // end-of-options marker

        if (str_starts_with($arg, '--')) {
            // "--option" or "--option=value" → extract "--option"
            $passedOptions[] = '--' . explode('=', substr($arg, 2), 2)[0];
        } elseif (str_starts_with($arg, '-') && strlen($arg) >= 2 && $arg[1] !== '-') {
            // "-v" or combined "-abc" short flags
            $flags = substr($arg, 1);
            foreach (str_split($flags) as $flag) {
                $passedOptions[] = '-' . $flag;
                // If this flag expects a value, the rest of the string is that value
                $pos = strpos($shortOpts, $flag);
                if ($pos !== false && isset($shortOpts[$pos + 1]) && $shortOpts[$pos + 1] === ':')
                    break;
            }
        }
    }

    $unknown = array_diff($passedOptions, $allowed);
    if (!empty($unknown)) {
        throw new \InvalidArgumentException(
            'Unknown option(s): ' . implode(', ', $unknown)
        );
    }

    return $parsed;
}