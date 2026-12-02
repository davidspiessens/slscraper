<?php

declare(strict_types=1);

require __DIR__ . '/helpers.php';

$productId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$productId) {
    http_response_code(400);
    die('Ongeldig of ontbrekend product-id.');
}

$mysqli = get_db_connection();

$productStmt = $mysqli->prepare(
    'SELECT p.id, p.name, p.ean, p.archived, p.ignored, p.created, p.deal_price,
            b.id AS brand_id, b.name AS brand_name, b.weight
     FROM product p
     LEFT JOIN brand b ON b.id = p.brand_id
     WHERE p.id = ?'
);
$productStmt->bind_param('i', $productId);
$productStmt->execute();
$product = $productStmt->get_result()->fetch_assoc();
$productStmt->close();

if (!$product) {
    http_response_code(404);
    die('Product niet gevonden.');
}

$listingsSql = "
    SELECT bp.id, bp.title, bp.quantity, bp.url, bp.created AS product_created, bp.product_id, bp.ignored, bp.archived,
           b.id AS brand_id, b.name AS brand_name, b.weight, b.ignored AS brand_ignored,
           sup.id AS supplier_id, sup.name AS supplier_name,
           lp.priceOriginal, lp.priceNow, lp.discount_label, lp.created AS price_created,
           (lp.priceOriginal - lp.priceNow) AS price_diff,
           pr.highest_price, pr.lowest_price
    FROM bstock_product bp
    LEFT JOIN brand b ON b.id = bp.brand_id
    LEFT JOIN supplier sup ON sup.id = bp.supplier_id
    JOIN (
        SELECT bpp.bstock_product_id, bpp.priceOriginal, bpp.priceNow, bpp.discount_label, bpp.created
        FROM bstock_product_price bpp
        INNER JOIN (
            SELECT bstock_product_id, MAX(id) AS max_id
            FROM bstock_product_price
            GROUP BY bstock_product_id
        ) m ON m.max_id = bpp.id
    ) lp ON lp.bstock_product_id = bp.id
    JOIN (
        SELECT bstock_product_id,
               MAX(priceNow) AS highest_price,
               MIN(priceNow) AS lowest_price
        FROM bstock_product_price
        GROUP BY bstock_product_id
    ) pr ON pr.bstock_product_id = bp.id
    WHERE bp.product_id = ? AND bp.ignored = 0
    ORDER BY bp.created DESC
";

$listingsStmt = $mysqli->prepare($listingsSql);
$listingsStmt->bind_param('i', $productId);
$listingsStmt->execute();
$listings = $listingsStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$listingsStmt->close();

$priceSeries = [];
$listingIds = array_column($listings, 'id');
if (!empty($listingIds)) {
    $placeholders = implode(',', array_fill(0, count($listingIds), '?'));
    $types = str_repeat('i', count($listingIds));

    $historyStmt = $mysqli->prepare(
        "SELECT bstock_product_id, priceNow, created
         FROM bstock_product_price
         WHERE bstock_product_id IN ($placeholders)
         ORDER BY created ASC, id ASC"
    );
    $historyStmt->bind_param($types, ...$listingIds);
    $historyStmt->execute();
    $priceHistoryRows = $historyStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $historyStmt->close();

    // Een lot van bv. 4 stuks toont een veelvoud van de prijs van een los
    // stuk — zonder normalisatie zou zo'n listing de laagste/hoogste prijs
    // en de grafiek van dit (per-stuk) canonieke product volledig
    // vertekenen. Elke listing wordt dus herleid tot prijs-per-stuk vóór
    // vergelijking; de rij-weergave (render_product_row) toont daarnaast nog
    // gewoon de werkelijke, ongedeelde lotprijs.
    $quantityByListingId = array_column($listings, 'quantity', 'id');

    $pointsByListing = [];
    foreach ($priceHistoryRows as $row) {
        $quantity = max(1, (int) ($quantityByListingId[$row['bstock_product_id']] ?? 1));
        $pointsByListing[$row['bstock_product_id']][] = [
            't' => strtotime($row['created']),
            'price' => (float) $row['priceNow'] / $quantity,
        ];
    }

    $listingById = [];
    foreach ($listings as $listing) {
        $listingById[(int) $listing['id']] = $listing;
    }

    foreach ($pointsByListing as $listingId => $points) {
        $quantity = max(1, (int) ($quantityByListingId[$listingId] ?? 1));
        $label = $quantity > 1 ? "#$listingId (×$quantity, per stuk)" : "#$listingId";
        $priceSeries[] = [
            'id' => (int) $listingId,
            'label' => $label,
            'points' => $points,
            'quantity' => $quantity,
            'supplier' => $listingById[(int) $listingId]['supplier_name'] ?? null,
            'title' => $listingById[(int) $listingId]['title'] ?? null,
        ];
    }
}
$allPrices = array_column(array_merge(...array_column($priceSeries, 'points')), 'price');
$minPrice = empty($allPrices) ? null : (string) min($allPrices);
$maxPrice = empty($allPrices) ? null : (string) max($allPrices);

