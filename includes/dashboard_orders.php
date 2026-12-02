<?php
declare(strict_types=1);

require_once __DIR__ . '/cost_history.php';
require_once __DIR__ . '/cargo_estimate.php';
require_once __DIR__ . '/commission_evidence.php';
require_once __DIR__ . '/return_inventory.php';

function dashboard_orders(PDO $db, int $userId, string $marketplace, int $fromTs): array
{
    $query = $db->prepare('SELECT * FROM orders WHERE user_id = ? AND marketplace = ? AND order_date >= ? ORDER BY order_date DESC');
    $query->execute([$userId, $marketplace, $fromTs]);
    $orders = cost_history_overlay($db, $userId, $query->fetchAll());
    $orders = cargo_profit_overlay($db, $userId, $orders);
    $orders = commission_profit_overlay($db, $userId, $orders);
    return closed_package_loss_overlay($db, $userId, $orders);
}

function dashboard_counts_order_as_sale(array $order): bool
{
    return !isset($order['closed_loss']) && order_is_active_sale($order);
}
