#!/usr/bin/env php
<?php
declare(strict_types=1);
/**
 * Ham orderDate/lastModifiedDate formatını basar (SALT OKUNUR, hiçbir şeyi değiştirmez).
 * Sunucuda: php scripts/dump-orderdate.php
 */
require_once __DIR__ . '/../includes/functions.php';

$db = db();
$integration = null;
try {
    $integration = $db->query("SELECT * FROM integrations WHERE marketplace='trendyol' ORDER BY user_id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $e) { /* */ }

if (!$integration) { fwrite(STDERR, "Trendyol entegrasyonu yok\n"); exit(1); }

$client = integration_client($integration);
if (!method_exists($client, 'getOrders')) { fwrite(STDERR, "getOrders yok\n"); exit(1); }

$start = date('c', time() - 86400 * 2);
$end = date('c', time());
$res = $client->getOrders('', $start, $end);
if (empty($res['ok'])) { fwrite(STDERR, "getOrders hata: " . ($res['error'] ?? '?') . "\n"); exit(1); }

$orders = $res['orders'] ?? [];
if (!$orders) { echo "Son 2 günde paket yok.\n"; exit(0); }

$n = 0;
foreach ($orders as $o) {
    if ($n >= 3) break;
    $n++;
    // Ham alanlar — orderDate zaten trendyol.php'de 'totalPrice' ile normalize edildi; orderDate HAM geçiyor
    $od = $o['orderDate'] ?? null;
    $lm = $o['lastModifiedDate'] ?? null;
    echo "---- paket ----\n";
    echo "orderNumber        = ", var_export($o['orderNumber'] ?? null, true), "\n";
    echo "packageNumber      = ", var_export($o['packageNumber'] ?? null, true), "\n";
    echo "orderDate          = ", var_export($od, true), "  type=", gettype($od), "\n";
    echo "lastModifiedDate   = ", var_export($lm, true), "  type=", gettype($lm), "\n";
    echo "orderDate is_numeric= ", var_export(is_numeric($od), true), "\n";
    // Ham kaynakta da bak: trendyol.php normalize ettikten sonra orderDate ne?
    echo "orderDate raw-class= ", $od === null ? 'null' : (is_numeric($od) ? 'numeric' : 'non-numeric-string'), "\n";

    // strtotime karşılaştırması
    date_default_timezone_set('Europe/Istanbul');
    if (is_numeric($od)) {
        $num = (int)$od;
        if ($num > 100000000000) $num = intdiv($num, 1000);
        echo "numeric->sec       = ", date('Y-m-d H:i:s', $num), " (epoch $num)\n";
    } elseif (is_string($od)) {
        echo "strtotime(Istanbul)= ", date('Y-m-d H:i:s', (int)strtotime($od)), "\n";
        echo "strtotime(UTC)     = ", (new DateTimeImmutable($od, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Europe/Istanbul'))->format('Y-m-d H:i:s'), " (Istanbul)\n";
    }
    echo "stored order_date  = ";
    $q = $db->prepare("SELECT order_date FROM orders WHERE package_number=? LIMIT 1");
    $q->execute([(string)($o['packageNumber'] ?? '')]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    if ($row) { echo date('Y-m-d H:i:s', (int)$row['order_date']), " (epoch {$row['order_date']})\n"; }
    else { echo "(db'de yok)\n"; }
}
echo "timezone=", date_default_timezone_get(), "\n";
