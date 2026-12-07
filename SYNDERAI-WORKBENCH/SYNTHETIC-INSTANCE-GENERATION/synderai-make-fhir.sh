# KH 20250512 20250901 20260309 20261205 (--novalidate via SYNDERAI_NOVALIDATE=1)
#    20261207 wait for the background tasks by PID instead of semaphore files
#    20261207 SUSHI log level via SYNDERAI_SUSHI_LOGLEVEL, SUSHI log in _sushi_<ARTIFACT>_log.txt,
#             exit status 1 when SUSHI reports errors
# copy artifacts Bundles from PEX to the associated master copy FSH input
# run sushi
# copy results and
# validate them

case "$1" in
    LAB)
        ARTIFACT=LAB
        MASTERCOPY=LAB-master-copy
        ;;
    EPS)
        ARTIFACT=EPS
        MASTERCOPY=EPS-master-copy
        ;;
    HDR)
        ARTIFACT=HDR
        MASTERCOPY=HDR-master-copy
        ;;
esac
if [ -z "$ARTIFACT" ]
then
   echo "Must specify spec to validate LAB, EPS or HDR";
   exit;
fi

SIC=`pwd`

echo "Post-processing I: Running sushi for FSH to FHIR for artifact type ${ARTIFACT}"
# delete old stuff
rm -rf ../FSH-FHIR-GENERATOR/${MASTERCOPY}/input/fsh/examples/*.fsh
# copy freshly generated JSON files
cp pex/${ARTIFACT}/*.fsh ../FSH-FHIR-GENERATOR/${MASTERCOPY}/input/fsh/examples/
# go to the master copy directory
cd ../FSH-FHIR-GENERATOR/${MASTERCOPY}/
pwd
# run sushi compiler
export NODE_OPTIONS="--max-old-space-size=10000"
SUSHI_LOGLEVEL="${SYNDERAI_SUSHI_LOGLEVEL:-info}"
case "$SUSHI_LOGLEVEL" in
    error|warn|info|debug) ;;
    *) echo "Unknown SUSHI log level '$SUSHI_LOGLEVEL', using info"; SUSHI_LOGLEVEL=info ;;
esac
SUSHI_LOG="$SIC/_sushi_${ARTIFACT}_log.txt"
SUSHI_STATUSFILE="$SIC/_sushi_${ARTIFACT}_status.txt"
rm -f "$SUSHI_LOG" "$SUSHI_STATUSFILE"
echo "... SUSHI log level ${SUSHI_LOGLEVEL}, log in ${SUSHI_LOG}"
# the exit status of sushi is kept in a file, a pipe into tee would lose it
{ sushi build . --log-level "$SUSHI_LOGLEVEL" 2>&1; echo $? > "$SUSHI_STATUSFILE"; } | tee "$SUSHI_LOG"
SUSHI_STATUS=$(cat "$SUSHI_STATUSFILE" 2>/dev/null || echo 1)
SUSHI_ERRORS=$(grep -c '^error' "$SUSHI_LOG" 2>/dev/null)
SUSHI_WARNINGS=$(grep -c '^warn' "$SUSHI_LOG" 2>/dev/null)
SUSHI_FAILED=0
if [ "$SUSHI_STATUS" != "0" ] || [ "${SUSHI_ERRORS:-0}" -gt 0 ]
then
    SUSHI_FAILED=1
fi
echo "... SUSHI finished: exit status ${SUSHI_STATUS}, ${SUSHI_ERRORS:-0} error(s), ${SUSHI_WARNINGS:-0} warning(s)"

echo "Post-processing II: Copying Bundles to results for artifact type ${ARTIFACT}"
# go back to home
cd $SIC
# empty previous stuff in recent results directory for this artifact
rm -rf ../RECENT-RESULTS/${ARTIFACT}/Bundle*.json
rm -rf ../RECENT-RESULTS/${ARTIFACT}/Bundle*.xml
# copy all sushi results to the recent results directory
cp ../FSH-FHIR-GENERATOR/${MASTERCOPY}/fsh-generated/resources/Bundle*.json ../RECENT-RESULTS/${ARTIFACT}/

echo "Post-processing III: Converting JSON Bundles to XML for artifact type ${ARTIFACT} (as background task)"
# home
# this batch will log to a file named _convert_${ARTIFACT}_log.txt as a semaphore
# when finished the batch renames the file to _convert_${ARTIFACT}_done.txt to indicate finish
rm -rf _convert_${ARTIFACT}_done.txt
cd $SIC
nohup sh synderai-convert-j2x.sh ${ARTIFACT} > _convert_${ARTIFACT}_log.txt 2>&1 &
CPID=$!
VPID=""

if [ "${SYNDERAI_NOVALIDATE:-0}" = "1" ]
then
    # synderai-v7.php --novalidate: SUSHI and conversion only
    echo "Post-processing IV: Validation skipped for ${ARTIFACT} (--novalidate)"
else
    echo "Post-processing IV: Validating all instances for ${ARTIFACT}  (as background task)"
    # home
    # this batch will produce a file named _validate_${ARTIFACT}_done.txt as a semphore, later wait for it...
    rm -rf _validate_${ARTIFACT}_done.txt
    cd $SIC
    # this batch will log to a file named _validate_${ARTIFACT}_log.txt as a semaphore
    # when finished the batch renames the file to _validate_${ARTIFACT}_done.txt to indicate finish
    nohup sh synderai-validate-fjv.sh ${ARTIFACT} > _validate_${ARTIFACT}_log.txt 2>&1 &
    VPID=$!
fi

# Wait for the background tasks themselves, not for their semaphore files: a task
# that ends early (synderai-validate-fjv.sh currently exits at its top) never
# writes _done.txt, and waiting for the file would never end.
echo "... waiting for conversion${VPID:+ and validation} to finish..."
wait $CPID
echo "... conversion done"
[ -f _convert_${ARTIFACT}_done.txt ] || echo "+++ conversion ended without _convert_${ARTIFACT}_done.txt, see _convert_${ARTIFACT}_log.txt"
if [ -n "$VPID" ]
then
    wait $VPID
    echo "... validation done"
    [ -f _validate_${ARTIFACT}_done.txt ] || echo "+++ validation ended without _validate_${ARTIFACT}_done.txt (validator disabled?), see _validate_${ARTIFACT}_log.txt"
fi
echo "... background tasks finished..."

# report SUSHI errors to the caller (synderai-v7.php logs post-processing as failed)
if [ "$SUSHI_FAILED" = "1" ]
then
    echo "+++ SUSHI reported ${SUSHI_ERRORS:-0} error(s) for ${ARTIFACT}, see ${SUSHI_LOG}:"
    grep -A2 '^error' "$SUSHI_LOG" | head -30
    exit 1
fi
exit 0
