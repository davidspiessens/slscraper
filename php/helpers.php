<?php

declare(strict_types=1);

function get_db_connection(): mysqli
{
    $config = require __DIR__ . '/config.php';

    // "localhost" laat mysqli een unix-socket gebruiken i.p.v. TCP, waardoor
    // een SSH-tunnel op een custom poort genegeerd wordt. Forceer daarom TCP.
    if ($config['host'] === 'localhost') {
        $config['host'] = '127.0.0.1';
    }

    $mysqli = new mysqli(
        $config['host'],
        $config['user'],
        $config['password'],
        $config['database'],
        $config['port']
    );

    if ($mysqli->connect_errno) {
        http_response_code(500);
        die('Databaseconnectie mislukt: ' . htmlspecialchars($mysqli->connect_error));
    }

    $mysqli->set_charset('utf8mb4');

    return $mysqli;
}

const VAT_RATE = 1.21;
const VAT_COOKIE = 'vat_mode';

// Zelfde opkuislogica als create_products.js/link_products.js: bax "(B-Stock) ",
// progear "B-stock: " voorvoegsel, xlrpro " - [SECOND-HAND]"/" [SECOND-HAND]"
// achtervoegsel, tekst tussen haakjes en tekst na een liggend streepje
// omringd door spaties. Andere leveranciers hebben geen markering.
const BSTOCK_PREFIX_REGEX = '/^\(?b-stock\)?:?\s*/i';
// Aantal-voorvoegsel ("4x ...", "11+1 ..."), zie quantity.js. Moet gestript
// worden vóór de merk-prefix-match, anders linkt "4x QSC WL 3082" nooit aan
// hetzelfde product als "QSC WL 3082" — het aantal wordt apart bijgehouden
// in bstock_product.quantity.
const QUANTITY_PREFIX_REGEX = '/^(\d+)(?:\+\d+)?x?\s+/i';
const SECOND_HAND_SUFFIX_REGEX = '/\s*-?\s*\[second-hand\]\s*$/i';
const PAREN_REGEX = '/\s*\([^)]*\)/';
const DASH_SUFFIX_REGEX = '/\s+[-–—]\s+.*$/u';
// AED-feed dupliceert soms de merknaam (bv. "L-ACOUSTICS SPEAKER SYSTEM
// L- ACOUSTICS 5 XT" -> "L-ACOUSTICS 5 XT").
const LACOUSTICS_DUPLICATE_REGEX = '/L-ACOUSTICS\s+SPEAKER\s+SYSTEM\s+L-\s?ACOUSTICS/i';
// salesall: "Used | Merk | Model" of "B-Stock | Merk | Model" — enkel het
// modelgedeelte (na de tweede pipe) hoort in product.name, het merk zelf
// komt uit de brand-koppeling.
const PIPE_TITLE_REGEX = '/^(?:used|b-stock)\s*\|\s*[^|]+?\s*\|\s*(.+)$/i';

/** product.name mag geen merknaam bevatten (die komt uit de brand-koppeling,
 * zie brand.php/product.php). Bij salesall's pipe-formaat ("Used | Merk |
 * Model") wordt enkel het modelgedeelte gebruikt; bij andere leveranciers
 * begint de titel doorgaans met de merknaam zelf (bv. "Martin Audio AQ112
 * Subwoofer"), die vooraan wordt afgestript. $brandPrefixes = brand.name en
 * brand.first_word, langste eerst (bv. ["D&B Audiotechnik", "D&B"]) zodat
 * een kortere merknaam geen rommelrest achterlaat (vgl. link_products.js). */
function clean_product_name(string $title, array $brandPrefixes = []): string
{
    if (preg_match(PIPE_TITLE_REGEX, $title, $pipeMatch)) {
        return trim(preg_replace('/\s+/', ' ', preg_replace(QUANTITY_PREFIX_REGEX, '', $pipeMatch[1])));
    }

    // B-stock-voorvoegsel eerst weg (bax "(B-Stock) Fazley ...") — anders
    // begint de titel niet letterlijk met de merknaam en mist de brand-strip.
    $title = preg_replace(QUANTITY_PREFIX_REGEX, '', preg_replace(BSTOCK_PREFIX_REGEX, '', $title));

    foreach ($brandPrefixes as $prefix) {
        if ($prefix === null || $prefix === '') {
            continue;
        }
        $regex = '/^' . preg_quote($prefix, '/') . '\s+/i';
        if (preg_match($regex, $title)) {
            $title = preg_replace($regex, '', $title);
            break;
        }
    }

    $name = preg_replace(PAREN_REGEX, '', $title);
    $name = preg_replace(DASH_SUFFIX_REGEX, '', $name);
    $name = preg_replace(SECOND_HAND_SUFFIX_REGEX, '', $name);
    $name = preg_replace(LACOUSTICS_DUPLICATE_REGEX, 'L-ACOUSTICS', $name);
    $name = preg_replace('/\s+/', ' ', $name);
    return trim($name);
}

