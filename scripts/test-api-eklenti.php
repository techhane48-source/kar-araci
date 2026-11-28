<?php
declare(strict_types=1);
// Chrome eklentisi anahtarları: yalnız özet saklanır, doğrulama, silme, kullanıcı ayrımı
$dir = sys_get_temp_dir() . '/kar-eklenti-' . bin2hex(random_bytes(6)); mkdir($dir, 0700);
define('DB_PATH', $dir . '/app.sqlite');
register_shutdown_function(static function () use ($dir) { foreach (glob($dir . '/*') as $f) unlink($f); rmdir($dir); });
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/api_tokens.php';
$db = db(); $fail = 0;
$t = function (bool $c, string $m) use (&$fail) { echo ($c ? 'PASS ' : 'FAIL ') . $m . "\n"; if (!$c) $fail++; };
$db->prepare("INSERT INTO users(email,password_hash) VALUES(?,?)")->execute(['a@example.invalid', 'x']); $a = (int)$db->lastInsertId();
$db->prepare("INSERT INTO users(email,password_hash) VALUES(?,?)")->execute(['b@example.invalid', 'x']); $b = (int)$db->lastInsertId();
$tok = api_token_create($a);
$t(str_starts_with($tok, 'kf_') && strlen($tok) === 51, 'anahtar biçimi');
$t((int)$db->query("SELECT COUNT(*) FROM api_tokens WHERE token_hash = " . $db->quote($tok))->fetchColumn() === 0, 'anahtarın kendisi saklanmıyor');
$t((int)(api_token_user($tok)['id'] ?? 0) === $a, 'anahtar doğru kullanıcıya çözülüyor');
$t(api_token_user('kf_' . str_repeat('0', 48)) === null && api_token_user('rastgele') === null, 'geçersiz anahtar reddediliyor');
$id = (int)api_tokens_list($a)[0]['id'];
api_token_delete($b, $id);
$t(api_token_user($tok) !== null, 'başka kullanıcı silemiyor');
api_token_delete($a, $id);
$t(api_token_user($tok) === null && api_tokens_list($a) === [], 'silinen anahtar çalışmıyor');
// Eklentinin gösterdiği kâr, katalogdaki ürün hesabıyla aynı (Melontik referans siparişi)
$p = ['cost' => 1204, 'price' => 2585.54, 'rate' => 11.349, 'cargo' => 128.64, 'kdv' => 10, 'service_fee' => 13.19, 'marketplace' => 'trendyol'];
$r = product_profit($p, 2585.54, 11.349);
$t(abs($r['profit'] - 869.72) < 0.05, 'referans sipariş 869,72 (' . round($r['profit'], 2) . ')');
exit($fail ? 1 : 0);
