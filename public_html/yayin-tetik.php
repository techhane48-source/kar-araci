<?php
declare(strict_types=1);
/**
 * Otomatik yayın tetikleyicisi. GitHub Actions testler geçince buraya istek atar; sunucu
 * ~/karfiyat-yayin/oto-yayin.sh'ı arka planda başlatır. Betik GitHub'daki master'ı kendisi okur,
 * yeni commit yoksa hiçbir şey yapmaz; aynı anda tek yayın çalışır (flock). Bu yüzden gizli
 * anahtar gerekmez: kim çağırırsa çağırsın yalnız GitHub'daki master yayınlanabilir.
 */
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');

$home = dirname(__DIR__, 3);                       // /home/<kullanıcı>  (…/domains/<alan>/public_html)
$dir = $home . '/karfiyat-yayin';
$script = $dir . '/oto-yayin.sh';
if (!is_file($script)) { http_response_code(503); echo "oto-yayin.sh kurulu değil\n"; exit; }

$stamp = $dir . '/.son-tetik';
if (is_file($stamp) && filemtime($stamp) > time() - 20) { http_response_code(429); echo "az önce tetiklendi\n"; exit; }
@touch($stamp);

$disabled = array_map('trim', explode(',', (string)ini_get('disable_functions')));
$cmd = 'HOME=' . escapeshellarg($home) . ' nohup bash ' . escapeshellarg($script)
     . ' >> ' . escapeshellarg($dir . '/oto.log') . ' 2>&1 &';
if (function_exists('exec') && !in_array('exec', $disabled, true)) {
    exec($cmd);
} elseif (function_exists('proc_open') && !in_array('proc_open', $disabled, true)) {
    $p = proc_open($cmd, [], $pipes); if (is_resource($p)) proc_close($p);
} elseif (function_exists('shell_exec') && !in_array('shell_exec', $disabled, true)) {
    shell_exec($cmd);
} else {
    http_response_code(501); echo "sunucuda komut çalıştırma kapalı\n"; exit;
}
http_response_code(202);
echo "yayın kontrolü başlatıldı\n";