/** Normaliseert een naam enkel voor vergelijkingsdoeleinden: haakjes (en hun
 * inhoud) en koppeltekens worden genegeerd, zodat bv. "PLX1000" matcht met
 * het bestaande "PLX-1000" en "VM-50 actieve DJ-monitor" met het bestaande
 * "VM-50 actieve DJ-monitor (per stuk)" (waar de haakjes wél bij de officiële
 * naam horen). Zie ook link_products.js/create_products.js. */
function normalize_for_matching(string $name): string
{
    $normalized = mb_strtolower($name);
    $normalized = preg_replace('/\s*\([^)]*\)/', '', $normalized);
    $normalized = str_replace('nexus', 'nxs', $normalized); // Pioneer: "Nexus" is hetzelfde als "NXS"
    $normalized = preg_replace('/(\d)-[kw](?=\s|$)/', '$1', $normalized); // kleursuffix na een cijfer ("PLX-500-K/-W") telt niet mee
    $normalized = str_replace('-', '', $normalized);
    // Spaties tellen niet mee ("CDJ-1000 MK3" == "CDJ-1000MK3"), zie link_products.js.
    return preg_replace('/\s+/', '', $normalized);
}

/**
 * Substring-match die onverschillig is voor scheidingstekens en spaties:
 * "cdj 1000", "cdj-1000" en "cdj1000" vinden alle drie "Pioneer CDJ-1000MK3".
 * Elke reeks niet-letters/cijfers telt als één scheidingsteken; daarna wordt
 * zowel met als zonder spaties vergeleken. Voor het zonder-spaties-geval
 * moet de zoekterm minstens 4 tekens bevatten, anders geven korte termen
 * te veel toevalstreffers over woordgrenzen heen.
 */
function search_text_contains(string $query, string $text): bool
{
    $spaced = static fn(string $s): string => trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($s)));

    $queryNorm = $spaced($query);
    if ($queryNorm === '') {
        return false;
    }
    $textNorm = $spaced($text);

    if (mb_strpos($textNorm, $queryNorm) !== false) {
        return true;
    }

    $queryCompact = str_replace(' ', '', $queryNorm);
    return mb_strlen($queryCompact) >= 4 && mb_strpos(str_replace(' ', '', $textNorm), $queryCompact) !== false;
}

/** Normaliseert een woord voor zoekvergelijking: lowercase, leestekens rond het woord weg. */
function normalize_search_word(string $word): string
{
    return trim(mb_strtolower($word), ".,;:()[]{}!?\"'-");
}

/**
 * Toegestane Levenshtein-afstand voor een woordpaar, op basis van het
 * kortste van de twee woorden. Bewust streng (1 typfout voor de meeste
 * woorden) — anders matchen te veel onverwante korte woorden toevallig
 * binnen de drempel (bv. "Orange" met "Pionner").
 */
function fuzzy_word_threshold(int $shorterLength): int
{
    if ($shorterLength <= 7) {
        return 1;
    }
    if ($shorterLength <= 12) {
        return 2;
    }
    return 3;
}

/**
 * Fuzzy-match: elk woord van $query moet ergens in $text een woord vinden
 * met een Levenshtein-afstand binnen de drempel (schaalt met de lengte van
 * het kortste woord van het paar). Woorden waarvan de lengte te veel
 * verschilt worden niet vergeleken. Woordvolgorde maakt niet uit.
 * levenshtein() ondersteunt max. 255 tekens per string, dus langere woorden
 * worden overgeslagen.
 */
function fuzzy_matches(string $query, string $text): bool
{
    $queryWords = array_values(array_filter(array_map('normalize_search_word', preg_split('/\s+/', $query) ?: [])));
    $textWords = array_values(array_filter(array_map('normalize_search_word', preg_split('/\s+/', $text) ?: [])));

    if (empty($queryWords) || empty($textWords)) {
        return false;
    }

    foreach ($queryWords as $queryWord) {
        $queryLen = mb_strlen($queryWord);
        if ($queryLen > 255 || $queryLen < 3) {
            // Te korte woorden (1-2 tekens) geven te veel toevalstreffers.
            continue;
        }

        $found = false;
        foreach ($textWords as $textWord) {
            $textLen = mb_strlen($textWord);
            if ($textLen > 255 || $textLen < 3) {
                continue;
            }

            $threshold = fuzzy_word_threshold(min($queryLen, $textLen));
            if (abs($queryLen - $textLen) > $threshold) {
                continue;
            }

            if (levenshtein($queryWord, $textWord) <= $threshold) {
                $found = true;
                break;
            }
        }
        if (!$found) {
            return false;
        }
    }

    return true;
}

/** Geeft de huidige BTW-vermenigvuldigingsfactor terug (1.21 bij incl., anders 1.0). Alle prijzen in de DB staan excl. BTW. */
function get_vat_multiplier(): float
{
    return (($_COOKIE[VAT_COOKIE] ?? 'excl') === 'incl') ? VAT_RATE : 1.0;
}

