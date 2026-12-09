<?php
/**
 * Testele motorului de cautare (inc/search-engine.php).
 *
 * Catalogul de proba e o bucata din cel real (titluri romanesti si rusesti,
 * legate ca traduceri), iar cautarile sunt luate din jurnalul cautarilor de
 * pe site - cele care, inainte de motor, nu gaseau nimic sau gaseau altceva.
 *
 * @package Herbal_Therapy
 */

use PHPUnit\Framework\TestCase;

final class SearchEngineTest extends TestCase
{
    /** @var array|null Indexul, construit o data. */
    private static $index = null;

    /**
     * Produsele de proba: familie => [titlu RO, titlu RU, categorie RO, descriere RO, vanzari, epuizat].
     *
     * @return array
     */
    private static function catalog()
    {
        return array(
            10 => array('Magneziu + Vitamina B6, capsule N30', 'Магний + Витамин B6 N30', 'Vitamine și Suplimente', 'Magneziu și vitamina B6 pentru oboseală.', 40, false),
            20 => array('Calciu + Magneziu + Zinc + Vitamina D3 N30', 'Кальций + Магний + Цинк + Витамин D3 N30', 'Vitamine și Suplimente', 'Pentru oase și dinți.', 90, false),
            30 => array('Calciu 1000 mg N30', 'Кальций 1000 мг N30', 'Vitamine și Suplimente', 'Calciu pentru oase.', 20, false),
            40 => array('Vitamina C 500 mg N30', 'Витамин C 500 мг N30', 'Vitamine și Suplimente', 'Vitamina C pentru imunitate.', 30, false),
            50 => array('Vitamina C 100 mg cu glucoză și aromă de zmeură N120', 'Витамин C 100 мг с глюкозой и вкусом малины N120', 'Vitamine și Suplimente', 'Tablete masticabile.', 60, false),
            60 => array('Vitamina D3 2000UI N30', 'Витамин D3 2000 МЕ N30', 'Vitamine și Suplimente', 'Vitamina D pentru oase.', 50, false),
            70 => array('Ulei de MAGNEZIU ÎMBOGĂȚIT CU EXTRACTE DIN PLANTE, 1000 ml', 'МАГНИЕВОЕ МАСЛО, ОБОГАЩЕННОЕ РАСТИТЕЛЬНЫМИ ЭКСТРАКТАМИ, 1000 мл', 'Uleiuri', 'Ulei de magneziu pentru masaj.', 5, false),
            80 => array('Pachet pentru bunici: articulații, somn și oase', 'Набор для бабушек и дедушек: суставы, сон и кости', 'Pachete', 'Cremă REUMIX, sirop PhytoCalm Somn, Calciu + Magneziu + Zinc.', 3, false),
            90 => array('Unguent cu Gălbenele 20 ml', 'Мазь с календулой 20 мл', 'Unguente', 'Unguent cu gălbenele pentru piele.', 25, false),
            100 => array('Unguent cu Arnică 50 ml', 'Мазь с арникой 50 мл', 'Unguente', 'Unguent pentru masaj.', 15, false),
            110 => array('Sirop IMUNO Tusin 200 ml', 'Сироп IMUNO Tusin 200 мл', 'Siropuri', 'Sirop cu tei, cimbrișor, salvie și măceș.', 35, false),
            120 => array('Sirop IMUNO Vitamine Copii 200 ml', 'Сироп IMUNO Витамины для детей 200 мл', 'Siropuri', 'Vitamine pentru copii.', 45, false),
            125 => array('Sirop PhytoCalm Copii 200 ml', 'Сироп PhytoCalm для детей 200 мл', 'Siropuri', 'Sirop pentru somnul copiilor.', 20, false),
            130 => array('Sirop de Măceșe 200 ml', 'Сироп из шиповника 200 мл', 'Siropuri', 'Sirop de măceșe.', 10, false),
            140 => array('Vaselină COSMETICĂ 100 ml', 'Вазелин косметический 100 мл', 'Vaseline', 'Vaselină pentru piele uscată.', 8, false),
            150 => array('Ulei de Ricin 100 ml „Herbal Therapy”', 'Касторовое масло 100 мл «Herbal Therapy»', 'Uleiuri', 'Ulei de ricin pentru păr.', 22, false),
            160 => array('Hepatoliv, Silimarină Forte 140 mg N30', 'Hepatoliv, силимарин форте 140 мг, капсулы N30', 'Vitamine și Suplimente', 'Silimarină din armurariu, protejează celulele hepatice.', 18, false),
            170 => array('Apă oxigenată - 3 % 200 ml', 'Перекись водорода 3% 200 мл', 'Soluții', 'Soluție pentru dezinfectare.', 12, false),
            180 => array('Unguent cu Echinaceea și Ceai Verde 50 ml', 'Мазь с эхинацеей и зеленым чаем 50 мл', 'Unguente', 'Unguent cu echinaceea.', 4, false),
            190 => array('Cremă pentru calcaie crapate 30% Uree 100 ml', 'Крем для потрескавшейся кожи пяток, 30% мочевины 100 мл', 'Hidratare pentru mâini și corp', 'Pentru călcâie.', 14, false),
            200 => array('Unguent cu Rostopască 20 ml', 'Мазь с чистотелом 20 мл', 'Unguente', 'Unguent cu rostopască.', 9, true),
            210 => array('Unguent cu Rostopască 40 ml', 'Мазь с чистотелом 40 мл', 'Unguente', 'Unguent cu rostopască.', 2, false),
            220 => array('Dexpanthen Plus, Vitamina A și E, Cremă 30 g', 'Dexpanthen Plus, витамины A и E, крем 30 г', 'Hidratare pentru mâini și corp', 'Cremă cu D-panthenol.', 16, false),
        );
    }

