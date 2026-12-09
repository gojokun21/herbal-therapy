<?php
/**
 * Motorul de cautare a produselor: indexul cuvintelor si ordonarea.
 *
 * Catalogul e mic (cateva sute de produse, in doua limbi), asa ca in loc de
 * LIKE-urile WordPress tinem un index al cuvintelor (vezi ht_search_index() in
 * inc/search.php) si calculam relevanta in PHP. Ce rezolva fata de cautarea
 * WordPress, dupa jurnalul cautarilor reale (Produse → Ce caută oamenii):
 *
 *  - nu mai trebuie sa se potriveasca fiecare cuvant: „magneziu citrate”
 *    aduce magneziul, „imuno tusin copii” aduce Tusin; produsele care
 *    potrivesc mai multe cuvinte (si pe cele mai rare) vin primele;
 *  - formele gramaticale: „unguente”, „pachete”, „сиропы”, „винограда”;
 *  - greselile de tastare: „magnezu”, „vazelina”, „hepatololiv”, „видамин”;
 *  - limba: o familie de traduceri se potriveste pe titlurile tuturor
 *    limbilor, iar rezultatul vine in limba paginii - pe pagina ruseasca
 *    oamenii scriu ce vad pe ambalaj („magneziu”, „zinc”, „ulei de ricin”);
 *  - litera vitaminei conteaza: WordPress arunca literele singure, asa ca
 *    „vitamina c” aducea toate vitaminele; la fel „d 3”, „в6”, „витамин с”;
 *  - ordinea e dupa potrivire (si vanzari), nu dupa data adaugarii.
 *
 * Functiile de aici sunt pure, fara WordPress: primesc indexul gata facut si
 * se testeaza separat (tests/SearchEngineTest.php).
 *
 * @package Herbal_Therapy
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Forma indexului; se mareste la orice schimbare a lui ht_se_build_index()
 * sau a normalizarii, ca indexul vechi din cache sa fie refacut.
 */
const HT_SE_VERSION = 1;

/** Campurile unui produs, in ordinea importantei (codul e si prioritatea). */
const HT_SE_FIELD_EXCERPT = 1;
const HT_SE_FIELD_CAT = 2;
const HT_SE_FIELD_TITLE = 3;

/* ---------------------------------------------------------------------------
 * Text
 * ------------------------------------------------------------------------ */

/**
 * Aduce un text la forma din index: litere mici, fara diacritice si fara
 * punctuatie, cu literele dublate comasate („boom” = „bom”, „magnezziu” =
 * „magneziu”) si cu unitatea despartita de numar („500mg” = „500 mg”).
 *
 * Literele chirilice raman chirilice; „ё” devine „е”, „й” devine „и” (asa
 * scriu oricum multi).
 *
 * @param string $text Textul.
 *
 * @return string
 */
function ht_se_normalize($text)
{
    static $map = array(
        'ă' => 'a', 'â' => 'a', 'î' => 'i', 'ș' => 's', 'ş' => 's', 'ț' => 't', 'ţ' => 't',
        'á' => 'a', 'à' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e',
        'í' => 'i', 'ï' => 'i', 'ó' => 'o', 'ö' => 'o', 'ô' => 'o', 'ú' => 'u', 'ü' => 'u',
        'ç' => 'c', 'ñ' => 'n', 'ё' => 'е', 'й' => 'и', 'µ' => 'mk',
    );

    $text = mb_strtolower((string)$text, 'UTF-8');
    $text = strtr($text, $map);
    $text = (string)preg_replace('/(\d)(mg|ml|gr|g|kg|l|ui|mcg|мг|мл|г|кг|л|ме|мкг)(?!\p{L})/u', '$1 $2', $text);
    $text = (string)preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text);
    $text = (string)preg_replace_callback('/\S*\p{Latin}\S*/u', 'ht_se_unmix_word', $text);
    $text = (string)preg_replace('/(\p{L})\1+/u', '$1', $text);

    return trim((string)preg_replace('/\s+/u', ' ', $text));
}

/**
 * Un cuvant scris cu doua alfabete („Mагний”: M latin, restul chirilic) trece
 * pe alfabetul majoritar, prin literele care arata la fel.
 *
 * @param array $m Potrivirea din preg_replace_callback().
 *
 * @return string
 */
