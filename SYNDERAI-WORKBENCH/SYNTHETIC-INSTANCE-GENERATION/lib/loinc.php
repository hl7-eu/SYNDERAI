<?php

/**
 * LOINC Concept Property Resolver
 *
 * Resolves a LOINC concept code to its human-readable properties by querying
 * the ART-DECOR terminology server. Results are cached locally (via the cache
 * helpers in cache.php) to avoid redundant network requests across runs.
 *
 * External dependencies:
 *   - ART-DECOR API  https://art-decor.org/exist/apps/api/terminology/
 *   - cache.php      inCACHE() / toCACHE() helpers
 *   - CACHEITEMSEPARATOR  constant used to delimit fields within a cache entry
 *
 * OID 2.16.840.1.113883.6.1 is the registered OID for the LOINC code system.
 *
 * Returned property array shape (all keys always present):
 * [
 *   "code"    => string   LOINC concept code (e.g. "8867-4")
 *   "display" => string   en-US preferred designation
 *   "class"   => string   LOINC class (e.g. "VITAL_SIGNS", "CHEM")
 *   "system"  => string   Measurement system / specimen (from LFSN designation)
 * ]
 */


/**
 * Retrieve clinical properties for a LOINC concept code.
 *
 * Resolution follows a two-stage strategy:
 *
 *   1. **Cache hit** — if the code has been resolved before, the cached
 *      pipe-delimited record is split on CACHEITEMSEPARATOR and returned
 *      immediately. No network request is made.
 *
 *   2. **Live lookup** — the ART-DECOR REST API is queried for the concept
 *      in XML format. On a successful HTTP 200 response, the function extracts:
 *        - the preferred en-US designation
 *        - the LOINC class
 *        - the measurement system (from the LFSN designation)
 *      The result is then written to the cache and returned.
 *
 *      Non-200 HTTP responses cause the function to return void (implicit NULL)
 *      as no explicit fallback is implemented for error cases.
 *
 * Differences from get_SNOMED_properties():
 *   - Simpler XML structure: no relation-type traversal needed.
 *   - No empty-input guard: passing an empty string will still trigger a
 *     (pointless) API call.
 *   - No retry loop on the HTTP status code.
 *   - No handling for inactive / retired concepts.
 *
 * @param  string $c  LOINC concept code (e.g. "8867-4" for heart rate).
 *
 * @return array|void  Associative array on success, or void (implicit NULL)
 *                     if the API returns a non-200 response. Array keys:
 *                     - "code"    (string)  The LOINC code.
 *                     - "display" (string)  Preferred en-US designation.
 *                     - "class"   (string)  LOINC class category.
 *                     - "system"  (string)  Measurement system / specimen.
 */