    /**
     * Indexul catalogului de proba: familia F are produsul RO cu ID-ul F si
     * traducerea RU cu ID-ul F + 1.
     *
     * @return array
     */
    private static function index()
    {
        if (null === self::$index) {
            $docs = array();

            foreach (self::catalog() as $family => $row) {
                list($ro, $ru, $cat, $excerpt, $sales, $oos) = $row;

                $docs[] = array(
                    'id' => $family, 'lang' => 'ro', 'family' => $family, 'title' => $ro, 'excerpt' => $excerpt,
                    'cats' => array($cat), 'sku' => '48402570' . $family, 'oos' => $oos, 'hidden' => false, 'sales' => $sales,
                );
                $docs[] = array(
                    'id' => $family + 1, 'lang' => 'ru', 'family' => $family, 'title' => $ru, 'excerpt' => '',
                    'cats' => array(), 'sku' => '48402570' . $family, 'oos' => $oos, 'hidden' => false, 'sales' => 0,
                );
            }

            self::$index = ht_se_build_index($docs);
        }

        return self::$index;
    }

    /**
     * Cauta si intoarce ID-urile produselor din limba data.
     *
     * @param string $query   Cautarea.
     * @param string $lang    Limba paginii.
     * @param int[]  $related Familii aduse din alta parte.
     *
     * @return int[]
     */
    private function search($query, $lang = 'ro', array $related = array())
    {
        $index = self::index();
        $aliases = array('vit' => 'vitamina', 'декспантенол' => 'dexpanthen');

        return ht_se_product_ids($index, ht_se_rank($index, $query, $related, $aliases), $lang);
    }

    /* ---- normalizarea si cuvintele cautarii ----------------------------- */

    public function test_normalize_strips_diacritics_units_and_doubled_letters()
    {
        $this->assertSame('vaselina cosmetica 100 ml', ht_se_normalize('Vaselină COSMETICĂ 100ml'));
        $this->assertSame('magneziu', ht_se_normalize('Magnezziu'));
        $this->assertSame('apa oxigenata 3 200 ml', ht_se_normalize('Apă oxigenată - 3 % 200 ml'));
        $this->assertSame('магни', ht_se_normalize('Магний'), 'й = и, iar „ии” se comaseaza');
        $this->assertSame('1000 mg', ht_se_normalize('1000mg'), 'cifrele nu se comaseaza');
    }