function ht_se_unmix_word($m)
{
    static $to_cyr = array(
        'a' => 'а', 'b' => 'в', 'c' => 'с', 'e' => 'е', 'h' => 'н', 'k' => 'к', 'm' => 'м',
        'o' => 'о', 'p' => 'р', 't' => 'т', 'x' => 'х', 'y' => 'у',
    );

    $word = $m[0];
    $cyrillic = preg_match_all('/\p{Cyrillic}/u', $word);

    if (!$cyrillic) {
        return $word;
    }

    $latin = preg_match_all('/\p{Latin}/u', $word);

    return $cyrillic >= $latin ? strtr($word, $to_cyr) : strtr($word, array_flip($to_cyr));
}

/**
 * Cuvintele de legatura, in forma normalizata. Nu intra in index si se scot
 * din cautare. „anti” / „contra” stau tot aici: in „anti riduri” conteaza
 * „riduri”, iar „anti” ar prinde „antitranspiratie”.
 *
 * @return array Cuvant => true.
 */
function ht_se_stopwords()
{
    static $stop = null;

    if (null === $stop) {
        $stop = array_flip(array(
            'de', 'cu', 'si', 'in', 'la', 'pe', 'din', 'pt', 'pentru', 'p', 'u', 'un', 'o', 'al', 'ale', 'ai', 'sau',
            'ce', 'care', 'mai', 'fara', 'ma', 'mi', 'am', 'anti', 'contra', 'impotriva',
            'в', 'во', 'на', 'с', 'со', 'и', 'для', 'по', 'у', 'к', 'о', 'об', 'от', 'из', 'при', 'или', 'мне',
            'анти', 'против',
        ));
    }

    return $stop;
}

/**
 * Unitatile de masura: conteaza putin („500 mg” se decide pe „500”).
 *
 * @return array Unitate => true.
 */
function ht_se_units()
{
    static $units = null;

    if (null === $units) {
        $units = array_flip(array('mg', 'ml', 'gr', 'g', 'kg', 'l', 'ui', 'mcg', 'mkg', 'мг', 'мл', 'г', 'кг', 'л', 'ме', 'мкг', 'шт', 'buc'));
    }

    return $units;
}

/**
 * Cuvantul de dinaintea literei unei vitamine („vitamina c”, „витамин д”).
 *
 * @param string $word Cuvant normalizat.
 *
 * @return bool
 */
function ht_se_is_vitamin_word($word)
{
    return in_array($word, array('vitamina', 'vitamine', 'vitamin', 'vit', 'витамин', 'витамина', 'витамины', 'вит'), true);
}

/**
 * Litera chirilica scrisa in locul celei latine, la vitamine („в6” = B6,
 * „витамин с” = C, „д3” = D3).
 *
 * @param string $letter O litera.
 *
 * @return string Litera latina, goala daca nu e cazul.
 */
function ht_se_fold_letter($letter)
{
    static $map = array('а' => 'a', 'б' => 'b', 'в' => 'b', 'с' => 'c', 'д' => 'd', 'е' => 'e', 'к' => 'k');

    if (preg_match('/^[a-z]$/', $letter)) {
        return $letter;
    }

    return isset($map[$letter]) ? $map[$letter] : '';
}

/**
 * Felul unui cuvant din cautare, care decide cum se potriveste.
 *
 * @param string $token Cuvant normalizat.
 *
 * @return string 'number', 'unit', 'code' (litere + cifre: d3, b6, n30),
 *                'letter' (litera unei vitamine) sau 'word'.
 */
function ht_se_token_kind($token)
{
    if (preg_match('/^\d+$/', $token)) {
        return 'number';
    }

    $units = ht_se_units();

    if (isset($units[$token])) {
        return 'unit';
    }

    if (preg_match('/\d/', $token)) {
        return 'code';
    }

    return 1 === mb_strlen($token, 'UTF-8') ? 'letter' : 'word';
}

