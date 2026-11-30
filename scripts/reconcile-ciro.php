#!/usr/bin/env php
<?php
declare(strict_types=1);
/**
 * Ciro mutabakat teşhisi (SALT OKUNUR + isteğe bağlı senkron).
 *
 * Kullanım (sunucuda, web kökünün üst dizininden):
 *   php scripts/reconcile-ciro.php            # önce senkron, sonra rapor
 *   php scripts/reconcile-ciro.php --no-sync  # senkron yapma, sadece rapor
 *   php scripts/reconcile-ciro.php 30         # dönem gün sayısı (varsayılan 30)
 *
 * Hiçbir şeyi değiştirmez. Ciro = order_is_active_sale() + packageTotalPrice toplamı
 * (iptal/iade/unsupplied/undelivered/unpacked + yurt dışı + yabancı para HARİÇ).
 */

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/profit.php';

$argv0 = $_SERVER['argv'] ?? [];
$noSync = in_array('--no-sync', $argv0, true);
$days = 30;
foreach ($argv0 as $a) {
    if (ctype_digit((string)$a) && (int)$a >= 1 && (int)$a <= 89) { $days = (int)$a; break; }
}

$db = db();
$fromTs = strtotime('today') - ($days - 1) * 86400;

function money(float $v): string { return number_format($v, 2, ',', '.'); }

function ciro_for(PDO $db, int $uid, int $fromTs): array
{
    $q = $db->prepare("SELECT status,total_price,order_date,currency_code,country_code,marketplace FROM orders WHERE user_id=? AND marketplace='trendyol' AND order_date>=? ORDER BY order_date");
    $q->execute([$uid, $fromTs]);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);

    $active = 0.0; $count = 0; $byStatus = []; $excludedTotal = 0.0; $excludedCount = 0;
    foreach ($rows as $o) {
        $sale = (float)($o['total_price'] ?? 0);
        $status = (string)($o['status'] ?? '');
        $key = $status === '' ? '(boş)' : $status;
        $byStatus[$key]['count'] = ($byStatus[$key]['count'] ?? 0) + 1;
        $byStatus[$key]['sum'] = ($byStatus[$key]['sum'] ?? 0.0) + $sale;
        if (order_is_active_sale($o)) { $active += $sale; $count++; }
        else { $excludedTotal += $sale; $excludedCount++; }
    }
    return [
        'total_rows' => count($rows),
        'active_count' => $count,
        'active_total' => $active,
        'excluded_count' => $excludedCount,
        'excluded_total' => $excludedTotal,
        'by_status' => $byStatus,
    ];
}

echo "=== Ciro mutabakatı · son $days gün · from=", date('Y-m-d H:i', $fromTs), " ===\n";

// Trendyol bağlı kullanıcılar
try {
    $uids = $db->query("SELECT DISTINCT user_id FROM integrations WHERE marketplace='trendyol' ORDER BY user_id")->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $e) { $uids = []; }

if (!$uids) { echo "Trendyol bağlı kullanıcı bulunamadı.\n"; exit(0); }

foreach ($uids as $uid) {
    $uid = (int)$uid;
    echo "\n----- kullanıcı #$uid -----\n";

    $before = ciro_for($db, $uid, $fromTs);
    echo "ÖNCE  : ciro=", money($before['active_total']), " TL · aktif paket={$before['active_count']}/{$before['total_rows']} · dışarıda=", money($before['excluded_total']), " TL ({$before['excluded_count']})\n";

    if (!$noSync && function_exists('sync_orders')) {
        try {
            $r = sync_orders($uid, 'trendyol', $days);
            echo "SENKRON: ok=", (empty($r['ok']) ? 'hayır' : 'evet'),
                 " inserted=", (int)($r['inserted'] ?? 0),
                 " updated=", (int)($r['updated'] ?? 0),
                 " skipped=", (int)($r['skipped'] ?? 0),
                 " total=", (int)($r['total'] ?? 0);
            if (!empty($r['error'])) echo " error=" . $r['error'];
            echo "\n";
        } catch (Throwable $e) { echo "SENKRON HATA: ", $e->getMessage(), "\n"; }
    }

    $after = ciro_for($db, $uid, $fromTs);
    echo "SONRA : ciro=", money($after['active_total']), " TL · aktif paket={$after['active_count']}/{$after['total_rows']} · dışarıda=", money($after['excluded_total']), " TL ({$after['excluded_count']})\n";
    if (abs($before['active_total'] - $after['active_total']) > 0.005) {
        echo "FARK  : ", money($after['active_total'] - $before['active_total']), " TL (senkron sonrası)\n";
    }

    echo "DURUM BAZINDA:\n";
    uasort($after['by_status'], static fn($a, $b) => $b['sum'] <=> $a['sum']);
    foreach ($after['by_status'] as $st => $v) {
        printf("  %-22s %4d paket  %14s TL\n", $st, $v['count'], money((float)$v['sum']));
    }
}

echo "\n=== bitti. Ciro karşılaştırmak için Trendyol panelinde AYNI gün aralığı + aynı mağaza + satış (iade/iptal düşülmüş) seç. ===\n";
