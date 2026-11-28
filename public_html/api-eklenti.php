<?php
declare(strict_types=1);
/**
 * Chrome eklentisi API'si. Kimlik: "Authorization: Bearer kf_…" (Hesabım → Chrome eklentisi).
 * Çerez kullanmaz; CORS açık, anahtarsız istek 401.
 *
 * {"action":"ping"}
 * {"action":"profit","items":[{"barcode":"…","current":799.05,"current_rate":13.1,"options":[{"price":723.35,"rate":8.4}]}]}
 *   Kâr, katalogdaki ürün ayarlarıyla product_profit() ile (sitedeki hesapla aynı); rate verilmezse ürünün oranı.
 * {"action":"calc","cost":…,"price":…,"rate":…,"kdv":20,"cargo":…}  kayıtsız hızlı hesap
 */
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/api_tokens.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Authorization, Content-Type');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }

function api_out(array $d, int $code = 200): never { http_response_code($code); echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; }

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') api_out(['ok' => false, 'error' => 'POST bekleniyor'], 405);
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
if (!preg_match('/^Bearer\s+(\S+)$/', $auth, $m)) api_out(['ok' => false, 'error' => 'Erişim anahtarı yok'], 401);
$u = api_token_user($m[1]);
if (!$u) api_out(['ok' => false, 'error' => 'Erişim anahtarı geçersiz. Hesabım → Chrome eklentisi bölümünden yeni anahtar oluşturun.'], 401);
$uid = (int)$u['id'];

$in = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($in)) api_out(['ok' => false, 'error' => 'Geçersiz JSON'], 400);
$action = (string)($in['action'] ?? '');
$num = static fn($v): ?float => (is_numeric($v) && is_finite((float)$v)) ? (float)$v : null;

if ($action === 'ping') api_out(['ok' => true, 'name' => (string)($u['name'] ?: $u['email']), 'pro' => is_pro($u)]);

if ($action === 'calc') {
    $price = max(0.0, $num($in['price'] ?? null) ?? 0.0);
    $kdv = min(100.0, max(0.0, $num($in['kdv'] ?? null) ?? 20.0));
    $stopaj = auto_stopaj($price, $kdv, 1.0);
    $r = calc_profit(max(0.0, $num($in['cost'] ?? null) ?? 0.0), $price, max(0.0, $num($in['cargo'] ?? null) ?? 0.0),
                     min(100.0, max(0.0, $num($in['rate'] ?? null) ?? 0.0)), $kdv, 0.0, trendyol_service_fee(), $stopaj, 0.0,
                     ['sale_vat' => $kdv, 'cost_vat' => $kdv, 'commission_vat' => 20.0, 'cargo_vat' => 20.0, 'extra_vat' => 20.0, 'service_vat' => 20.0]);
    api_out(['ok' => true, 'profit' => round($r['profit'], 2), 'margin' => round($r['margin'], 2), 'commission' => round($r['commission'], 2),
             'net_kdv' => round($r['net_kdv'], 2), 'stopaj' => round($stopaj, 2), 'service_fee' => trendyol_service_fee()]);
}

if ($action === 'profit') {
    if (!is_pro($u)) api_out(['ok' => false, 'error' => 'Panelde kâr gösterimi Pro plan özelliğidir.'], 402);
    $items = array_slice((array)($in['items'] ?? []), 0, 200);
    $st = db()->prepare("SELECT * FROM products WHERE user_id = ? AND marketplace = 'trendyol' AND barcode <> ''");
    $st->execute([$uid]);
    $byBarcode = []; $all = [];
    foreach ($st->fetchAll() as $p) { $byBarcode[(string)$p['barcode']] = $p; $all[] = $p; }
    // Barkodu görünmeyen sayfalar (flaş) için ad eşleştirmesi: yalnız tek eşleşme kabul
    $fold = static fn(string $x): string => trim((string)preg_replace('/[^a-z0-9çğıöşü]+/u', ' ', mb_strtolower($x)));
    $byName = static function (string $name) use ($all, $fold): ?array {
        $n = $fold($name); if (mb_strlen($n) < 12) return null;
        $hits = [];
        foreach ($all as $p) { $pn = $fold((string)$p['name']); if ($pn !== '' && ($pn === $n || str_ends_with($n, $pn) || str_ends_with($pn, $n))) $hits[] = $p; }
        return count($hits) === 1 ? $hits[0] : null;
    };
    $calc = static function (array $p, float $price, ?float $rate): array {
        try {
            $r = product_profit($p, $price, $rate);
            return ['price' => $price, 'rate' => round($rate ?? (float)$p['rate'], 2), 'profit' => round($r['profit'], 2), 'margin' => round($r['margin'], 2),
                    'cargo' => round((float)($r['cargo'] ?? 0), 2), 'cargo_note' => (string)($r['cargo_source'] ?? '')];
        } catch (Throwable $e) {
            return ['price' => $price, 'rate' => $rate, 'profit' => null, 'margin' => null, 'error' => 'hesaplanamadı'];
        }
    };
    $res = [];
    foreach ($items as $it) {
        if (!is_array($it)) continue;
        $bc = trim((string)($it['barcode'] ?? ''));
        $p = $byBarcode[$bc] ?? null;
        if (!$p && $bc === '' && !empty($it['name'])) $p = $byName((string)$it['name']);
        $row = ['barcode' => $p ? (string)$p['barcode'] : $bc, 'found' => $p !== null, 'has_cost' => $p !== null && (float)$p['cost'] > 0, 'current' => null, 'options' => []];
        if ($row['has_cost']) {
            $cur = $num($it['current'] ?? null);
            if ($cur !== null && $cur > 0) $row['current'] = $calc($p, $cur, $num($it['current_rate'] ?? null));
            foreach (array_slice((array)($it['options'] ?? []), 0, 8) as $o) {
                $price = is_array($o) ? $num($o['price'] ?? null) : null;
                $row['options'][] = ($price !== null && $price > 0) ? $calc($p, $price, $num($o['rate'] ?? null)) : null;
            }
        }
        $res[] = $row;
    }
    $minMargin = is_numeric(setting('min_margin')) ? (float)setting('min_margin') : 10.0;
    api_out(['ok' => true, 'min_margin' => $minMargin, 'items' => $res]);
}

api_out(['ok' => false, 'error' => 'Bilinmeyen işlem'], 400);
