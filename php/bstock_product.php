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
    'SELECT p.id, p.title, p.quantity, p.url, p.created AS product_created, p.product_id, p.ignored,
            b.id AS brand_id, b.name AS brand_name, b.weight,
            sup.id AS supplier_id, sup.name AS supplier_name
     FROM bstock_product p
     LEFT JOIN brand b ON b.id = p.brand_id
     LEFT JOIN supplier sup ON sup.id = p.supplier_id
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

$historyStmt = $mysqli->prepare(
    'SELECT priceOriginal, priceNow, discount_label, created
     FROM bstock_product_price
     WHERE bstock_product_id = ?
     ORDER BY created ASC, id ASC'
);
$historyStmt->bind_param('i', $productId);
$historyStmt->execute();
$history = $historyStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$historyStmt->close();

// Aankopen die aan deze specifieke listing gekoppeld zijn, in de grafiek
// tonen als duidelijk onderscheiden markering t.o.v. de prijspunten.
$chartPurchasesStmt = $mysqli->prepare(
    'SELECT pu.id, pu.price, pu.invoice_date, s.name AS supplier_name
     FROM purchase pu
     JOIN supplier s ON s.id = pu.supplier_id
     WHERE pu.bstock_product_id = ?
     ORDER BY pu.invoice_date ASC'
);
$chartPurchasesStmt->bind_param('i', $productId);
$chartPurchasesStmt->execute();
$chartPurchases = array_map(
    fn($p) => ['key' => (int) $p['id'], 'price' => $p['price'], 'invoice_date' => $p['invoice_date'], 'label' => $p['supplier_name']],
    $chartPurchasesStmt->get_result()->fetch_all(MYSQLI_ASSOC)
);
$chartPurchasesStmt->close();

// Verkopen van die aankopen: groene driehoek + lijn naar de aankoop.
$chartSalesStmt = $mysqli->prepare(
    'SELECT sa.purchase_id, sa.price, sa.invoice_date
     FROM sale sa
     JOIN purchase pu ON pu.id = sa.purchase_id
     WHERE pu.bstock_product_id = ?
     ORDER BY sa.invoice_date ASC'
);
$chartSalesStmt->bind_param('i', $productId);
$chartSalesStmt->execute();
$chartSales = array_map(
    fn($sa) => ['key' => (int) $sa['purchase_id'], 'price' => $sa['price'], 'invoice_date' => $sa['invoice_date']],
    $chartSalesStmt->get_result()->fetch_all(MYSQLI_ASSOC)
);
$chartSalesStmt->close();

$mysqli->close();

$chart = render_price_chart($history, $chartPurchases, $chartSales);
$historyDesc = array_reverse($history);
$quantity = max(1, (int) $product['quantity']);

?>
<!DOCTYPE html>
<html lang="nl">
<head>
    <meta charset="UTF-8">
    <title><?= htmlspecialchars($product['title']) ?> - Bax B-Stock overzicht</title>
    <style>
        body {
            font-family: Arial, Helvetica, sans-serif;
            margin: 2rem;
            color: #222;
        }
        h1 {
            font-size: 1.3rem;
        }
        h2 {
            font-size: 1.1rem;
            margin-top: 2.5rem;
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
    <h1><?= htmlspecialchars($product['title']) ?></h1>

    <p class="meta">
        Aantal: <?= $quantity ?> stuk<?= $quantity > 1 ? 's (set/pakket)' : '' ?>
    </p>
    <p class="meta">
        Merk:
        <?php if ($product['brand_id']): ?>
            <a href="brand.php?id=<?= (int) $product['brand_id'] ?>"><?= htmlspecialchars($product['brand_name']) ?></a>
            (gewicht: <?= htmlspecialchars((string) $product['weight']) ?>)
        <?php else: ?>
            -
        <?php endif; ?>
    </p>
    <p class="meta">
        Leverancier:
        <?php if ($product['supplier_id']): ?>
            <a href="supplier.php?id=<?= (int) $product['supplier_id'] ?>"><?= htmlspecialchars($product['supplier_name']) ?></a>
        <?php else: ?>
            -
        <?php endif; ?>
    </p>
    <p class="meta">Product aangemaakt: <?= htmlspecialchars($product['product_created']) ?></p>
    <?php $urlHost = preg_replace('/^www\./', '', (string) parse_url($product['url'], PHP_URL_HOST)); ?>
    <p class="meta"><a href="<?= htmlspecialchars($product['url']) ?>" target="_blank" rel="noopener">Bekijk op <?= htmlspecialchars($urlHost) ?> &#8599;</a></p>
    <?php if ($product['product_id']): ?>
        <p class="meta"><a href="product.php?id=<?= (int) $product['product_id'] ?>">Bekijk productoverzicht &rarr;</a></p>
    <?php endif; ?>
    <p class="meta"><a href="add_purchase.php?bstock_product_id=<?= (int) $product['id'] ?>">Aankoop registreren &rarr;</a></p>
    <p class="meta">
        Genegeerd: <?= $product['ignored'] ? 'Ja' : 'Nee' ?>
        <?php if (!$product['ignored']): ?>
            <form method="post" action="ignore_bstock_product.php" style="display:inline;">
                <input type="hidden" name="id" value="<?= (int) $product['id'] ?>">
                <input type="hidden" name="redirect" value="<?= htmlspecialchars($_SERVER['REQUEST_URI'] ?? 'index.php') ?>">
                <button type="submit" title="Negeren" onclick="return confirm('Dit product negeren?');">&#128683;</button>
            </form>
        <?php endif; ?>
    </p>

    <h2>Prijshistoriek</h2>
    <?= $chart ?>

    <table>
        <thead>
            <tr>
                <th>Datum</th>
                <th class="num">Prijs (van)</th>
                <th class="num">Prijs (nu)</th>
                <?php if ($quantity > 1): ?>
                    <th class="num">Prijs per stuk</th>
                <?php endif; ?>
                <th class="num">Verschil</th>
                <th>Korting</th>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($historyDesc)): ?>
                <tr><td colspan="<?= $quantity > 1 ? 6 : 5 ?>">Geen prijshistoriek gevonden.</td></tr>
            <?php else: foreach ($historyDesc as $row): ?>
                <tr>
                    <td><?= htmlspecialchars($row['created']) ?></td>
                    <td class="num"><?= euro($row['priceOriginal']) ?></td>
                    <td class="num"><?= euro($row['priceNow']) ?></td>
                    <?php if ($quantity > 1): ?>
                        <td class="num"><?= euro((string) ((float) $row['priceNow'] / $quantity)) ?></td>
                    <?php endif; ?>
                    <td class="num"><?= euro((string) ($row['priceOriginal'] - $row['priceNow'])) ?></td>
                    <td><?= htmlspecialchars($row['discount_label'] ?? '') ?></td>
                </tr>
            <?php endforeach; endif; ?>
        </tbody>
    </table>
</body>
</html>