    public function test_mixed_script_word_moves_to_the_majority_alphabet()
    {
        $this->assertSame(ht_se_normalize('Магний'), ht_se_normalize('Mагний'), 'M latin in cuvant rusesc');
    }

    public function test_query_tokens_keep_vitamin_letters_and_join_split_codes()
    {
        $this->assertSame(array('vitamina', 'c'), ht_se_query_tokens('Vitamina C'));
        $this->assertSame(array('витамин', 'c'), ht_se_query_tokens('витамин с'), '„с” chirilic e litera vitaminei');
        $this->assertSame(array('d3'), ht_se_query_tokens('d 3'));
        $this->assertSame(array('магни', 'b6'), ht_se_query_tokens('магний в6'));
        $this->assertSame(array('riduri'), ht_se_query_tokens('anti riduri'));
        $this->assertSame(array(), ht_se_query_tokens('în'), 'doar cuvinte de legatura');
        $this->assertSame(array('unguent', 'galbenele'), ht_se_query_tokens('Unguent cu Gălbenele'));
    }

    /* ---- potrivirea unui cuvant ------------------------------------------ */

    public function test_word_forms_match_but_different_words_do_not()
    {
        $this->assertGreaterThan(0, ht_se_word_relation('unguente', 8, 'unguent', 7, false));
        $this->assertGreaterThan(0, ht_se_word_relation('сиропы', 6, 'сироп', 5, false));
        $this->assertGreaterThan(0, ht_se_word_relation('мази', 4, 'мазь', 4, false));
        $this->assertGreaterThan(0, ht_se_word_relation('винограда', 9, 'виноградных', 11, false));
        $this->assertGreaterThan(0, ht_se_word_relation('vitamine', 8, 'multivitamine', 13, false), 'cuvant compus');

        $this->assertSame(0.0, ht_se_word_relation('calciu', 6, 'calcaie', 7, false));
        $this->assertSame(0.0, ht_se_word_relation('recin', 5, 'rece', 4, false));
        $this->assertSame(0.0, ht_se_word_relation('metipred', 8, 'metil', 5, false));
        $this->assertSame(0.0, ht_se_word_relation('celulit', 7, 'celulelor', 9, false));
    }

    public function test_prefix_only_while_typing()
    {
        $this->assertGreaterThan(0, ht_se_word_relation('magn', 4, 'magneziu', 8, true));
        $this->assertSame(0.0, ht_se_word_relation('magn', 4, 'magneziu', 8, false));
    }

    public function test_distance_counts_letters_not_bytes()
    {
        $this->assertSame(1, ht_se_distance('видамин', 'витамин'));
        $this->assertSame(1, ht_se_distance('naicinamida', 'niacinamida'), 'doua litere inversate');
        $this->assertSame(3, ht_se_distance('abc', 'xyz'), 'peste maxim iese devreme');
    }

    /* ---- cautari din jurnal ---------------------------------------------- */

    public function test_romanian_query_on_the_russian_page_finds_the_russian_product()
    {
        $this->assertSame(11, $this->search('magneziu', 'ru')[0]);
        $this->assertSame(array(11), $this->search('magneziu b6', 'ru'));
        $this->assertSame(151, $this->search('ulei de ricin', 'ru')[0]);
    }

    public function test_plurals_and_inflections()
    {
        $this->assertContains(90, $this->search('unguente'));
        $this->assertContains(100, $this->search('unguente'));
        $this->assertSame(array(81), $this->search('pachete', 'ru'));
        $this->assertContains(111, $this->search('сиропы', 'ru'));
    }