/**
 * Aplica sinonimele fixe (cuvinte sau expresii) pe un text normalizat.
 *
 * @param string $normalized Textul normalizat.
 * @param array  $aliases    Expresie => inlocuire, ambele scrise liber.
 *
 * @return string
 */
function ht_se_apply_aliases($normalized, array $aliases)
{
    if (!$aliases || '' === $normalized) {
        return $normalized;
    }

    $pairs = array();

    foreach ($aliases as $from => $to) {
        $from = ht_se_normalize($from);

        if ('' !== $from) {
            $pairs[$from] = ht_se_normalize($to);
        }
    }

    /* expresiile lungi intai: „аскорбиновая кислота” inainte de „кислота” */
    uksort($pairs, function ($a, $b) {
        return mb_strlen($b, 'UTF-8') - mb_strlen($a, 'UTF-8');
    });

    $text = ' ' . $normalized . ' ';

    foreach ($pairs as $from => $to) {
        $text = str_replace(' ' . $from . ' ', ' ' . $to . ' ', $text);
    }

    return trim((string)preg_replace('/\s+/u', ' ', $text));
}

/**
 * Cuvintele unei cautari, gata de potrivit.
 *
 * - „d 3”, „b 6” se lipesc (d3, b6); „в6”, „д3” trec pe litere latine;
 * - o litera singura ramane doar dupa „vitamina” / „витамин”, altfel e
 *   zgomot (WordPress o arunca, si pe buna dreptate, in rest);
 * - cuvintele de legatura ies, dublurile la fel; cel mult 8 cuvinte.
 *
 * @param string $query   Ce a scris vizitatorul.
 * @param array  $aliases Sinonimele fixe (vezi ht_se_apply_aliases()).
 *
 * @return string[]
 */
function ht_se_query_tokens($query, array $aliases = array())
{
    $text = ht_se_apply_aliases(ht_se_normalize($query), $aliases);
    $words = '' === $text ? array() : explode(' ', $text);
    $stop = ht_se_stopwords();
    $tokens = array();
    $prev = '';
    $count = count($words);

    for ($i = 0; $i < $count; $i++) {
        $word = $words[$i];

        /* „d 3” -> „d3” */
        if (1 === mb_strlen($word, 'UTF-8') && isset($words[$i + 1]) && preg_match('/^\d{1,2}$/', $words[$i + 1])) {
            $word .= $words[$i + 1];
            $i++;
        }

        /* „в6” -> „b6” */
        if (preg_match('/^(\p{Cyrillic})(\d{1,2})$/u', $word, $m)) {
            $latin = ht_se_fold_letter($m[1]);
            $word = '' !== $latin ? $latin . $m[2] : $word;
        }

        if (1 === mb_strlen($word, 'UTF-8')) {
            $letter = ht_se_is_vitamin_word($prev) ? ht_se_fold_letter($word) : '';

            if ('' !== $letter) {
                $tokens[] = $letter;
            }

            $prev = $word;
            continue;
        }

        $prev = $word;

        if (!isset($stop[$word])) {
            $tokens[] = $word;
        }
    }

    return array_slice(array_values(array_unique($tokens)), 0, 8);
}

/* ---------------------------------------------------------------------------
 * Indexul
 * ------------------------------------------------------------------------ */

/**
 * Construieste indexul din produse.
 *
 * Produsele se strang pe familii de traduceri: o familie are cuvintele din
 * titlurile, categoriile si descrierile scurte ale tuturor limbilor, iar la
 * final se intoarce produsul din limba paginii.
 *
 * @param array $docs Produsele, fiecare cu: id, lang, family, title, excerpt,
 *                    cats (nume), sku, oos (epuizat), hidden (scos din
 *                    cautare), sales (vanzari).
 *
 * @return array
 */
