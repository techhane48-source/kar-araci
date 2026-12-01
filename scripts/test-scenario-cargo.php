<?php
declare(strict_types=1);
// Fiyat senaryolarında kargo: ürün kartında kargo yoksa desi + fiyata göre tarife (barem dahil); 0 sayılmaz
$dir = sys_get_temp_dir() . '/kar-sc-' . bin2hex(random_bytes(6)); mkdir($dir, 0700);
define('DB_PATH', $dir . '/app.sqlite');
register_shutdown_function(static function () use ($dir) { foreach (glob($dir . '/*') as $f) unlink($f); rmdir($dir); });
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/scenario_cargo.php';
$db = db(); $fail = 0;
$t = function (bool $c, string $m) use (&$fail) { echo ($c ? 'PASS ' : 'FAIL ') . $m . "\n"; if (!$c) $fail++; };
$db->prepare("INSERT INTO users(email,password_hash) VALUES(?,?)")->execute(['s@example.invalid', 'x']); $uid = (int)$db->lastInsertId();
$base = ['user_id' => $uid, 'marketplace' => 'trendyol', 'barcode' => 'b8', 'cost' => 360, 'price' => 849.9, 'rate' => 21, 'cargo' => 0, 'kdv' => 10, 'service_fee' => 13.19];
// Geçmiş faturadaki desi kullanılır
$db->prepare("INSERT INTO orders (user_id, marketplace, order_number, package_number, status, order_date, total_price, lines) VALUES (?,?,?,?,?,?,?,?)")
   ->execute([$uid, 'trendyol', 'S1', 'P1', 'Delivered', time() - 86400, 799.05, json_encode([['barcode' => 'b9', 'quantity' => 1, 'price' => 799.05]])]);
$db->prepare("INSERT INTO trendyol_cargo_items (user_id, invoice_serial, row_number, parcel_id, order_number, shipment_type, amount, desi) VALUES (?,?,?,?,?,?,?,?)")
   ->execute([$uid, 'F1', 1, 'X1', 'S1', 'Gönderi Kargo Bedeli', 100, 4]);
$insertOrder = $db->prepare("INSERT INTO orders (user_id, marketplace, order_number, package_number, status, order_date, total_price, lines) VALUES (?,?,?,?,?,?,?,?)");
foreach (['b10', 'b11'] as $barcode) {
    $insertOrder->execute([$uid, 'trendyol', 'S2', $barcode, 'Delivered', time(), 799.05, json_encode([['barcode' => $barcode, 'quantity' => 1]])]);
}
$db->prepare("INSERT INTO trendyol_cargo_items (user_id, invoice_serial, row_number, parcel_id, order_number, shipment_type, amount, desi) VALUES (?,?,?,?,?,?,?,?)")
   ->execute([$uid, 'F2', 1, 'X2', 'S2', 'Gönderi Kargo Bedeli', 100, 4]);
$p = $base + ['expected_desi' => 3];
$c = scenario_cargo($p, 799.05);
$t($c !== null && abs($c['amount'] - 120.24) < 0.01 && str_contains($c['source'], 'desi tarifesi'), '350 TL üstü, 3 desi: TEX desi tarifesi 120,24 (' . json_encode($c, JSON_UNESCAPED_UNICODE) . ')');
$c = scenario_cargo($base + ['expected_desi' => 1], 299.9);
$t($c !== null && abs($c['amount'] - 94.49) < 0.01 && str_contains($c['source'], 'barem'), '200–350 TL arası: barem 94,49');
$c = scenario_cargo($base + ['expected_desi' => 1], 149.9);
$t($c !== null && abs($c['amount'] - 88.0) < 0.01, '200 TL altı: barem 88,00');
$t(scenario_cargo($base, 799.05) === null, 'desi bilinmiyorsa tahmin yok');
$t(scenario_cargo(['barcode' => 'b10'] + $base, 799.05) === null, 'çok paketli sipariş faturası barkoda atanmaz');
$catalog = scenario_cargo(['trendyol_catalog_desi' => 3] + $base, 799.05);
$t($catalog !== null && $catalog['desi'] === 3.0 && str_contains($catalog['source'], 'Trendyol katalog desisi'), 'Trendyol katalog desisi kaynak olarak gösterilir');
$t(scenario_cargo(['cargo' => 55] + $base, 799.05)['amount'] === 55.0, 'ürün kartındaki kargo öncelikli');
$c = scenario_cargo(['barcode' => 'b9'] + $base, 799.05);
$t($c !== null && abs($c['amount'] - 128.64) < 0.01 && str_contains($c['source'], 'son fatura'), 'son fatura desisi (4) ile 128,64');
// Kâr hesabı kargoyu içeriyor
$withCargo = product_profit($p, 799.05, 13.1);
$noUser = product_profit(array_diff_key($p, ['user_id' => 1]), 799.05, 13.1);
$t(abs(($noUser['profit'] - $withCargo['profit']) - (120.24 - 120.24 / 6)) < 0.05, 'kâr kargo kadar (KDV etkisiyle) düşüyor: ' . round($withCargo['profit'], 2) . ' / ' . round($noUser['profit'], 2));
$t($withCargo['cargo_source'] !== 'kargo bilinmiyor' && $noUser['cargo_source'] === 'kargo bilinmiyor', 'kargo kaynağı sonuçta belirtiliyor');
$candidate = ['cost' => 335, 'price' => 199.90, 'expected_desi' => 1] + $base;
$target = product_target_price($candidate, 25, 0);
$t($target['ok'] && $target['price'] >= 350 && str_contains($target['cargo_source'], 'desi tarifesi')
    && product_profit($candidate, $target['price'])['profit'] >= 25 - 0.00001
    && product_profit($candidate, $target['price'] - 0.01)['profit'] < 25,
    'hedef fiyat mevcut fiyatın baremini kullanmaz ve en düşük kuruşu bulur');
exit($fail ? 1 : 0);