    public function test_typos()
    {
        $this->assertSame(10, $this->search('magnezu')[0]);
        $this->assertSame(10, $this->search('magnesiu')[0]);
        $this->assertSame(array(140), $this->search('vazelina'));
        $this->assertSame(array(150), $this->search('recin'));
        $this->assertSame(160, $this->search('hepatololiv')[0]);
        $this->assertSame(160, $this->search('selimarin')[0]);
        $this->assertSame(array(130), $this->search('macies'));
        $this->assertSame(61, $this->search('видамин d3', 'ru')[0]);
    }

    public function test_glued_words_are_split()
    {
        $this->assertSame(array(10), $this->search('magneziub6'));
        $this->assertSame(array(180), $this->search('unguent cuechinacea'));
    }

    public function test_vitamin_letter_decides()
    {
        $results = $this->search('vitamina c');

        $this->assertContains(40, $results);
        $this->assertContains(50, $results);
        $this->assertNotContains(60, $results, 'vitamina D3 nu e vitamina C');
        $this->assertNotContains(10, $results, 'vitamina B6 nu e vitamina C');
        $this->assertSame($results, $this->search('vit c'), '„vit” e prescurtarea lui „vitamina”');
    }

    public function test_the_most_specific_word_ranks_first()
    {
        $this->assertSame(40, $this->search('vitamina c 500')[0]);
        $this->assertSame(30, $this->search('calciu 1000')[0]);
        $this->assertSame(20, $this->search('calciu magneziu zinc d3')[0]);
    }

    public function test_product_named_after_the_word_ranks_before_one_that_only_mentions_it()
    {
        $results = $this->search('magneziu');

        $this->assertSame(10, $results[0], '„Magneziu + B6” inaintea lui „Calciu + Magneziu”');
        $this->assertNotContains(80, $results, 'pachetul pomeneste magneziul doar in descriere');
    }

    public function test_unknown_words_do_not_hide_the_known_ones()
    {
        $this->assertSame(10, $this->search('magneziu citrate')[0]);
        $this->assertSame(110, $this->search('imuno tusin copii')[0]);
    }

    public function test_a_lone_number_does_not_match()
    {
        $this->assertSame(array(), $this->search('omega 3'), '„3” singur ar aduce apa oxigenata 3%');
        $this->assertSame(array(), $this->search('in'));
    }

    public function test_excerpt_only_match_is_kept_when_nothing_better_exists()
    {
        $this->assertSame(array(160), $this->search('armurariu'));
    }

    public function test_short_typo_found_only_in_a_description_is_not_enough()
    {
        $this->assertSame(array(), $this->search('serum'));
    }

    public function test_sku_fragment()
    {
        $this->assertSame(array(150), $this->search('48402570150'));
    }

    public function test_aliases()
    {
        $this->assertSame(221, $this->search('декспантенол', 'ru')[0]);
    }

    public function test_related_products_come_after_text_matches()
    {
        /* problema „Oase”: calciul, D3 si pachetul */
        $related = array(20, 30, 60, 80);
        $results = $this->search('calciu', 'ro', $related);

        $this->assertSame(array(20, 30), array_slice($results, 0, 2));
        $this->assertContains(60, $results, 'vitamina D3 vine prin problema');
        $this->assertGreaterThan(array_search(30, $results, true), array_search(60, $results, true));

        /* o cautare care nu apare in niciun titlu: doar produsele problemei */
        $this->assertSame(array(20, 30), $this->search('osteoporoza', 'ro', array(30, 20)));
    }

    public function test_out_of_stock_goes_after_in_stock()
    {
        $this->assertSame(array(210, 200), $this->search('rostopasca'));

        $index = self::index();
        $hidden = ht_se_product_ids($index, ht_se_rank($index, 'rostopasca'), 'ro', true);
        $this->assertSame(array(210), $hidden, 'magazinul ascunde produsele epuizate');
    }

    public function test_families_of_maps_any_translation()
    {
        $this->assertSame(array(10, 20), ht_se_families_of(self::index(), array(11, 20, 999)));
    }
}