function euro(?string $value): string
{
    if ($value === null) {
        return '-';
    }
    return '€ ' . number_format((float) $value * get_vat_multiplier(), 2, ',', '.');
}

/** Zoals euro(), maar negeert de incl./excl. BTW-toggle: toont altijd excl. BTW. */
function euro_excl(?string $value): string
{
    if ($value === null) {
        return '-';
    }
    return '€ ' . number_format((float) $value, 2, ',', '.');
}

/** Rendert de incl./excl. BTW-toggle. Te plaatsen bovenaan elke pagina. */
function render_vat_toggle(): string
{
    // Schakelaar excl./incl. btw in de bovenbalk (render_topbar).
    $isIncl = get_vat_multiplier() > 1.0;
    $redirect = urlencode($_SERVER['REQUEST_URI'] ?? 'index.php');
    return '<div class="seg" role="group" aria-label="Prijzen">'
        . '<a href="toggle_vat.php?mode=excl&amp;redirect=' . $redirect . '"' . (!$isIncl ? ' class="on" aria-current="true"' : '') . '>Excl. btw</a>'
        . '<a href="toggle_vat.php?mode=incl&amp;redirect=' . $redirect . '"' . ($isIncl ? ' class="on" aria-current="true"' : '') . '>Incl. btw</a>'
        . '</div>';
}

/** Tooltip voor een verkoop in de grafiek, met marge t.o.v. de aankoop als die bekend is. */
function chart_sale_tooltip(float $price, int $t, ?float $purchasePrice): string
{
    $tooltip = 'Verkoop: ' . euro((string) $price) . ' op ' . date('d/m/Y', $t);
    if ($purchasePrice !== null) {
        $tooltip .= ' (marge ' . euro_excl((string) ($price - $purchasePrice)) . ' excl. BTW)';
    }
    return $tooltip;
}

/** Groene driehoek: verkoop, onderscheiden van de gele aankoop-diamant. */
function chart_sale_marker(float $x, float $y, string $tooltip): string
{
    $size = 6;
    $pts = "$x," . ($y - $size) . " " . ($x + $size) . "," . ($y + $size) . " " . ($x - $size) . "," . ($y + $size);
    return '<polygon points="' . $pts . '" fill="#2ecc71" stroke="#000" stroke-width="1.5"><title>' . htmlspecialchars($tooltip) . '</title></polygon>';
}

/** Gestippelde lijn van aankoop naar verkoop: groen bij winst, rood bij verlies. */
function chart_sale_link(array $from, array $to, float $purchasePrice, float $salePrice): string
{
    $color = $salePrice >= $purchasePrice ? '#27ae60' : '#c0392b';
    return '<line x1="' . $from[0] . '" y1="' . $from[1] . '" x2="' . $to[0] . '" y2="' . $to[1]
        . '" stroke="' . $color . '" stroke-width="2" stroke-dasharray="5,3" />';
}

/** Legenda-item voor verkopen (marker + uitleg van de verbindingslijn). */
function chart_sale_legend(): string
{
    return '<span style="display:inline-block; margin-right:1rem;">'
        . '<span style="display:inline-block; width:0; height:0; border-left:6px solid transparent; border-right:6px solid transparent; border-bottom:10px solid #2ecc71; margin-right:0.3rem; vertical-align:middle;"></span>'
        . 'Verkoop (lijn vanaf aankoop: <span style="color:#27ae60;">winst</span> / <span style="color:#c0392b;">verlies</span>)</span>';
}

/**
 * Rendert een SVG line-chart van de prijshistoriek (chronologisch, oud ->
 * nieuw). $purchases (optioneel, elk met price/invoice_date/label) wordt als
 * duidelijk onderscheiden gele diamant tussen de prijspunten getoond — de
 * x-as is gelijk verdeeld per datapunt (geen echte tijdsas), dus aankopen
 * worden chronologisch tussen de prijspunten ingevoegd i.p.v. op hun exacte
 * datum gepositioneerd.
 *
 * $sales (optioneel, elk met price/invoice_date/key) toont verkopen als groene
 * driehoek; 'key' verwijst naar de 'key' van de bijbehorende aankoop, waarmee
 * een gestippelde lijn aankoop -> verkoop wordt getekend.
 */