function ht_se_build_index(array $docs)
{
    $stop = ht_se_stopwords();
    $fams = array();
    $terms = array();
    $max_sales = 0;

    foreach ($docs as $doc) {
        $family = (int)$doc['family'];
        $lang = (string)$doc['lang'];

        if (!isset($fams[$family])) {
            $fams[$family] = array('ids' => array(), 'oos' => array(), 'hide' => array(), 'sales' => 0, 'sku' => array(), 'lead' => array());
        }

        $fam = &$fams[$family];
        $fam['ids'][$lang] = (int)$doc['id'];
        $fam['oos'][$lang] = !empty($doc['oos']);
        $fam['hide'][$lang] = !empty($doc['hidden']);
        $fam['sales'] += max(0, (int)$doc['sales']);

        $sku = strtolower(trim((string)$doc['sku']));

        if ('' !== $sku) {
            $fam['sku'][] = $sku;
        }

        $fields = array(
            HT_SE_FIELD_TITLE   => (string)$doc['title'],
            HT_SE_FIELD_CAT     => implode(' ', (array)$doc['cats']),
            HT_SE_FIELD_EXCERPT => (string)$doc['excerpt'],
        );

        foreach ($fields as $field => $text) {
            $position = 0;

            foreach (explode(' ', ht_se_normalize($text)) as $token) {
                if ('' === $token || isset($stop[$token])) {
                    continue;
                }

                if (!isset($terms[$token][$family]) || $terms[$token][$family] < $field) {
                    $terms[$token][$family] = $field;
                }

                /* primele doua cuvinte din titlu: „Magneziu + B6” e mai mult
                   magneziu decat „Calciu + Magneziu + Zinc” */
                if (HT_SE_FIELD_TITLE === $field && $position < 2 && 'word' === ht_se_token_kind($token)) {
                    if (!isset($fam['lead'][$token]) || $fam['lead'][$token] > $position) {
                        $fam['lead'][$token] = $position;
                    }

                    $position++;
                }
            }
        }

        $max_sales = max($max_sales, $fam['sales']);
        unset($fam);
    }

    $lens = array();

    foreach ($terms as $token => $unused) {
        $lens[$token] = mb_strlen((string)$token, 'UTF-8');
    }

    return array(
        'v'         => HT_SE_VERSION,
        'fams'      => $fams,
        'terms'     => $terms,
        'lens'      => $lens,
        'max_sales' => $max_sales,
    );
}

/* ---------------------------------------------------------------------------
 * Potrivirea unui cuvant
 * ------------------------------------------------------------------------ */

/**
 * Distanta de editare (cu inversarea a doua litere vecine), pe litere, nu pe
 * octeti - merge si pe chirilica.
 *
 * @param string $a Primul cuvant.
 * @param string $b Al doilea.
 * @param int    $max Peste cat nu mai conteaza (iesire rapida).
 *
 * @return int
 */
function ht_se_distance($a, $b, $max = 2)
{
    $a = preg_split('//u', $a, -1, PREG_SPLIT_NO_EMPTY);
    $b = preg_split('//u', $b, -1, PREG_SPLIT_NO_EMPTY);
    $la = count($a);
    $lb = count($b);

    if (abs($la - $lb) > $max) {
        return $max + 1;
    }

    $d = array();

    for ($i = 0; $i <= $la; $i++) {
        $d[$i] = array($i);
    }

    for ($j = 1; $j <= $lb; $j++) {
        $d[0][$j] = $j;
    }

    for ($i = 1; $i <= $la; $i++) {
        $row_min = PHP_INT_MAX;

        for ($j = 1; $j <= $lb; $j++) {
            $cost = $a[$i - 1] === $b[$j - 1] ? 0 : 1;
            $d[$i][$j] = min($d[$i - 1][$j] + 1, $d[$i][$j - 1] + 1, $d[$i - 1][$j - 1] + $cost);

            if ($i > 1 && $j > 1 && $a[$i - 1] === $b[$j - 2] && $a[$i - 2] === $b[$j - 1]) {
                $d[$i][$j] = min($d[$i][$j], $d[$i - 2][$j - 2] + 1);
            }

            $row_min = min($row_min, $d[$i][$j]);
        }

        if ($row_min > $max) {
            return $max + 1;
        }
    }

    return $d[$la][$lb];
}

/**
 * Cate litere au doua cuvinte in comun, de la inceput.
 *
 * @param string $a Primul cuvant.
 * @param string $b Al doilea.
 *
 * @return int
 */
function ht_se_common_prefix($a, $b)
{
    $bytes = strspn($a ^ $b, "\0");

    if (0 === $bytes) {
        return 0;
    }

    return mb_strlen(mb_strcut($a, 0, $bytes, 'UTF-8'), 'UTF-8');
}

