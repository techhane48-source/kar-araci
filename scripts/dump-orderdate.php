#!/usr/bin/env php
<?php
declare(strict_types=1);
/**
 * Ham orderDate/lastModifiedDate formatını basar (SALT OKUNUR, hiçbir şeyi değiştirmez).
 * Sunucuda: php scripts/dump-orderdate.php [--user-id=1]
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../includes/verify_trendyol.php';

$usage = "Kullanım: php scripts/dump-orderdate.php [--user-id=1]\n";
if ($argc === 2 && $argv[1] === '--help') {
    echo $usage;
    exit(0);
}
$uid = null;
if ($argc > 1) {
    $uid = $argc === 2 && str_starts_with($argv[1], '--user-id=')
        ? filter_var(substr($argv[1], strlen('--user-id=')), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
        : false;
    if ($uid === false) {
        fwrite(STDERR, $usage);
        exit(1);
    }
}

try {
    $db = verify_open_db(DB_PATH);
    $credentials = verify_saved_credentials($db, DB_PATH, $uid);
} catch (Throwable $e) {
    fwrite(STDERR, "Trendyol bağlantısı yüklenemedi. Mağaza seçimini (--user-id), veritabanını ve şifreleme anahtarını kontrol edin.\n");
    exit(1);
}
$client = new TrendyolClient($credentials['seller'], $credentials['key'], $credentials['secret'], $credentials['stage']);
$uid = $credentials['uid'];
unset($credentials);

$start = date('c', time() - 86400 * 2);
$end = date('c', time());
$res = $client->getOrders('', $start, $end);
if (empty($res['ok'])) { fwrite(STDERR, "getOrders hata: " . ($res['error'] ?? '?') . "\n"); exit(1); }

$orders = $res['orders'] ?? [];
if (!$orders) { echo "Son 2 günde paket yok.\n"; exit(0); }

$storedDate = $db->prepare("SELECT order_date FROM orders WHERE user_id=? AND marketplace='trendyol' AND package_number=?");
foreach (array_slice($orders, 0, 3) as $o) {
    $od = $o['orderDate'] ?? null;
    $lm = $o['lastModifiedDate'] ?? null;
    echo "---- paket ----\n";
    echo "orderNumber        = ", var_export($o['orderNumber'] ?? null, true), "\n";
    echo "packageNumber      = ", var_export($o['packageNumber'] ?? null, true), "\n";
    echo "orderDate          = ", var_export($od, true), "  type=", gettype($od), "\n";
    echo "lastModifiedDate   = ", var_export($lm, true), "  type=", gettype($lm), "\n";
    echo "orderDate is_numeric= ", var_export(is_numeric($od), true), "\n";
    echo "orderDate raw-class= ", $od === null ? 'null' : (is_numeric($od) ? 'numeric' : 'non-numeric-string'), "\n";

    // strtotime karşılaştırması
    if (is_numeric($od)) {
        $num = (int)$od;
        if ($num > 100000000000) $num = intdiv($num, 1000);
        echo "numeric->sec       = ", date('Y-m-d H:i:s', $num), " (epoch $num)\n";
    } elseif (is_string($od)) {
        echo "strtotime(Istanbul)= ", date('Y-m-d H:i:s', (int)strtotime($od)), "\n";
        echo "strtotime(UTC)     = ", (new DateTimeImmutable($od, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Europe/Istanbul'))->format('Y-m-d H:i:s'), " (Istanbul)\n";
    }
    echo "stored order_date  = ";
    $storedDate->execute([$uid, (string)($o['packageNumber'] ?? '')]);
    $epoch = $storedDate->fetchColumn();
    if ($epoch !== false) { echo date('Y-m-d H:i:s', (int)$epoch), " (epoch $epoch)\n"; }
    else { echo "(db'de yok)\n"; }
}
echo "timezone=", date_default_timezone_get(), "\n";
