<?php

declare(strict_types=1);

require __DIR__ . '/helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    die('Methode niet toegestaan.');
}

$productId = filter_input(INPUT_POST, 'product_id', FILTER_VALIDATE_INT);
$alias = trim((string) ($_POST['alias'] ?? ''));

if (!$productId || $alias === '') {
    http_response_code(400);
    die('Ongeldig product-id of lege alias.');
}

$mysqli = get_db_connection();

try {
    $stmt = $mysqli->prepare('INSERT INTO product_alias (alias, product_id) VALUES (?, ?)');
    $stmt->bind_param('si', $alias, $productId);
    $stmt->execute();
    $stmt->close();
} catch (mysqli_sql_exception $e) {
    http_response_code(409);
    die('Kon alias niet toevoegen: dit product heeft deze alias al.');
}

$mysqli->close();

header('Location: product.php?id=' . $productId);
exit;