function render_price_chart(array $history, array $purchases = [], array $sales = []): string
{
    if (empty($history) && empty($purchases)) {
        return '<p>Geen prijshistoriek beschikbaar.</p>';
    }

    $width = 800;
    $height = 300;
    $padL = 70;
    $padR = 20;
    $padT = 20;
    $padB = 30;
    $plotW = $width - $padL - $padR;
    $plotH = $height - $padT - $padB;

    $events = [];
    foreach ($history as $h) {
        $events[] = ['type' => 'price', 'price' => (float) $h['priceNow'], 't' => strtotime($h['created'])];
    }
    foreach ($purchases as $p) {
        $events[] = ['type' => 'purchase', 'price' => (float) $p['price'], 't' => strtotime($p['invoice_date']), 'label' => $p['label'] ?? null, 'key' => $p['key'] ?? null];
    }
    $purchasePriceByKey = [];
    foreach ($purchases as $p) {
        if (isset($p['key'])) {
            $purchasePriceByKey[$p['key']] = (float) $p['price'];
        }
    }
    foreach ($sales as $sa) {
        $events[] = ['type' => 'sale', 'price' => (float) $sa['price'], 't' => strtotime($sa['invoice_date']), 'key' => $sa['key'] ?? null];
    }
    usort($events, fn($a, $b) => $a['t'] <=> $b['t']);

    $allPrices = array_column($events, 'price');
    $min = min($allPrices);
    $max = max($allPrices);
    if ($min === $max) {
        $min -= 1;
        $max += 1;
    }

    $count = count($events);
    $stepX = $count > 1 ? $plotW / ($count - 1) : 0;

    $toXY = function (float $price, int $index) use ($padL, $padT, $plotW, $plotH, $stepX, $min, $max) {
        $x = $padL + $index * $stepX;
        $y = $padT + $plotH - (($price - $min) / ($max - $min)) * $plotH;
        return [round($x, 1), round($y, 1)];
    };

    $toStr = fn(array $points): string => implode(' ', array_map(fn($p) => "{$p[0]},{$p[1]}", $points));

    $pricePoints = [];
    $circles = '';
    $purchaseMarkers = '';
    $purchasePos = [];
    $saleLinks = [];
    foreach ($events as $i => $e) {
        [$x, $y] = $toXY($e['price'], $i);
        if ($e['type'] === 'purchase' && $e['key'] !== null) {
            $purchasePos[$e['key']] = [$x, $y];
        }
    }
    foreach ($events as $i => $e) {
        [$x, $y] = $toXY($e['price'], $i);
        if ($e['type'] === 'sale') {
            $purchasePrice = $purchasePriceByKey[$e['key']] ?? null;
            $purchaseMarkers .= chart_sale_marker($x, $y, chart_sale_tooltip($e['price'], $e['t'], $purchasePrice));
            if ($purchasePrice !== null && isset($purchasePos[$e['key']])) {
                $saleLinks[] = chart_sale_link($purchasePos[$e['key']], [$x, $y], $purchasePrice, $e['price']);
            }
        } elseif ($e['type'] === 'price') {
            $pricePoints[] = [$x, $y];
            $tooltip = euro((string) $e['price']) . ' op ' . date('d/m/Y', $e['t']);
            $circles .= '<circle cx="' . $x . '" cy="' . $y . '" r="3" fill="#0a4d92"><title>' . htmlspecialchars($tooltip) . '</title></circle>';
        } elseif ($e['type'] === 'purchase') {
            $tooltip = 'Aankoop: ' . euro((string) $e['price']) . ' op ' . date('d/m/Y', $e['t']) . (!empty($e['label']) ? ' (' . $e['label'] . ')' : '');
            $size = 6;
            $pts = "$x," . ($y - $size) . " " . ($x + $size) . ",$y $x," . ($y + $size) . " " . ($x - $size) . ",$y";
            $purchaseMarkers .= '<polygon points="' . $pts . '" fill="#f1c40f" stroke="#000" stroke-width="1.5"><title>' . htmlspecialchars($tooltip) . '</title></polygon>';
        }
    }

    // Datumlabels op de x-as (max 6, evenredig verspreid over alle punten)
    $labelCount = min(6, $count);
    $labelIndices = [];
    for ($i = 0; $i < $labelCount; $i++) {
        $labelIndices[] = $labelCount > 1 ? (int) round($i * ($count - 1) / ($labelCount - 1)) : 0;
    }
    $labelIndices = array_values(array_unique($labelIndices));

    $xLabels = '';
    foreach ($labelIndices as $idx) {
        [$x, ] = $toXY($events[$idx]['price'], $idx);
        $dateStr = date('d/m', $events[$idx]['t']);
        $xLabels .= '<text x="' . $x . '" y="' . ($padT + $plotH + 15) . '" text-anchor="middle">' . htmlspecialchars($dateStr) . '</text>';
    }

    $legend = '';
    if (!empty($purchases)) {
        $legend = '<div style="margin-bottom:0.4rem; font-size:0.85rem;"><span style="display:inline-block; margin-right:1rem;"><span style="display:inline-block; width:10px; height:10px; background:#f1c40f; border:1.5px solid #000; transform:rotate(45deg); margin-right:0.4rem; vertical-align:middle;"></span>Aankoop</span>'
            . (!empty($sales) ? chart_sale_legend() : '') . '</div>';
    }

    ob_start();
    ?>
    <?= $legend ?>
    <svg viewBox="0 0 <?= $width ?> <?= $height ?>" xmlns="http://www.w3.org/2000/svg" style="width:100%; height:auto; font-size:11px; font-family:Arial, sans-serif;">
        <line x1="<?= $padL ?>" y1="<?= $padT ?>" x2="<?= $padL ?>" y2="<?= $padT + $plotH ?>" stroke="#ccc" />
        <line x1="<?= $padL ?>" y1="<?= $padT + $plotH ?>" x2="<?= $padL + $plotW ?>" y2="<?= $padT + $plotH ?>" stroke="#ccc" />
        <text x="4" y="<?= $padT + 4 ?>"><?= htmlspecialchars(euro((string) $max)) ?></text>
        <text x="4" y="<?= $padT + $plotH ?>"><?= htmlspecialchars(euro((string) $min)) ?></text>
        <polyline points="<?= $toStr($pricePoints) ?>" fill="none" stroke="#0a4d92" stroke-width="2" />
        <?= implode('', $saleLinks) ?>
        <?= $circles ?>
        <?= $purchaseMarkers ?>
        <?= $xLabels ?>
    </svg>
    <?php
    return ob_get_clean();
}

