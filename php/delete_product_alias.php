<?php

declare(strict_types=1);

require __DIR__ . '/helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    die('Methode niet toegestaan.');
}

$aliasId = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
$productId = filter_input(INPUT_POST, 'product_id', FILTER_VALIDATE_INT);

if (!$aliasId || !$productId) {
    http_response_code(400);
    die('Ongeldig alias- of product-id.');
}

$mysqli = get_db_connection();

$stmt = $mysqli->prepare('DELETE FROM product_alias WHERE id = ? AND product_id = ?');
$stmt->bind_param('ii', $aliasId, $productId);
$stmt->execute();
$stmt->close();
$mysqli->close();

header('Location: product.php?id=' . $productId);
exit;