/**
 * Cat de bine se potriveste un cuvant din cautare cu unul din index, fara
 * greseli de tastare (acelea se cauta separat, doar daca aici nu iese nimic).
 *
 * @param string $q            Cuvantul cautat.
 * @param int    $q_len        Lungimea lui.
 * @param string $v            Cuvantul din index.
 * @param int    $v_len        Lungimea lui.
 * @param bool   $allow_prefix Cuvantul cautat poate fi doar inceputul („magn”).
 *
 * @return float 0 = deloc.
 */
function ht_se_word_relation($q, $q_len, $v, $v_len, $allow_prefix)
{
    if ($q === $v) {
        return 1.0;
    }

    /* cuvant compus: „multivitamine” se termina cu „vitamine” */
    if ($q_len >= 6 && $v_len > $q_len + 1 && $v_len - $q_len <= 6) {
        $tail = mb_substr($v, $v_len - $q_len, null, 'UTF-8');

        if ($tail === $q || ht_se_common_prefix($q, $tail) >= $q_len - 1) {
            return 0.8;
        }
    }

    if ($q[0] !== $v[0]) {
        return 0.0;
    }

    $common = ht_se_common_prefix($q, $v);

    /* in timp ce scrie: „magn” e inceputul lui „magneziu” */
    if ($allow_prefix && $common === $q_len && $v_len > $q_len) {
        return 0.85;
    }

    /* aceeasi radacina, alta terminatie: „unguente” / „unguent”,
       „сиропы” / „сироп”, „magnezii” / „magneziu”. „calciu” nu e „calcaie”. */
    $short = min($q_len, $v_len);

    if ($short < 4 || abs($q_len - $v_len) > 4) {
        return 0.0;
    }

    /* cuvintele de 4 litere: „мазь” / „мази”, „tusa” / „tusea” (cel cautat
       e scurt, o litera difera) sau „uleiuri” / „ulei” (cel din index e
       inceputul intreg) - dar „recin” nu e „rece” */
    if (4 === $short) {
        return ($q_len === 4 ? ($common >= 3 && $v_len - $q_len <= 1) : 4 === $common) ? 0.95 : 0.0;
    }

    /* cuvintele lungi: doua litere diferite la final, dar inceputul comun
       trebuie sa fie cea mai mare parte („винограда” / „виноградных” da,
       „celulit” / „celulelor” nu) */
    if ($short >= 7) {
        return $common >= $short - 2 && $common >= 0.7 * max($q_len, $v_len) ? 0.95 : 0.0;
    }

    /* 5-6 litere: „сироп” / „сиропы”, „crema” / „cremele”, dar nu
       „metil” / „metipred” (alta litera si prea multe in plus) */
    if ($common === $short) {
        return 0.95;
    }

    return $common >= $short - 1 && abs($q_len - $v_len) <= 2 ? 0.95 : 0.0;
}

/**
 * Cuvintele din index care raspund unui cuvant din cautare.
 *
 * @param array  $index   Indexul.
 * @param string $q       Cuvantul cautat.
 * @param bool   $is_last E ultimul cuvant (poate fi inca in scriere).
 *
 * @return array Cuvant din index => calitate (0..1).
 */