/**
 * Rendert een SVG line-chart met meerdere prijsreeksen (bv. één per
 * bstock-listing) op een gedeelde tijdsas. $purchases (optioneel, elk met
 * t/price/label) wordt als duidelijk onderscheiden gele diamant op hun
 * werkelijke datum getoond, apart van de (kleinere, gekleurde) b-stock
 * prijspunten. $sales (optioneel, elk met t/price/key) wordt als groene
 * driehoek getoond, met een gestippelde lijn naar de aankoop met dezelfde key.
 */
function render_multi_price_chart(array $series, array $purchases = [], array $sales = []): string
{
    $allPoints = !empty($series) ? array_merge(...array_column($series, 'points')) : [];
    if (empty($allPoints) && empty($purchases)) {
        return '<p>Geen prijshistoriek beschikbaar.</p>';
    }

    $width = 800;
    $height = 320;
    $padL = 70;
    $padR = 20;
    $padT = 20;
    $padB = 30;
    $plotW = $width - $padL - $padR;
    $plotH = $height - $padT - $padB;

    $times = array_merge(array_column($allPoints, 't'), array_column($purchases, 't'), array_column($sales, 't'));
    $prices = array_merge(array_column($allPoints, 'price'), array_column($purchases, 'price'), array_column($sales, 'price'));

    $minT = min($times);
    $maxT = max($times);
    if ($minT === $maxT) {
        $minT -= 1;
        $maxT += 1;
    }

    $minP = min($prices);
    $maxP = max($prices);
    if ($minP === $maxP) {
        $minP -= 1;
        $maxP += 1;
    }

    $colors = ['#0a4d92', '#c0392b', '#27ae60', '#8e44ad', '#e67e22', '#16a085', '#d35400', '#2c3e50', '#f39c12', '#7f8c8d'];

    $toXY = function (int $t, float $price) use ($padL, $padT, $plotW, $plotH, $minT, $maxT, $minP, $maxP) {
        $x = $padL + (($t - $minT) / ($maxT - $minT)) * $plotW;
        $y = $padT + $plotH - (($price - $minP) / ($maxP - $minP)) * $plotH;
        return [round($x, 1), round($y, 1)];
    };

    $polylines = '';
    $legend = '';
    foreach (array_values($series) as $i => $s) {
        $color = $colors[$i % count($colors)];
        $points = array_map(fn($p) => $toXY($p['t'], $p['price']), $s['points']);
        $pointsStr = implode(' ', array_map(fn($p) => "{$p[0]},{$p[1]}", $points));

        // Optionele extra's per reeks: 'id' (listing-id, voor het oplichten van de
        // tabelrij via data-listing), 'supplier' en 'title' (tooltip),
        // 'quantity' (> 1: prijzen zijn per stuk).
        $listingAttr = isset($s['id']) ? ' data-listing="' . (int) $s['id'] . '"' : '';
        $extraTooltip = '';
        if (!empty($s['supplier'])) {
            $extraTooltip .= "\nLeverancier: " . $s['supplier'];
        }
        if (!empty($s['title'])) {
            $extraTooltip .= "\n" . $s['title'];
        }
        $perUnit = (int) ($s['quantity'] ?? 1) > 1 ? ' (per stuk, ×' . (int) $s['quantity'] . ')' : '';

        if (count($points) > 1) {
            $polylines .= '<polyline class="series-line"' . $listingAttr . ' points="' . htmlspecialchars($pointsStr) . '" fill="none" stroke="' . $color . '" stroke-width="2" />';
        }
        foreach ($points as $j => $p) {
            $tooltip = euro((string) $s['points'][$j]['price']) . $perUnit . ' op ' . date('d/m/Y', $s['points'][$j]['t']) . $extraTooltip;
            // Onzichtbare, grotere cirkel als hover-doel: de zichtbare stip (r=3) is lastig te raken.
            $polylines .= '<g class="series-point"' . $listingAttr . '>'
                . '<circle cx="' . $p[0] . '" cy="' . $p[1] . '" r="8" fill="transparent" />'
                . '<circle cx="' . $p[0] . '" cy="' . $p[1] . '" r="3" fill="' . $color . '" />'
                . '<title>' . htmlspecialchars($tooltip) . '</title></g>';
        }

        $legend .= '<span' . $listingAttr . ' style="display:inline-block; margin-right:1rem;">'
            . '<span style="display:inline-block; width:10px; height:10px; background:' . $color . '; margin-right:0.3rem;"></span>'
            . htmlspecialchars($s['label']) . '</span>';
    }

    // Aankopen: opvallend andere vorm (gele diamant i.p.v. cirkel) en niet
    // per-listing gekleurd, zodat ze in één oogopslag te onderscheiden zijn
    // van de b-stock prijspunten.
    $purchaseMarkers = '';
    foreach ($purchases as $p) {
        [$x, $y] = $toXY($p['t'], $p['price']);
        $tooltip = 'Aankoop: ' . euro((string) $p['price']) . ' op ' . date('d/m/Y', $p['t']) . (!empty($p['label']) ? ' (' . $p['label'] . ')' : '');
        $size = 6;
        $pts = "$x," . ($y - $size) . " " . ($x + $size) . ",$y $x," . ($y + $size) . " " . ($x - $size) . ",$y";
        $purchaseMarkers .= '<polygon points="' . $pts . '" fill="#f1c40f" stroke="#000" stroke-width="1.5"><title>' . htmlspecialchars($tooltip) . '</title></polygon>';
    }
    if (!empty($purchases)) {
        $legend .= '<span style="display:inline-block; margin-right:1rem;">'
            . '<span style="display:inline-block; width:10px; height:10px; background:#f1c40f; border:1.5px solid #000; transform:rotate(45deg); margin-right:0.3rem; vertical-align:middle;"></span>'
            . 'Aankoop</span>';
    }

    // Verkopen: groene driehoek, met gestippelde lijn vanaf de bijbehorende
    // aankoop (zelfde 'key'): groen bij winst, rood bij verlies.
    $saleLinks = '';
    $purchaseByKey = [];
    foreach ($purchases as $p) {
        if (isset($p['key'])) {
            $purchaseByKey[$p['key']] = $p;
        }
    }
    foreach ($sales as $sa) {
        $purchase = $purchaseByKey[$sa['key'] ?? null] ?? null;
        [$x, $y] = $toXY($sa['t'], (float) $sa['price']);
        $purchasePrice = $purchase ? (float) $purchase['price'] : null;
        $purchaseMarkers .= chart_sale_marker($x, $y, chart_sale_tooltip((float) $sa['price'], $sa['t'], $purchasePrice));
        if ($purchase) {
            $saleLinks .= chart_sale_link($toXY($purchase['t'], $purchasePrice), [$x, $y], $purchasePrice, (float) $sa['price']);
        }
    }
    if (!empty($sales)) {
        $legend .= chart_sale_legend();
    }

    // Datumlabels op de x-as (6 evenredig verspreide tijdstippen tussen minT en maxT)
    $tickCount = 6;
    $xLabels = '';
    for ($i = 0; $i < $tickCount; $i++) {
        $t = $tickCount > 1 ? $minT + ($maxT - $minT) * $i / ($tickCount - 1) : $minT;
        $x = round($padL + (($t - $minT) / ($maxT - $minT)) * $plotW, 1);
        $dateStr = date('d/m', (int) $t);
        $xLabels .= '<text x="' . $x . '" y="' . ($padT + $plotH + 15) . '" text-anchor="middle">' . htmlspecialchars($dateStr) . '</text>';
    }

    ob_start();
    ?>
    <div style="margin-bottom: 0.5rem; font-size: 0.85rem;"><?= $legend ?></div>
    <svg viewBox="0 0 <?= $width ?> <?= $height ?>" xmlns="http://www.w3.org/2000/svg" style="width:100%; height:auto; font-size:11px; font-family:Arial, sans-serif;">
        <line x1="<?= $padL ?>" y1="<?= $padT ?>" x2="<?= $padL ?>" y2="<?= $padT + $plotH ?>" stroke="#ccc" />
        <line x1="<?= $padL ?>" y1="<?= $padT + $plotH ?>" x2="<?= $padL + $plotW ?>" y2="<?= $padT + $plotH ?>" stroke="#ccc" />
        <text x="4" y="<?= $padT + 4 ?>"><?= htmlspecialchars(euro((string) $maxP)) ?></text>
        <text x="4" y="<?= $padT + $plotH ?>"><?= htmlspecialchars(euro((string) $minP)) ?></text>
        <?= $polylines ?>
        <?= $saleLinks ?>
        <?= $purchaseMarkers ?>
        <?= $xLabels ?>
    </svg>
    <?php
    return ob_get_clean();
}

