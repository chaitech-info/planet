<?php
// zero2code.com -> planetlər: imzalı bir dəfəlik token ilə student girişi (parolsuz).
// Token: base64url(JSON{sub,name,exp,jti}) . hex(HMAC-SHA256(secret, base64url-hissə)); secret = config.local.php 'planet_sso_secret'
// Yalnız role=student hesab yaradır/giriş verir; mövcud komanda üzvünün adına heç vaxt qoşulmur.
require __DIR__ . '/db.php';
auth_boot();

function sso_fail(string $msg, int $code = 400): void
{
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Planetlər</title>'
        . '<body style="font:16px system-ui;max-width:420px;margin:15vh auto;padding:0 16px;text-align:center">'
        . '<h2>🪐 ' . htmlspecialchars($msg) . '</h2><p>zero2code.com-a qayıt və düyməni yenidən bas.</p>'
        . '<p><a href="https://www.zero2code.com/classroom">← zero2code.com</a></p></body>';
    exit;
}

$secret = (string)($config['planet_sso_secret'] ?? '');
if (strlen($secret) < 32) {
    sso_fail('Giriş hələ qurulmayıb', 503);
}
$tok = (string)($_GET['t'] ?? '');
$parts = explode('.', $tok);
if (count($parts) !== 2 || !preg_match('/^[A-Za-z0-9_-]{10,1024}$/', $parts[0])) {
    sso_fail('Link etibarsızdır');
}
if (!hash_equals(hash_hmac('sha256', $parts[0], $secret), $parts[1])) {
    sso_fail('Link etibarsızdır');
}
$p = json_decode((string)base64_decode(strtr($parts[0], '-_', '+/')), true);
if (!is_array($p) || empty($p['sub']) || empty($p['jti']) || !preg_match('/^\d{1,12}$/', (string)$p['sub'])
    || !preg_match('/^[0-9a-f]{8,64}$/', (string)$p['jti'])) {
    sso_fail('Link etibarsızdır');
}
$now = time();
if ((int)($p['exp'] ?? 0) < $now || (int)$p['exp'] > $now + 300) {
    sso_fail('Linkin vaxtı bitib');
}

$pdo = db();
$pdo->exec('CREATE TABLE IF NOT EXISTS sso_used (jti VARCHAR(64) NOT NULL PRIMARY KEY, exp INT NOT NULL)');
$pdo->exec('CREATE TABLE IF NOT EXISTS sso_links (ext VARCHAR(64) NOT NULL PRIMARY KEY, user_name VARCHAR(64) NOT NULL)');
$pdo->prepare('DELETE FROM sso_used WHERE exp < ?')->execute([$now]);
try {
    $pdo->prepare('INSERT INTO sso_used (jti, exp) VALUES (?, ?)')->execute([(string)$p['jti'], (int)$p['exp'] + 60]);
} catch (Throwable $e) {
    sso_fail('Bu link artıq istifadə olunub');       // təkrar oynatma
}

$ext = 'z2c:' . $p['sub'];
$st = $pdo->prepare('SELECT u.name, u.role FROM sso_links l JOIN users u ON u.name = l.user_name WHERE l.ext = ?');
$st->execute([$ext]);
$u = $st->fetch();
if (!$u) {
    $base = trim(preg_replace('/[^\p{L}\p{N} _-]+/u', '', (string)($p['name'] ?? '')));
    $base = mb_substr($base, 0, 20);
    if ($base === '' || mb_strlen($base) < 2) {
        $base = 'Student';
    }
    $taken = $pdo->prepare('SELECT 1 FROM users WHERE LOWER(name) = LOWER(?) UNION SELECT 1 FROM worlds WHERE LOWER(name) = LOWER(?)');
    $name = $base;
    for ($i = 2; ; $i++) {
        $taken->execute([$name, $name]);
        if (!$taken->fetchColumn()) {
            break;
        }
        $name = $base . ' ' . $i;
    }
    $pdo->prepare('INSERT INTO users (name, token_hash, pass_hash, role, created_at) VALUES (?,?,?,?,?)')
        ->execute([$name, hash('sha256', bin2hex(random_bytes(16))), password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT), 'student', $now]);
    $pdo->prepare('INSERT INTO sso_links (ext, user_name) VALUES (?, ?)')->execute([$ext, $name]);
    ensure_student_planet($pdo, $name);
    $u = ['name' => $name, 'role' => 'student'];
}
if ($u['role'] !== 'student') {
    sso_fail('Bu hesab student deyil', 403);
}
ensure_student_planet($pdo, $u['name']);
session_regenerate_id(true);
$_SESSION['ok'] = true;
$_SESSION['user'] = $u['name'];
$_SESSION['role'] = 'student';
header('Location: ./');
exit;
