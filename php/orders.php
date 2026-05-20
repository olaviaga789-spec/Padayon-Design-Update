<?php
// Suppress PHP notices/warnings that would corrupt JSON output
error_reporting(0);
ini_set("display_errors", 0);

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit; }

require_once 'db.php';

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

switch ($method) {
    case 'POST': if ($action === 'create') createOrder(); break;
    case 'GET':
        if ($action === 'list') listOrders();
        elseif ($action === 'get') getOrder();
        break;
    case 'PUT': if ($action === 'status') updateStatus(); break;
    default: jsonResponse(['error' => 'Invalid request'], 400);
}

function createOrder() {
    $data = json_decode(file_get_contents('php://input'), true);
    if (empty($data['items'])) { jsonResponse(['error' => 'No items in order'], 400); }

    $conn = getDB();
    $customer_name = $conn->real_escape_string($data['customer_name'] ?? 'Guest');
    $table_number  = $conn->real_escape_string($data['table_number']  ?? '');
    $order_type    = $conn->real_escape_string($data['order_type']    ?? 'dine-in');
    $notes         = $conn->real_escape_string($data['notes']         ?? '');

    $subtotal = 0;
    foreach ($data['items'] as $item) $subtotal += $item['price'] * $item['qty'];
    $tax   = round($subtotal * 0.12, 2);
    $total = $subtotal + $tax;

    $stmt = $conn->prepare("INSERT INTO orders (customer_name, table_number, order_type, subtotal, tax, total, notes) VALUES (?, ?, ?, ?, ?, ?, ?)");
    $stmt->bind_param('sssddds', $customer_name, $table_number, $order_type, $subtotal, $tax, $total, $notes);
    $stmt->execute();
    $order_id = $conn->insert_id;
    $stmt->close();

    $item_stmt = $conn->prepare("INSERT INTO order_items (order_id, menu_item_id, item_name, qty, unit_price, subtotal) VALUES (?, ?, ?, ?, ?, ?)");
    foreach ($data['items'] as $item) {
        $item_subtotal = $item['price'] * $item['qty'];
        $item_stmt->bind_param('iisidd', $order_id, $item['id'], $item['name'], $item['qty'], $item['price'], $item_subtotal);
        $item_stmt->execute();
    }
    $item_stmt->close();
    $conn->close();

    jsonResponse(['success' => true, 'order_id' => $order_id, 'subtotal' => $subtotal, 'tax' => $tax, 'total' => $total]);
}

function listOrders() {
    $conn = getDB();
    $status = $_GET['status'] ?? null;
    if ($status) {
        $stmt = $conn->prepare("SELECT o.*, COUNT(oi.id) as item_count FROM orders o LEFT JOIN order_items oi ON o.id = oi.order_id WHERE o.status = ? GROUP BY o.id ORDER BY o.created_at DESC LIMIT 100");
        $stmt->bind_param('s', $status);
    } else {
        $stmt = $conn->prepare("SELECT o.*, COUNT(oi.id) as item_count FROM orders o LEFT JOIN order_items oi ON o.id = oi.order_id GROUP BY o.id ORDER BY o.created_at DESC LIMIT 100");
    }
    $stmt->execute();
    $result = $stmt->get_result();
    $rows = [];
    while ($row = $result->fetch_assoc()) $rows[] = $row;
    $stmt->close();
    $conn->close();
    jsonResponse($rows);
}

function getOrder() {
    $id = intval($_GET['id'] ?? 0);
    if (!$id) jsonResponse(['error' => 'Invalid order ID'], 400);

    $conn = getDB();
    $stmt = $conn->prepare("SELECT * FROM orders WHERE id = ?");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$order) jsonResponse(['error' => 'Order not found'], 404);

    $stmt2 = $conn->prepare("SELECT * FROM order_items WHERE order_id = ?");
    $stmt2->bind_param('i', $id);
    $stmt2->execute();
    $items = [];
    $result = $stmt2->get_result();
    while ($row = $result->fetch_assoc()) $items[] = $row;
    $stmt2->close();
    $conn->close();

    $order['items'] = $items;
    jsonResponse($order);
}

function updateStatus() {
    $data   = json_decode(file_get_contents('php://input'), true);
    $id     = intval($data['id']     ?? 0);
    $status = $data['status'] ?? '';
    $allowed = ['pending','preparing','ready','completed','cancelled'];
    if (!$id || !in_array($status, $allowed)) jsonResponse(['error' => 'Invalid data'], 400);

    $conn = getDB();
    $stmt = $conn->prepare("UPDATE orders SET status = ? WHERE id = ?");
    $stmt->bind_param('si', $status, $id);
    $stmt->execute();
    $stmt->close();
    $conn->close();
    jsonResponse(['success' => true]);
}
?>