/** Achtergrondkleur voor een log-status, zie runs.php/run.php. */
function log_status_color(string $status): string
{
    return match ($status) {
        'success' => '#d4f7d4',
        'warning' => '#fff3cd',
        'error' => '#f8d7da',
        'incomplete' => '#eee',
        default => '#fff',
    };
}

/** Kort symbool voor een log-status, zie runs.php/run.php. */
function log_status_symbol(string $status): string
{
    return match ($status) {
        'success' => '&#10003;',   // ✓
        'warning' => '&#9888;',    // ⚠
        'error' => '&#10007;',     // ✗
        'incomplete' => '&hellip;',
        default => '?',
    };
}

/** Rendert een <tr> met de kolommen die alle producttabellen gemeen hebben.
 * $extraBadge (optioneel) wordt na de titel-links getoond, bv. het
 * "gelijkaardig"-label op search.php bij een fuzzy match. */
function render_product_row(array $row, bool $showGenerateAction = false, ?string $extraBadge = null): void
{
    $redirectTarget = htmlspecialchars($_SERVER['REQUEST_URI'] ?? 'index.php');
    // Gearchiveerd (rood, ongewijzigd) en genegeerd (grijs) zijn twee
    // verschillende toestanden — apart te onderscheiden i.p.v. dezelfde
    // kleur. Een product/bstock_product met een genegeerd merk telt ook als
    // genegeerd. Bij allebei tegelijk krijgt archived voorrang.
    if (!empty($row['archived'])) {
        $rowStyle = ' style="background-color: #f8d7da;"';
    } elseif (!empty($row['ignored']) || !empty($row['brand_ignored'])) {
        $rowStyle = ' style="background-color: #e2e3e5;"';
    } else {
        $rowStyle = '';
    }
    $urlHost = preg_replace('/^www\./', '', (string) parse_url($row['url'], PHP_URL_HOST));
    $quantity = max(1, (int) ($row['quantity'] ?? 1));
    ?>
    <tr<?= $rowStyle ?> data-listing-id="<?= (int) $row['id'] ?>">
        <td>
            <a href="bstock_product.php?id=<?= (int) $row['id'] ?>"><?= htmlspecialchars($row['title']) ?></a>
            <?php if ($quantity > 1): ?>
                <span title="Set/pakket van <?= $quantity ?> stuks" style="background:#eef; border-radius:3px; padding:0 0.3rem; font-size:0.85em;">&times;<?= $quantity ?></span>
            <?php endif; ?>
            <?php if (!empty($row['product_id'])): ?>
                &nbsp;<a href="product.php?id=<?= (int) $row['product_id'] ?>" title="Bekijk productoverzicht">&#128230;</a>
            <?php endif; ?>
            &nbsp;<a href="<?= htmlspecialchars($row['url']) ?>" target="_blank" rel="noopener" title="Bekijk op <?= htmlspecialchars($urlHost) ?>">&#8599;</a>
            <?= $extraBadge ?? '' ?>
        </td>
        <td>
            <?php if ($row['brand_id']): ?>
                <a href="brand.php?id=<?= (int) $row['brand_id'] ?>"><?= htmlspecialchars($row['brand_name']) ?></a>
            <?php else: ?>
                -
            <?php endif; ?>
        </td>
        <td>
            <?php if (!empty($row['supplier_id']) && isset($row['supplier_name'])): ?>
                <a href="supplier.php?id=<?= (int) $row['supplier_id'] ?>"><?= htmlspecialchars($row['supplier_name']) ?></a>
            <?php else: ?>
                <?= isset($row['supplier_name']) ? htmlspecialchars($row['supplier_name']) : '-' ?>
            <?php endif; ?>
        </td>
        <?php $isLowest = $row['lowest_price'] !== null && (float) $row['priceNow'] === (float) $row['lowest_price']; ?>
        <td class="num"><?= $row['weight'] === null ? '-' : htmlspecialchars((string) $row['weight']) ?></td>
        <td class="num"><?= euro($row['priceOriginal']) ?></td>
        <td class="num"<?= $isLowest ? ' style="background-color: #d4f7d4;"' : '' ?>>
            <?= euro($row['priceNow']) ?>
            <?php if ($quantity > 1 && $row['priceNow'] !== null): ?>
                <br><small>(<?= euro((string) ((float) $row['priceNow'] / $quantity)) ?>/stuk)</small>
            <?php endif; ?>
        </td>
        <td class="num"><?= euro($row['price_diff']) ?></td>
        <td class="num"><?= euro($row['highest_price']) ?></td>
        <td class="num"><?= euro($row['lowest_price']) ?></td>
        <td><?= htmlspecialchars($row['discount_label'] ?? '') ?></td>
        <td><?= htmlspecialchars($row['price_created']) ?></td>
        <td><?= htmlspecialchars($row['product_created']) ?></td>
        <td>
            <form method="post" action="ignore_bstock_product.php" style="margin:0;">
                <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
                <input type="hidden" name="redirect" value="<?= $redirectTarget ?>">
                <button type="submit" title="Negeren" onclick="return confirm('Dit product negeren?');">&#128683;</button>
            </form>
            <?php if ($showGenerateAction && empty($row['product_id']) && !empty($row['brand_id'])): ?>
                <form method="post" action="generate_product.php" style="margin:0.3rem 0 0 0;">
                    <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
                    <input type="hidden" name="redirect" value="<?= $redirectTarget ?>">
                    <button type="submit" title="Genereer product">&#128279;</button>
                </form>
            <?php endif; ?>
        </td>
    </tr>
    <?php
}

