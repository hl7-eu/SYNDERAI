# manual validation using the FHIR JAVA validator
# java -jar validator_cli.jar -version 4.0 ./validation/*.json -ig hl7.fhir.eu.hdr#dev -profile http://hl7.eu/fhir/hdr/StructureDefinition/bundle-eu-hdr -html-output ./validation/validation.html
# KH 20250512 20250901 20260309 20261207 (-language en, UTF-8 output)

# validates all Bundle*json in the corresponding directory, we move to that source otherwise the validator fails
# output to HTML in HOME directory

exit # no validator_cli for now

case "$1" in
    LAB)
        ARTIFACT=LAB
        OUT=_validation-LAB.html
        SDIR=../RECENT-RESULTS/LAB
        FILES=Bundle-*.json
        IG='hl7.fhir.eu.laboratory#current'
        PROFILE=http://hl7.eu/fhir/laboratory/StructureDefinition/Bundle-eu-lab	
        ;;
    EPS)
        ARTIFACT=EPS
        OUT=_validation-EPS.html
        SDIR=../RECENT-RESULTS/EPS
        FILES=Bundle-*.json
        IG='hl7.fhir.eu.eps#current'
        PROFILE=http://hl7.eu/fhir/eps/StructureDefinition/bundle-eu-eps
        ;;
    HDR)
        ARTIFACT=HDR
        OUT=_validation-HDR.html
        SDIR=../RECENT-RESULTS/HDR
        FILES=Bundle-*.json
        IG='hl7.fhir.eu.hdr#1.0.0-alpha'
        PROFILE=http://hl7.eu/fhir/hdr/StructureDefinition/bundle-eu-hdr
        ;;
esac
if [ -z "$OUT" ]
then
   echo "Must specify spec to validate LAB, EPS or HDR";
   exit;
fi

# if TX is set to "-tx n/a" no external terminology validation takes place, otherwise set it to ""
TX="-tx n/a"
TX="-tx http://tx.fhir.org/r4"

# store HOME directory
HOME=`pwd`

# the validator in HOME
VALIDATOR=$HOME/validator_cli.jar

# color presets
RED='\033[0;31m'   # Red
GREEN='\033[0;32m' # Green
BLUE='\033[0;34m'  # Blue
WHITE='\033[0;37m' # White
REDBG='\033[41m'   # Red bg
GREENBG='\033[42m' # Green bg
BLUEBG='\033[44m'  # Blue bg
NC='\033[m'        # No Color

# now go to the source folder
cd $SDIR

echo "${WHITE}${BLUEBG}VALIDATING ${ARTIFACT} INSTANCES OF IG $IG$NC ($TX)"
echo "---------------------------$BLUE"
ls $FILES
echo "$NC---------------------------"
# -language en: displays are checked against English; without it the validator
#   uses the system language (e.g. German) and reports every LOINC display as wrong
# -Dfile.encoding=UTF-8: messages with umlauts and accents are written correctly
java -Dfile.encoding=UTF-8 -jar $VALIDATOR -version 4.0.1 -locale en-US -language en $FILES -ig $IG $TX -allow-example-urls -display-issues-are-warnings  -profile $PROFILE -html-output $HOME/$OUT
if [ $? -eq 0 ]; then
    echo ${WHITE}${GREENBG}VALIDATION SUCCEEDED $NC
else
    echo ${WHITE}${REDBG}VALIDATION FAILED $NC
fi

cd $HOME
# rename your own log file to _validate_${ARTIFACT}_done.txt as a semphore
mv _validate_${ARTIFACT}_log.txt _validate_${ARTIFACT}_done.txt