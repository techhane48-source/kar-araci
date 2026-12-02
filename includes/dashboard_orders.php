<?php
declare(strict_types=1);

require_once __DIR__ . '/cost_history.php';
require_once __DIR__ . '/cargo_estimate.php';
require_once __DIR__ . '/commission_evidence.php';
require_once __DIR__ . '/return_inventory.php';

function report_order_rows(PDO $db, int $userId, string $marketplace, int $fromTs, int $untilTs): array
{
    // Trendyol orderDate is supplied as a GMT+3 timestamp and stored verbatim in seconds.
    $offset = $marketplace === 'trendyol' ? 3 * 3600 : 0;
    $query = $db->prepare('SELECT * FROM orders WHERE user_id = ? AND marketplace = ? AND order_date >= ? AND order_date < ? ORDER BY order_date DESC, id DESC');
    $query->execute([$userId, $marketplace, $fromTs + $offset, $untilTs + $offset]);
    $orders = $query->fetchAll();
    foreach ($orders as &$order) {
        $order['order_date'] = (int)$order['order_date'] - $offset;
    }
    unset($order);
    return $orders;
}

function dashboard_orders(PDO $db, int $userId, string $marketplace, int $fromTs): array
{
    $orders = cost_history_overlay($db, $userId, report_order_rows($db, $userId, $marketplace, $fromTs, strtotime('tomorrow')));
    $orders = cargo_profit_overlay($db, $userId, $orders);
    $orders = commission_profit_overlay($db, $userId, $orders);
    return closed_package_loss_overlay($db, $userId, $orders);
}

function dashboard_counts_order_as_sale(array $order): bool
{
    return !isset($order['closed_loss']) && order_is_active_sale($order);
}

function partial_sales_summary(array $orders): array
{
    $summary = ['adjusted_count' => 0, 'adjustment' => 0.0, 'pending_count' => 0, 'pending_amount' => 0.0];
    foreach ($orders as $order) {
        if (!dashboard_counts_order_as_sale($order)) continue;
        if (!empty($order['partial_sale_unverified'])) {
            $summary['pending_count']++;
            $summary['pending_amount'] += (float)$order['total_price'];
        } elseif (isset($order['original_total_price'])) {
            $summary['adjusted_count']++;
            $summary['adjustment'] += max(0.0, (float)$order['original_total_price'] - (float)$order['total_price']);
        }
    }
    return $summary;
}