function ht_se_token_matches(array $index, $q, $is_last)
{
    $terms = $index['terms'];
    $lens = $index['lens'];
    $kind = ht_se_token_kind($q);

    /* numerele, unitatile si codurile („d3”, „n30”) doar exact */
    if ('word' !== $kind && 'letter' !== $kind) {
        return isset($terms[$q]) ? array($q => 1.0) : array();
    }

    /* litera vitaminei: „c” exact, „d” si in „d3”, „b” si in „b6” */
    if ('letter' === $kind) {
        $found = isset($terms[$q]) ? array($q => 1.0) : array();

        foreach ($terms as $token => $unused) {
            $token = (string)$token;

            if ($token !== $q && 0 === strpos($token, $q) && preg_match('/^\p{L}\d{1,2}$/u', $token)) {
                $found[$token] = 0.9;
            }
        }

        return $found;
    }

    $q_len = mb_strlen($q, 'UTF-8');
    $allow_prefix = $q_len >= 4 || ($is_last && 3 === $q_len);
    $found = array();

    foreach ($lens as $token => $len) {
        $token = (string)$token;

        if ($len < 2 || preg_match('/\d/', $token)) {
            continue;
        }

        $quality = ht_se_word_relation($q, $q_len, $token, $len, $allow_prefix);

        if ($quality > 0) {
            $found[$token] = $quality;
        }
    }

    if ($found || $q_len < 4) {
        return $found;
    }

    /* greseli de tastare, doar cand nimic altceva nu se potriveste */
    $max = $q_len >= 8 ? 2 : 1;
    $first = mb_substr($q, 0, 1, 'UTF-8');

    foreach ($lens as $token => $len) {
        $token = (string)$token;

        if ($len < 4 || abs($len - $q_len) > $max || preg_match('/\d/', $token)) {
            continue;
        }

        /* cuvintele scurte trebuie sa inceapa la fel („ulwi” e „ulei”, dar
           „mier” nu e „fier”) */
        if ($q_len < 6 && mb_substr($token, 0, 1, 'UTF-8') !== $first) {
            continue;
        }

        $distance = ht_se_distance($q, $token, $max);

        /* doua greseli: doar cu acelasi inceput sau aceeasi lungime
           („hepatololiv” = „hepatoliv”, dar „creatina” nu e „catina”) */
        if ($distance <= 1 || ($distance <= $max && (abs($len - $q_len) <= 1
                || mb_substr($q, 0, 2, 'UTF-8') === mb_substr($token, 0, 2, 'UTF-8')))) {
            $found[$token] = 0.75;
        }
    }

    /* si formele cuvantului gasit: „macies” e „maces”, deci si „macese” */
    foreach (array_keys($found) as $typo) {
        $typo = (string)$typo;
        $typo_len = $lens[$typo];

        foreach ($lens as $token => $len) {
            $token = (string)$token;

            if (!isset($found[$token]) && $len >= 2 && !preg_match('/\d/', $token)
                && ht_se_word_relation($typo, $typo_len, $token, $len, false) > 0) {
                $found[$token] = 0.7;
            }
        }
    }

    return $found;
}

/**
 * Un cuvant lipit din doua cuvinte cunoscute: „magneziub6”, „vitaminad3”,
 * „cuechinacea”.
 *
 * @param array  $index Indexul.
 * @param string $q     Cuvantul.
 *
 * @return string[] Cele doua bucati (fara cuvantul de legatura), sau gol.
 */
function ht_se_split_word(array $index, $q)
{
    $stop = ht_se_stopwords();
    $len = mb_strlen($q, 'UTF-8');

    for ($k = 2; $k <= $len - 2; $k++) {
        $left = mb_substr($q, 0, $k, 'UTF-8');
        $right = mb_substr($q, $k, null, 'UTF-8');

        if (!isset($index['terms'][$right])) {
            continue;
        }

        if (isset($stop[$left])) {
            return array($right);
        }

        if (isset($index['terms'][$left]) && mb_strlen($left, 'UTF-8') >= 3) {
            return array($left, $right);
        }
    }

    return array();
}

/* ---------------------------------------------------------------------------
 * Ordonarea
 * ------------------------------------------------------------------------ */

/**
 * Familiile de produse care raspund unei cautari, cu scorul lor.
 *
 * Scorul de baza e partea din cautare acoperita de produs: fiecare cuvant
 * cantareste dupa cat de rar e in catalog (un „500” decide mai mult decat
 * „vitamina”), iar potrivirea conteaza dupa camp (titlu > categorie >
 * descriere) si dupa calitate (exact > radacina > greseala de tastare).
 * Un cuvant care nu exista nicaieri in catalog („citrate”) cantareste putin:
 * nu are de ce sa ascunda restul rezultatelor.
 *
 * @param array  $index   Indexul.
 * @param string $query   Ce a scris vizitatorul.
 * @param int[]  $related Familii aduse din alta parte (problema potrivita a
 *                        pluginului Herbal Search): intra dupa potrivirile
 *                        bune din text, sau le urca pe cele care le au.
 * @param array  $aliases Sinonimele fixe.
 *
 * @return array Familie => scor, descrescator.
 */