$suppliersStmt = $mysqli->prepare(
    'SELECT s.name AS supplier_name, ps.url
     FROM product_x_supplier ps
     JOIN supplier s ON s.id = ps.supplier_id
     WHERE ps.product_id = ?
     ORDER BY s.name ASC'
);
$suppliersStmt->bind_param('i', $productId);
$suppliersStmt->execute();
$suppliers = $suppliersStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$suppliersStmt->close();

$purchasesStmt = $mysqli->prepare(
    'SELECT pu.id, pu.price, pu.invoice_date, pu.invoice_number,
            s.name AS supplier_name,
            bp.id AS bstock_product_id, bp.title AS bstock_title
     FROM purchase pu
     JOIN supplier s ON s.id = pu.supplier_id
     LEFT JOIN bstock_product bp ON bp.id = pu.bstock_product_id
     WHERE pu.product_id = ?
     ORDER BY pu.invoice_date DESC, pu.id DESC'
);
$purchasesStmt->bind_param('i', $productId);
$purchasesStmt->execute();
$purchases = $purchasesStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$purchasesStmt->close();

// Verkopen van deze aankopen, voor de grafiek (driehoek + lijn naar de aankoop).
$salesStmt = $mysqli->prepare(
    'SELECT sa.purchase_id, sa.price, sa.invoice_date
     FROM sale sa
     JOIN purchase pu ON pu.id = sa.purchase_id
     WHERE pu.product_id = ?
     ORDER BY sa.invoice_date ASC'
);
$salesStmt->bind_param('i', $productId);
$salesStmt->execute();
$chartSales = $salesStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$salesStmt->close();

$aliasStmt = $mysqli->prepare('SELECT id, alias FROM product_alias WHERE product_id = ? ORDER BY alias ASC');
$aliasStmt->bind_param('i', $productId);
$aliasStmt->execute();
$aliases = $aliasStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$aliasStmt->close();

$mysqli->close();

// Aankopen op de gedeelde tijdsas van de grafiek tonen, duidelijk
// onderscheiden van de (per-listing gekleurde) b-stock prijspunten.
$purchasePoints = array_map(fn($p) => [
    'key' => (int) $p['id'],
    't' => strtotime($p['invoice_date']),
    'price' => (float) $p['price'],
    'label' => $p['supplier_name'],
], $purchases);
$salePoints = array_map(fn($sa) => [
    'key' => (int) $sa['purchase_id'],
    't' => strtotime($sa['invoice_date']),
    'price' => (float) $sa['price'],
], $chartSales);
$listingsChart = render_multi_price_chart($priceSeries, $purchasePoints, $salePoints);

// Merknaam zit niet meer in product.name (zie ignore_product.php-historiek) —
// hier expliciet samenvoegen voor titel/heading, elders (bv. de productlijst
// op brand.php) volstaat de kale naam omdat het merk al uit de context blijkt.
$productFullName = trim(($product['brand_name'] ?? '') . ' ' . $product['name']);

?>
<!DOCTYPE html>
<html lang="nl">
<head>
    <meta charset="UTF-8">
    <title><?= htmlspecialchars($productFullName) ?> - Bax B-Stock overzicht</title>
    <style>
        body {
            font-family: Arial, Helvetica, sans-serif;
            margin: 2rem;
            color: #222;
        }
        h1 {
            font-size: 1.3rem;
        }
        table {
            border-collapse: collapse;
            width: 100%;
            margin-top: 0.5rem;
        }
        th, td {
            border: 1px solid #ccc;
            padding: 0.4rem 0.6rem;
            text-align: left;
            font-size: 0.9rem;
        }
        th {
            background: #f2f2f2;
        }
        tr:nth-child(even) {
            background: #fafafa;
        }
        tr:hover {
            background: #eaf2ff !important;
        }
        /* Rij die oplicht als je in de grafiek over het bijhorende punt/lijn hovert. */
        tr.chart-hover {
            background: #fff3b0 !important;
            outline: 2px solid #f1c40f;
            outline-offset: -2px;
        }
        #listings-chart [data-listing] {
            cursor: pointer;
        }
        #listings-chart polyline.chart-hover {
            stroke-width: 4;
        }
        .num {
            text-align: right;
        }
        a {
            color: #0a4d92;
        }
        .meta {
            margin: 0.2rem 0;
        }
    </style>
    <?= render_theme_head() ?>
