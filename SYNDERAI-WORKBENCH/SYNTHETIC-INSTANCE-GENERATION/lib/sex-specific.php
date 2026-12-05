<?php
/*
 * Sex-specific clinical items.
 *
 * Some Synthea stories carry procedures that only make sense for the other
 * sex (mammography or "Discussion about pregnancy" for a man). The story's
 * gender matches the patient's, so the item itself is the defect. Items are
 * checked on their display and reason display; a match against the patient's
 * gender drops the item.
 */

const FEMALE_ONLY_TERMS = '/pregnan|mammogra|intrauterine|contracepti|cervical (smear|cytolog|screen)|cervix|' .
    'papanicolaou|\bpap\b|colposcop|\buter(us|ine)\b|ovar(y|ian)|episiotom|parturition|' .
    '(instrumental|vaginal|normal|spontaneous) delivery|ca?esarean|fetal|fetus|amniotic|chorionic|' .
    'antenatal|prenatal|postnatal|obstetric|vagin|hysterect|endometri|gynaecolog|gynecolog/i';

const MALE_ONLY_TERMS = '/prostat|vasectom|orchi(d|ect)|scrot|testi(s|cle|cular)|penile|penis|circumcis|' .
    'semen|sperm/i';

/**
 * TRUE if the item text belongs to the other sex than $gender ("male"/"female").
 */
function sexSpecificMismatch(string $gender, string ...$texts): bool
{
    $text = implode(" ", $texts);
    if ($gender === "male")   return preg_match(FEMALE_ONLY_TERMS, $text) === 1;
    if ($gender === "female") return preg_match(MALE_ONLY_TERMS, $text) === 1;
    return FALSE;
}