function ht_se_rank(array $index, $query, array $related = array(), array $aliases = array())
{
    $tokens = ht_se_query_tokens($query, $aliases);

    if (!$tokens || empty($index['fams'])) {
        return array();
    }

    $total = count($index['fams']);
    $field_weight = array(HT_SE_FIELD_TITLE => 1.0, HT_SE_FIELD_CAT => 0.7, HT_SE_FIELD_EXCERPT => 0.4);

    /* potrivirile fiecarui cuvant; cuvintele lipite se despart */
    $plan = array();
    $last = count($tokens) - 1;

    foreach ($tokens as $i => $q) {
        $matches = ht_se_token_matches($index, $q, $i === $last);

        if (!$matches && in_array(ht_se_token_kind($q), array('word', 'code'), true)) {
            $parts = ht_se_split_word($index, $q);

            if ($parts) {
                foreach ($parts as $part) {
                    $plan[] = array('q' => $part, 'matches' => ht_se_token_matches($index, $part, false));
                }

                continue;
            }
        }

        $plan[] = array('q' => $q, 'matches' => $matches);
    }

    /* cuvintele cu sens: fara ele un numar singur („omega 3” -> „3”) ar aduce
       apa oxigenata 3% */
    $has_anchor = false;

    foreach ($plan as &$item) {
        $kind = ht_se_token_kind($item['q']);
        $item['anchor'] = 'number' !== $kind && 'unit' !== $kind;
        $has_anchor = $has_anchor || $item['anchor'];
    }

    unset($item);

    if (!$has_anchor) {
        foreach ($plan as &$item) {
            $item['anchor'] = 'number' === ht_se_token_kind($item['q']);
        }

        unset($item);
    }

    /* cat cantareste fiecare cuvant si ce aduce fiecarei familii */
    $per_fam = array();
    $weights = array();

    foreach ($plan as $t => $item) {
        $best = array();
        $named = array();
        $q_len = mb_strlen($item['q'], 'UTF-8');
        $short_word = $q_len <= 2;

        foreach ($item['matches'] as $token => $quality) {
            foreach ($index['terms'][$token] as $family => $field) {
                /* „zi” ar prinde „de zi cu zi” din orice descriere, iar o greseala
                   de tastare pe un cuvant scurt („serum” ~ „sebum”) nu e o dovada
                   destul de buna cand apare doar in descriere */
                if (HT_SE_FIELD_EXCERPT === $field && ($short_word || ($quality < 0.8 && $q_len < 8))) {
                    continue;
                }

                if (HT_SE_FIELD_EXCERPT !== $field) {
                    $named[$family] = true;
                }

                $score = $quality * $field_weight[$field];

                if (!isset($best[$family]) || $best[$family]['s'] < $score) {
                    $best[$family] = array('s' => $score, 'title' => HT_SE_FIELD_TITLE === $field, 'token' => (string)$token);
                }
            }
        }

        /* raritatea se masoara pe titluri si categorii: un cuvant prezent doar
           in descrieri („peste 12 ani”) nu decide ca un nume de produs */
        $df = count($named);

        if ($df) {
            $weight = log(1 + $total / $df);
        } else {
            $weight = $best ? 1.0 : 0.6;
        }

        if ('unit' === ht_se_token_kind($item['q'])) {
            $weight *= 0.2;
        }

        $weights[$t] = $weight;

        foreach ($best as $family => $hit) {
            $per_fam[$family][$t] = $hit;
        }
    }

    /* codul de pe ambalaj, scris pe bucati */
    if (1 === count($tokens) && preg_match('/^\d{5,}$/', $tokens[0])) {
        foreach ($index['fams'] as $family => $fam) {
            foreach ($fam['sku'] as $sku) {
                if (false !== strpos($sku, $tokens[0])) {
                    $per_fam[$family][0] = array('s' => 1.0, 'title' => true, 'token' => $tokens[0]);
                }
            }
        }
    }

    $weight_sum = array_sum($weights);
    $max_sales = max(1, (int)$index['max_sales']);
    $related = array_flip(array_map('intval', $related));
    $scores = array();

    foreach ($per_fam as $family => $hits) {
        $anchored = false;
        $in_title = true;
        $covered = 0.0;

        foreach ($plan as $t => $item) {
            if (isset($hits[$t])) {
                $covered += $weights[$t] * $hits[$t]['s'];
                $anchored = $anchored || $item['anchor'];
            }

            if ($item['anchor'] && (!isset($hits[$t]) || !$hits[$t]['title'])) {
                $in_title = false;
            }
        }

        if (!$anchored) {
            continue;
        }

        $coverage = $weight_sum > 0 ? $covered / $weight_sum : 0.0;

        if ($coverage < 0.3) {
            continue;
        }

        $score = $coverage + ($in_title ? 0.1 : 0.0);

        /* primul cuvant cu sens e si primul din titlu */
        foreach ($plan as $t => $item) {
            if (!$item['anchor']) {
                continue;
            }

            if (isset($hits[$t])) {
                $lead = $index['fams'][$family]['lead'];
                $token = $hits[$t]['token'];

                if (isset($lead[$token])) {
                    $score += 0 === $lead[$token] ? 0.06 : 0.03;
                }
            }

            break;
        }

        $scores[$family] = $score;
    }

    /* potrivirile slabe pleaca daca exista unele mult mai bune */
    if ($scores) {
        $floor = 0.6 * max($scores);

        $scores = array_filter($scores, function ($score) use ($floor) {
            return $score >= $floor;
        });
    }

    foreach ($scores as $family => $score) {
        $scores[$family] += isset($related[$family]) ? 0.1 : 0.0;
    }

    /* familiile aduse din alta parte, care nu s-au potrivit destul in text */
    foreach ($related as $family => $unused) {
        if (!isset($scores[$family]) && isset($index['fams'][$family])) {
            $scores[$family] = 0.45;
        }
    }

    /* vanzarile decid intre potriviri la fel de bune */
    foreach ($scores as $family => $score) {
        $sales = $index['fams'][$family]['sales'];
        $scores[$family] = $score + 0.05 * log(1 + $sales) / log(1 + $max_sales);
    }

    arsort($scores);

    return $scores;
}