</head>
<body>
    <?= render_topbar() ?>
    <?= render_vat_toggle() ?>
    <p><a href="index.php">&larr; Terug naar overzicht</a></p>
    <h1><?= htmlspecialchars($productFullName) ?></h1>

    <p class="meta">
        Merk:
        <?php if ($product['brand_id']): ?>
            <a href="brand.php?id=<?= (int) $product['brand_id'] ?>"><?= htmlspecialchars($product['brand_name']) ?></a>
            (gewicht: <?= htmlspecialchars((string) $product['weight']) ?>)
        <?php else: ?>
            -
        <?php endif; ?>
    </p>
    <p class="meta">EAN: <?= $product['ean'] !== null ? htmlspecialchars($product['ean']) : '-' ?></p>
    <p class="meta">Product aangemaakt: <?= htmlspecialchars($product['created']) ?></p>
    <p class="meta">
        Genegeerd: <?= $product['ignored'] ? 'Ja' : 'Nee' ?>
        <?php if (!$product['ignored']): ?>
            <form method="post" action="ignore_product.php" style="display:inline;">
                <input type="hidden" name="id" value="<?= (int) $product['id'] ?>">
                <input type="hidden" name="redirect" value="<?= htmlspecialchars($_SERVER['REQUEST_URI'] ?? 'index.php') ?>">
                <button type="submit" title="Negeren" onclick="return confirm('Dit product negeren?');">&#128683;</button>
            </form>
        <?php endif; ?>
    </p>
    <p class="meta">Laagste prijs (per stuk): <?= euro($minPrice) ?> &nbsp;|&nbsp; Hoogste prijs (per stuk): <?= euro($maxPrice) ?></p>
    <form method="post" action="update_product_deal_price.php" class="meta">
        <input type="hidden" name="id" value="<?= (int) $product['id'] ?>">
        <label>
            Speciale deal onder (per stuk, <?= get_vat_multiplier() > 1.0 ? 'incl.' : 'excl.' ?> btw): &euro;
            <input type="text" name="deal_price" inputmode="decimal" size="8"
                   value="<?= $product['deal_price'] !== null ? number_format((float) $product['deal_price'] * get_vat_multiplier(), 2, ',', '') : '' ?>">
        </label>
        <button type="submit" title="Opslaan">&#128190;</button>
        <small style="color: #666;">Leeg = geen dealprijs.</small>
    </form>
    <p class="meta"><a href="add_purchase.php?product_id=<?= (int) $product['id'] ?>">Aankoop registreren &rarr;</a></p>

    <h2>Leveranciers</h2>
    <?php if (empty($suppliers)): ?>
        <p>Geen leveranciers gevonden voor dit product.</p>
    <?php else: ?>
        <p class="meta">
            <?php foreach ($suppliers as $i => $supplier): ?>
                <?= $i > 0 ? ' - ' : '' ?><a href="<?= htmlspecialchars($supplier['url']) ?>" target="_blank" rel="noopener"><?= htmlspecialchars($supplier['supplier_name']) ?> &#8599;</a>
            <?php endforeach; ?>
        </p>
    <?php endif; ?>

    <h2>B-stock listings (<?= count($listings) ?>)</h2>
    <table>
        <thead>
            <tr>
                <th>Titel</th>
                <th>Merk</th>
                <th>Leverancier</th>
                <th class="num">Gewicht</th>
                <th class="num">Prijs (van)</th>
                <th class="num">Prijs (nu)</th>
                <th class="num">Verschil</th>
                <th class="num">Hoogste prijs</th>
                <th class="num">Laagste prijs</th>
                <th>Korting</th>
                <th>Prijs bijgewerkt</th>
                <th>Product aangemaakt</th>
                <th>Actie</th>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($listings)): ?>
                <tr><td colspan="13">Geen B-stock listings gevonden voor dit product.</td></tr>
            <?php else: foreach ($listings as $row): render_product_row($row); endforeach; endif; ?>
        </tbody>
    </table>

    <h2>Prijsverloop (alle gekoppelde B-stock listings)</h2>
    <div id="listings-chart"><?= $listingsChart ?></div>
    <script>
    // Hover op een punt, lijn of legenda-item in de grafiek laat de bijhorende
    // listing-rij in de tabel oplichten (en de lijn dikker worden).
    (function () {
        var chart = document.getElementById('listings-chart');
        if (!chart) return;
        function setHighlight(id, on) {
            document.querySelectorAll('tr[data-listing-id="' + id + '"]').forEach(function (row) {
                row.classList.toggle('chart-hover', on);
            });
            chart.querySelectorAll('polyline[data-listing="' + id + '"]').forEach(function (line) {
                line.classList.toggle('chart-hover', on);
            });
        }
        chart.querySelectorAll('[data-listing]').forEach(function (el) {
            var id = el.getAttribute('data-listing');
            el.addEventListener('mouseenter', function () { setHighlight(id, true); });
            el.addEventListener('mouseleave', function () { setHighlight(id, false); });
        });
    })();
    </script>

    <h2>Aankopen (<?= count($purchases) ?>)</h2>
    <table>
        <thead>
            <tr>
                <th>Leverancier</th>
                <th>Bstock-listing</th>
                <th class="num">Prijs</th>
                <th>Factuurdatum</th>
                <th>Factuurnummer</th>
                <th>Actie</th>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($purchases)): ?>
                <tr><td colspan="6">Geen aankopen gevonden voor dit product.</td></tr>
            <?php else: foreach ($purchases as $row): ?>
                <tr>
                    <td><?= htmlspecialchars($row['supplier_name']) ?></td>
                    <td>
                        <?php if ($row['bstock_product_id']): ?>
                            <a href="bstock_product.php?id=<?= (int) $row['bstock_product_id'] ?>"><?= htmlspecialchars($row['bstock_title']) ?></a>
                        <?php else: ?>
                            -
                        <?php endif; ?>
                    </td>
                    <td class="num"><?= euro((string) $row['price']) ?></td>
                    <td><?= htmlspecialchars($row['invoice_date']) ?></td>
                    <td><?= htmlspecialchars($row['invoice_number']) ?></td>
                    <td><a href="add_purchase.php?id=<?= (int) $row['id'] ?>" title="Bewerken">&#9999;&#65039;</a></td>
                </tr>
            <?php endforeach; endif; ?>
        </tbody>
    </table>

    <h2>Naam bewerken</h2>
    <form method="post" action="update_product_name.php">
        <input type="hidden" name="id" value="<?= (int) $product['id'] ?>">
        <input type="text" name="name" value="<?= htmlspecialchars($product['name']) ?>" size="100" required>
        <button type="submit" title="Opslaan">&#128190;</button>
    </form>

    <h2>Aliassen</h2>
    <p class="meta">Alternatieve schrijfwijzen van dit product, zonder merknaam (bv. "Concorde Club MK2" voor "Concorde MKII Club"). <code>link_products.js</code> koppelt listings van dit merk die ermee beginnen aan dit product.</p>
    <p class="meta">
        <?php if (empty($aliases)): ?>
            Geen aliassen.
        <?php else: foreach ($aliases as $alias): ?>
            <form method="post" action="delete_product_alias.php" style="display:inline-block; margin-right:0.8rem;">
                <input type="hidden" name="id" value="<?= (int) $alias['id'] ?>">
                <input type="hidden" name="product_id" value="<?= (int) $product['id'] ?>">
                <?= htmlspecialchars($alias['alias']) ?>
                <button type="submit" title="Alias verwijderen" onclick="return confirm('Deze alias verwijderen?');">&times;</button>
            </form>
        <?php endforeach; endif; ?>
    </p>
    <form method="post" action="add_product_alias.php" style="margin:0.5rem 0 1rem 0;">
        <input type="hidden" name="product_id" value="<?= (int) $product['id'] ?>">
        <input type="text" name="alias" placeholder="Nieuwe alias..." required>
        <button type="submit" title="Alias toevoegen">&#10133;</button>
    </form>
</body>
</html>