/** Serienummers per aankoop: [purchase_id => [['serial' => …, 'label' => …], …]], in volgorde van position. */
function purchase_serials(mysqli $mysqli, array $purchaseIds): array
{
    $purchaseIds = array_values(array_unique(array_map('intval', $purchaseIds)));
    if (empty($purchaseIds)) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($purchaseIds), '?'));
    $stmt = $mysqli->prepare(
        "SELECT purchase_id, serial, label FROM purchase_serial
         WHERE purchase_id IN ($placeholders) ORDER BY purchase_id, position, id"
    );
    $stmt->bind_param(str_repeat('i', count($purchaseIds)), ...$purchaseIds);
    $stmt->execute();
    $serials = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $serials[(int) $row['purchase_id']][] = ['serial' => $row['serial'], 'label' => $row['label']];
    }
    $stmt->close();
    return $serials;
}

/** "ABC123 (zender), DEF456 (ontvanger)" */
function format_serials(array $serials): string
{
    return implode(', ', array_map(
        fn($s) => $s['serial'] . ($s['label'] !== null && $s['label'] !== '' ? ' (' . $s['label'] . ')' : ''),
        $serials
    ));
}

/** Serienummers uit het aankoopformulier (serial[] en serial_label[]); lege regels en dubbels vallen weg. */
function serials_from_post(): array
{
    $serials = [];
    $labels = (array) ($_POST['serial_label'] ?? []);
    foreach ((array) ($_POST['serial'] ?? []) as $i => $serial) {
        $serial = trim((string) $serial);
        if ($serial === '' || isset($serials[$serial])) {
            continue;
        }
        $label = trim((string) ($labels[$i] ?? ''));
        $serials[$serial] = ['serial' => $serial, 'label' => $label === '' ? null : $label];
    }
    return array_values($serials);
}