/**
 * Produsele dintr-o limba, in ordinea scorului.
 *
 * Produsele epuizate raman (daca magazinul nu le ascunde), dar dupa cele
 * disponibile cu potrivire apropiata.
 *
 * @param array  $index    Indexul.
 * @param array  $scores   Rezultatul lui ht_se_rank().
 * @param string $lang     Limba paginii; gol = fara limbi.
 * @param bool   $hide_oos Magazinul ascunde produsele epuizate.
 *
 * @return int[]
 */
function ht_se_product_ids(array $index, array $scores, $lang, $hide_oos = false)
{
    $ranked = array();

    foreach ($scores as $family => $score) {
        $fam = $index['fams'][$family];

        if (isset($fam['ids'][$lang])) {
            $key = $lang;
        } elseif (isset($fam['ids'][''])) {
            $key = ''; // produs fara limba atribuita
        } else {
            continue;
        }

        if (!empty($fam['hide'][$key])) {
            continue;
        }

        $oos = !empty($fam['oos'][$key]);

        if ($oos && $hide_oos) {
            continue;
        }

        $ranked[$fam['ids'][$key]] = $score - ($oos ? 0.3 : 0.0);
    }

    arsort($ranked);

    return array_map('intval', array_keys($ranked));
}

/**
 * Familia unui produs, dupa ID-ul oricarei traduceri.
 *
 * @param array $index Indexul.
 * @param int[] $ids   Produse.
 *
 * @return int[] Familiile.
 */
function ht_se_families_of(array $index, array $ids)
{
    if (!$ids) {
        return array();
    }

    $wanted = array_flip(array_map('intval', $ids));
    $families = array();

    foreach ($index['fams'] as $family => $fam) {
        foreach ($fam['ids'] as $id) {
            if (isset($wanted[(int)$id])) {
                $families[] = (int)$family;
                break;
            }
        }
    }

    return $families;
}