function get_LOINC_properties($c) {

    // Stage 1: guard against empty input
    if (strlen($c) === 0) return [
        "code"    => "",
        "display" => "",
        "class"   =>"",
        "system"  => ""
    ];

    // -------------------------------------------------------------------------
    // Stage 2: cache lookup
    // -------------------------------------------------------------------------
    $sincache = inCACHE("loinc", $c);
    if ($sincache !== FALSE) {
        // Cache hit — split the stored pipe-delimited record back into fields.
        // Field order in cache: code | display | class | system
        $item = explode(CACHEITEMSEPARATOR, $sincache);
        return [
            "code"    => $item[0],
            "display" => $item[1],
            "class"   => $item[2],
            "system"  => trim($item[3])
        ];
    }

    // -------------------------------------------------------------------------
    // Stage 3: live lookup via ART-DECOR terminology API
    //
    // Endpoint pattern:
    //   GET https://art-decor.org/exist/apps/api/terminology/
    //           codesystem/2.16.840.1.113883.6.1/concept/{code}
    //           ?language=en-US&format=xml
    //
    // OID 2.16.840.1.113883.6.1 is the registered OID for LOINC.
    // -------------------------------------------------------------------------
    $curl = curl_init();
    $url  = "https://art-decor.org/exist/apps/api/terminology/codesystem/2.16.840.1.113883.6.1/concept/"
          . $c
          . "?language=en-US&format=xml";

    curl_setopt_array($curl, [
        CURLOPT_URL            => $url,
        CURLOPT_HTTPHEADER     => [
            'Accept: application/xml',
            'Content-Type: application/xml',
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 120,   // seconds
        // For curl (OpenAI / Claude API / terminology API)
        CURLOPT_CONNECTTIMEOUT => 10,
        // And critically, enable low-speed abort so dead sockets break:
        CURLOPT_LOW_SPEED_LIMIT => 1,
        CURLOPT_LOW_SPEED_TIME => 60
    ]);

    $maxretries = 3;
    $code       = -1;
    // Re-read the HTTP status code up to 3 times (curl_exec is called only once;
    // this loop guards against a transient -1 return from curl_getinfo).
    while (200 !== $code && $maxretries-- > 0) {
        $response = curl_exec($curl);
        $code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    }

    if (200 === $code) {
        $xml = simplexml_load_string($response);

        // Preferred en-US designation
        $cinfo         = $xml->xpath("/concept/designation[@lang='en-US'][@use='pref']");
        $preferredTerm = isset($cinfo[0]) ? (string) $cinfo[0] : "";

        // LOINC class (e.g. "VITAL_SIGNS", "CHEM", "MICRO")
        $cinfo = $xml->xpath("/concept/loinc/class");
        $class = isset($cinfo[0]) ? trim((string) $cinfo[0]) : "";

        // Measurement system / specimen from the LFSN (Long Fully Specified Name) designation
        $cinfo  = $xml->xpath("/concept/designation[@lang='en-US'][@use='lfsn']/system");
        $system = isset($cinfo[0]) ? trim((string) $cinfo[0]) : "";

        // Persist to cache so subsequent runs skip the API call.
        // Cache record format (fields separated by CACHEITEMSEPARATOR):
        //   code | preferredTerm | class | system
        //
        toCACHE("loinc", $c,   // TODO: fix to toCACHE("loinc", ...)
            $c             . CACHEITEMSEPARATOR .
            $preferredTerm . CACHEITEMSEPARATOR .
            $class         . CACHEITEMSEPARATOR .
            $system        . "\n"
        );

        return [
            "code"    => trim($c),
            "display" => trim($preferredTerm),
            "class"   => trim($class),
            "system"  => trim($system),
        ];

        // Non-200 responses fall through and return void (implicit NULL).
        // Consider adding an explicit error return or log entry here.
    }
}

/**
 * LOINC Vital Signs Code detector
 *
 * Returns TRUE when the submitted code is a vital signs code
 * in order to use the correct category
 * category[VSCat].coding = $observation-category#vital-signs
 * 
 * https://github.com/hl7-eu/SYNDERAI/issues/100
 */
function isVitaLSignCode($c) {
    global $VITALSIGNSCODES;
    $code = is_array($c) ? ($c["code"] ?? "") : (string) $c;
    $code = trim($code);
    return $code !== "" && isset($VITALSIGNSCODES[$code]);
}

/**
 * Replacement for a Synthea LOINC code that does not fit its result type, or
 * NULL. Applied in getters/labobservations.php before the LOINC lookup.
 *
 * Each entry holds only for a coded result (Synthea result type "text"); a
 * numeric result keeps its code. The list belongs in an ART-DECOR ConceptMap
 * once there is one for Synthea lab code corrections.
 *
 *   5769-5  Bacteria [#/area] in Urine sediment (Qn) with a presence finding
 *           -> 25145-4 Bacteria [Presence] in Urine sediment            #189
 *   94531-1 SARS-CoV-2 RNA panel, on a single result (Detected / Not detected)
 *           -> 94500-6 SARS-CoV-2 RNA [Presence] in Respiratory system
 *              specimen by NAA with probe detection                       #190
 *   88262-1 Gram positive blood culture panel, on a single coded result
 *           -> 600-7 Bacteria identified in Blood by Culture              #199
 *
 * @param string $loinc       LOINC code from observations.csv
 * @param string $resulttype  Synthea TYPE column ("numeric", "text", ...)
 */
function labCodeRemap($loinc, $resulttype) {
    static $codedonly = [
        '5769-5'  => '25145-4',
        '94531-1' => '94500-6',
        '88262-1' => '600-7',
    ];
    $loinc = trim((string) $loinc);
    if (trim((string) $resulttype) !== 'text') return NULL;
    return $codedonly[$loinc] ?? NULL;
}