/** Vervangt de serienummers van een aankoop. */
function save_purchase_serials(mysqli $mysqli, int $purchaseId, array $serials): void
{
    $stmt = $mysqli->prepare('DELETE FROM purchase_serial WHERE purchase_id = ?');
    $stmt->bind_param('i', $purchaseId);
    $stmt->execute();
    $stmt->close();

    $stmt = $mysqli->prepare('INSERT INTO purchase_serial (purchase_id, serial, label, position) VALUES (?, ?, ?, ?)');
    foreach ($serials as $i => $s) {
        $position = $i + 1;
        $stmt->bind_param('issi', $purchaseId, $s['serial'], $s['label'], $position);
        $stmt->execute();
    }
    $stmt->close();
}

/** Gedeelde stijl en licht/donker-thema; na de eigen <style> van de pagina in <head> zetten. */
function render_theme_head(): string
{
    return '<meta name="viewport" content="width=device-width, initial-scale=1">' . "\n"
        . '    <link rel="preconnect" href="https://fonts.googleapis.com">' . "\n"
        . '    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">' . "\n"
        . '    <link rel="stylesheet" href="assets/app.css?v=2">' . "\n"
        . '    <script src="assets/theme.js?v=1"></script>';
}

/** Bovenbalk met navigatie, zoekveld en de licht/donker-knop; direct na <body>. */
function render_topbar(): string
{
    $current = basename($_SERVER['SCRIPT_NAME'] ?? '');
    $links = [
        'index.php' => 'Overzicht',
        'purchases.php' => 'Aankopen',
        'sales.php' => 'Verkopen',
        'manage_brands.php' => 'Merken',
        'runs.php' => 'Runs',
    ];
    // Subpagina's markeren het bijhorende menu-item.
    $current = [
        'add_purchase.php' => 'purchases.php',
        'add_sale.php' => 'sales.php',
        'run.php' => 'runs.php',
        'brand.php' => 'manage_brands.php',
    ][$current] ?? $current;
    $nav = '';
    foreach ($links as $href => $label) {
        $nav .= '<a href="' . $href . '"' . ($href === $current ? ' class="active"' : '') . '>' . $label . '</a>';
    }
    $q = htmlspecialchars($_GET['q'] ?? '');
    return '<header class="topbar"><a class="brand" href="index.php">AFTER<span> | </span>DARK</a>'
        . '<nav>' . $nav . '</nav>'
        . render_vat_toggle()
        . '<form method="get" action="search.php"><input type="search" name="q" placeholder="Zoeken…" value="' . $q . '"></form>'
        . '<button type="button" class="theme-toggle" aria-label="Licht of donker thema"></button></header>';
}
