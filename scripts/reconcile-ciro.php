#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../includes/verify_trendyol.php';
require_once __DIR__ . '/../includes/dashboard_orders.php';

function ciro_money(float $amount): string
{
    return number_format($amount, 2, ',', '.');
}

function ciro_for(PDO $db, int $uid, int $fromTs): array
{
    $orders = dashboard_orders($db, $uid, 'trendyol', $fromTs);
    $activeTotal = 0.0;
    $activeCount = 0;
    $excludedTotal = 0.0;
    $excludedCount = 0;
    $byStatus = [];

    foreach ($orders as $order) {
        $countsAsSale = dashboard_counts_order_as_sale($order);
        $amount = order_is_domestic_try($order) ? (float)$order['total_price'] : 0.0;
        $status = (string)$order['status'];
        $key = ($status === '' ? '(boş)' : $status) . ($countsAsSale ? ' · dahil' : ' · hariç');
        $byStatus[$key]['count'] = ($byStatus[$key]['count'] ?? 0) + 1;
        $byStatus[$key]['sum'] = ($byStatus[$key]['sum'] ?? 0.0) + $amount;
        if ($countsAsSale) {
            $activeTotal += $amount;
            $activeCount++;
        } else {
            $excludedTotal += $amount;
            $excludedCount++;
        }
    }

    return [
        'total_rows' => count($orders),
        'active_count' => $activeCount,
        'active_total' => $activeTotal,
        'excluded_count' => $excludedCount,
        'excluded_total' => $excludedTotal,
        'by_status' => $byStatus,
    ];
}

function ciro_print_summary(string $label, array $report): void
{
    echo "$label: ciro=", ciro_money($report['active_total']),
        " TL · aktif paket={$report['active_count']}/{$report['total_rows']}",
        ' · dışarıda=', ciro_money($report['excluded_total']),
        " TL ({$report['excluded_count']} paket)\n";
}

$args = array_slice($argv, 1);
$usage = "Kullanım: php scripts/reconcile-ciro.php [1-89 gün] [--sync|--no-sync]\n"
    . "Varsayılan: son 30 günün salt okunur raporu. --sync yerel veritabanını günceller.\n";
if (in_array('--help', $args, true)) {
    echo $usage;
    exit(0);
}

$sync = in_array('--sync', $args, true);
$days = null;
foreach ($args as $arg) {
    if ($arg === '--sync' || $arg === '--no-sync') continue;
    if ($days !== null || !ctype_digit($arg) || (int)$arg < 1 || (int)$arg > 89) {
        fwrite(STDERR, $usage);
        exit(1);
    }
    $days = (int)$arg;
}
if ($sync && in_array('--no-sync', $args, true)) {
    fwrite(STDERR, $usage);
    exit(1);
}
$days ??= 30;
$fromTs = strtotime('today') - ($days - 1) * 86400;

try {
    $db = verify_open_db(DB_PATH);
    $uids = $db->query("SELECT DISTINCT user_id FROM integrations WHERE marketplace='trendyol' ORDER BY user_id")->fetchAll(PDO::FETCH_COLUMN);
    if (!$uids) {
        echo "Trendyol bağlı kullanıcı bulunamadı.\n";
        exit(0);
    }
    if ($sync) {
        require_once __DIR__ . '/../includes/functions.php';
    }

    echo "=== Ciro mutabakatı · son $days gün · başlangıç ", date('Y-m-d H:i', $fromTs), " ===\n";
    $syncFailed = false;
    foreach ($uids as $uid) {
        $uid = (int)$uid;
        echo "\n----- kullanıcı #$uid -----\n";
        $report = ciro_for($db, $uid, $fromTs);

        if ($sync) {
            ciro_print_summary('ÖNCE', $report);
            try {
                $result = sync_orders($uid, 'trendyol', $days);
                if ($result['ok']) {
                    echo "SENKRON: işlenen paket={$result['count']}\n";
                } else {
                    $syncFailed = true;
                    fwrite(STDERR, 'SENKRON HATASI: ' . ($result['error'] ?? 'Sipariş senkronu tamamlanamadı.') . "\n");
                }
            } catch (Throwable $e) {
                $syncFailed = true;
                fwrite(STDERR, "SENKRON HATASI: Sipariş senkronu tamamlanamadı.\n");
            }

            $beforeTotal = $report['active_total'];
            $report = ciro_for($db, $uid, $fromTs);
            ciro_print_summary('SONRA', $report);
            if (abs($report['active_total'] - $beforeTotal) > 0.005) {
                echo 'FARK: ', ciro_money($report['active_total'] - $beforeTotal), " TL\n";
            }
        } else {
            ciro_print_summary('RAPOR', $report);
        }

        echo "DURUM BAZINDA (tutarlar yurtiçi TL kapsamındadır):\n";
        uasort($report['by_status'], static fn(array $a, array $b): int => $b['sum'] <=> $a['sum']);
        foreach ($report['by_status'] as $status => $group) {
            printf("  %-32s %4d paket  %14s TL\n", $status, $group['count'], ciro_money($group['sum']));
        }
    }

    echo "\nKarşılaştırma için Trendyol panelinde aynı mağazayı, tarih aralığını ve satış kapsamını seçin.\n";
    exit($syncFailed ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, "Ciro raporu alınamadı. Mevcut veritabanını ve şema sürümünü kontrol edin.\n");
    exit(1);
}
