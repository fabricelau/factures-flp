<?php
/* =====================================================================
   Factures FLP — Déverrouillage Face ID / Touch ID (clés d'accès WebAuthn).
   L'iPhone garde la clé privée dans sa puce sécurisée (et la synchronise par
   le trousseau iCloud) ; le serveur ne garde que la clé publique et vérifie
   la signature. Aucun mot de passe ni donnée biométrique ne transite.
   Actions : reg_opts, reg, list, del (connecté, admin) — auth_opts, auth (public).
   ===================================================================== */
require_once __DIR__ . '/lib.php';

$a = $_GET['a'] ?? '';
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $a !== 'appareils') flp_json(['ok' => false, 'msg' => 'Méthode refusée.'], 405);

function fid_b64e(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function fid_b64d(string $s): string { return (string)base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4)); }
function fid_creds(): array { return flp_json_read('faceid.json', ['creds' => []])['creds'] ?? []; }
function fid_save(array $c): void { flp_json_write('faceid.json', ['creds' => array_values($c)]); }
/* Origine attendue : l'adresse officielle de config.php (jamais l'en-tête Host) */
function fid_url(): array { return parse_url(getenv('FLP_FID_ORIGIN') ?: flp_base_url()) ?: []; }
function fid_host(): string { return strtolower((string)(fid_url()['host'] ?? '')); }
function fid_origin(): string {
  $p = fid_url();
  return strtolower(($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : ''));
}

/* ---------- Défi à usage unique, gardé dans un cookie signé (5 min) ---------- */
function fid_challenge(string $why): string {
  $ch = random_bytes(32); $exp = time() + 300;
  $v = fid_b64e($ch) . '.' . $exp . '.' . $why;
  setcookie('flp_wa', $v . '.' . hash_hmac('sha256', 'wa|' . $v, flp_secret()), [
    'expires' => $exp, 'path' => flp_base_path(), 'secure' => flp_is_https(), 'httponly' => true, 'samesite' => 'Strict']);
  return fid_b64e($ch);
}
function fid_take(string $why): ?string {
  $c = explode('.', (string)($_COOKIE['flp_wa'] ?? ''));
  setcookie('flp_wa', '', ['expires' => time() - 3600, 'path' => flp_base_path()]);
  if (count($c) !== 4) return null;
  [$ch, $exp, $w, $sig] = $c;
  if ($w !== $why || !ctype_digit($exp) || (int)$exp < time()) return null;
  if (!hash_equals(hash_hmac('sha256', "wa|$ch.$exp.$w", flp_secret()), $sig)) return null;
  return $ch;
}

/* ---------- Lecteur CBOR minimal (ce qu'utilisent les clés d'accès) ---------- */
function fid_cbor(string $d, int &$o) {
  if ($o >= strlen($d)) throw new Exception('cbor');
  $b = ord($d[$o++]); $t = $b >> 5; $n = $b & 31;
  if ($n === 24) { $n = ord($d[$o]); $o += 1; }
  elseif ($n === 25) { $n = unpack('n', substr($d, $o, 2))[1]; $o += 2; }
  elseif ($n === 26) { $n = unpack('N', substr($d, $o, 4))[1]; $o += 4; }
  elseif ($n === 27) { $n = unpack('J', substr($d, $o, 8))[1]; $o += 8; }
  elseif ($n > 27 && $t !== 7) throw new Exception('cbor');
  switch ($t) {
    case 0: return $n;
    case 1: return -1 - $n;
    case 2: case 3: $s = substr($d, $o, $n); $o += $n; return $s;
    case 4: $r = []; for ($i = 0; $i < $n; $i++) $r[] = fid_cbor($d, $o); return $r;
    case 5: $r = []; for ($i = 0; $i < $n; $i++) { $k = fid_cbor($d, $o); $r[$k] = fid_cbor($d, $o); } return $r;
    case 6: return fid_cbor($d, $o);
    case 7: return $n === 20 ? false : ($n === 21 ? true : null);
  }
  throw new Exception('cbor');
}

/* ---------- Clé COSE → PEM (ES256 = Face ID ; RS256 au cas où) ---------- */
function fid_der_len(int $n): string { return $n < 128 ? chr($n) : ($n < 256 ? "\x81" . chr($n) : "\x82" . pack('n', $n)); }
function fid_der(string $tag, string $v): string { return $tag . fid_der_len(strlen($v)) . $v; }
function fid_pem(array $k): ?array {
  $kty = $k[1] ?? null; $alg = $k[3] ?? null;
  if ($kty === 2 && ($k[-1] ?? 0) === 1 && strlen($k[-2] ?? '') === 32 && strlen($k[-3] ?? '') === 32) {
    $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . "\x04" . $k[-2] . $k[-3];
    $alg = -7;
  } elseif ($kty === 3 && isset($k[-1], $k[-2])) {
    $int = fn($x) => fid_der("\x02", (ord($x[0]) & 0x80 ? "\x00" : '') . $x);
    $rsa = fid_der("\x30", $int($k[-1]) . $int($k[-2]));
    $der = fid_der("\x30", fid_der("\x30", hex2bin('06092a864886f70d0101010500')) . fid_der("\x03", "\x00" . $rsa));
    $alg = -257;
  } else return null;
  return ['pem' => "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n", 'alg' => $alg];
}

/* ---------- Contrôles communs : type, défi, origine, site, présence + Face ID ---------- */
function fid_check(string $cdj, string $auth, string $type, string $ch): void {
  $cd = json_decode($cdj, true);
  if (!is_array($cd) || ($cd['type'] ?? '') !== $type) throw new Exception('Réponse inattendue.');
  if (!hash_equals($ch, (string)($cd['challenge'] ?? ''))) throw new Exception('Demande expirée, réessayez.');
  if (strtolower((string)($cd['origin'] ?? '')) !== fid_origin()) throw new Exception('Adresse inattendue.');
  if (strlen($auth) < 37 || !hash_equals(hash('sha256', fid_host(), true), substr($auth, 0, 32))) throw new Exception('Site inattendu.');
  $fl = ord($auth[32]);
  if (!($fl & 1) || !($fl & 4)) throw new Exception('Face ID non confirmé.');
}

try {
  /* ===== Enregistrer cet appareil (déjà connecté avec le mot de passe) ===== */
  if (in_array($a, ['reg_opts', 'reg', 'del', 'appareils'], true)) {
    if (!flp_is_admin()) flp_json(['ok' => false, 'msg' => 'Non connecté.'], 401);
    if ($a !== 'appareils' && !flp_csrf_ok()) flp_json(['ok' => false, 'msg' => 'Session expirée, rechargez la page.'], 419);
  }

  if ($a === 'appareils') {
    flp_json(['ok' => true, 'creds' => array_map(fn($c) => ['id' => $c['id'], 'nom' => $c['nom'], 'cree' => $c['cree'], 'vu' => $c['vu'] ?? null], fid_creds())]);
  }

  if ($a === 'reg_opts') {
    flp_json(['ok' => true, 'o' => [
      'challenge' => fid_challenge('reg'),
      'rp' => ['id' => fid_host(), 'name' => 'Factures ' . FLP_SITE],
      'user' => ['id' => fid_b64e('flp-admin'), 'name' => 'factures', 'displayName' => 'Factures ' . FLP_SITE],
      'pubKeyCredParams' => [['type' => 'public-key', 'alg' => -7], ['type' => 'public-key', 'alg' => -257]],
      'authenticatorSelection' => ['authenticatorAttachment' => 'platform', 'residentKey' => 'preferred', 'requireResidentKey' => false, 'userVerification' => 'required'],
      'attestation' => 'none', 'timeout' => 60000,
      'excludeCredentials' => array_map(fn($c) => ['type' => 'public-key', 'id' => $c['id']], fid_creds()),
    ]]);
  }

  if ($a === 'reg') {
    $ch = fid_take('reg'); if (!$ch) throw new Exception('Demande expirée, réessayez.');
    $cdj = fid_b64d((string)($_POST['cd'] ?? '')); $att = fid_b64d((string)($_POST['att'] ?? ''));
    $o = 0; $ao = fid_cbor($att, $o);
    $auth = (string)($ao['authData'] ?? '');
    fid_check($cdj, $auth, 'webauthn.create', $ch);
    if (!(ord($auth[32]) & 0x40) || strlen($auth) < 55) throw new Exception('Clé absente.');
    $l = unpack('n', substr($auth, 53, 2))[1];
    $cid = substr($auth, 55, $l);
    $o = 55 + $l; $key = fid_pem(fid_cbor($auth, $o));
    if (!$key || strlen($cid) < 8) throw new Exception('Type de clé non pris en charge.');
    $creds = array_values(array_filter(fid_creds(), fn($c) => $c['id'] !== fid_b64e($cid)));
    $nom = mb_substr(trim((string)($_POST['nom'] ?? '')), 0, 40) ?: 'iPhone';
    $creds[] = ['id' => fid_b64e($cid), 'pem' => $key['pem'], 'alg' => $key['alg'], 'n' => unpack('N', substr($auth, 33, 4))[1], 'nom' => $nom, 'cree' => date('c')];
    fid_save(array_slice($creds, -10));
    flp_json(['ok' => true, 'id' => fid_b64e($cid)]);
  }

  if ($a === 'del') {
    $id = (string)($_POST['id'] ?? '');
    fid_save(array_filter(fid_creds(), fn($c) => $id === 'tout' ? false : $c['id'] !== $id));
    flp_json(['ok' => true]);
  }

  /* ===== Déverrouiller (écran de connexion) ===== */
  if ($a === 'auth_opts') {
    $cr = fid_creds();
    if (!$cr) flp_json(['ok' => false, 'msg' => 'Face ID n’est pas encore activé.'], 404);
    flp_json(['ok' => true, 'o' => [
      'challenge' => fid_challenge('auth'), 'rpId' => fid_host(), 'timeout' => 60000, 'userVerification' => 'required',
      'allowCredentials' => array_map(fn($c) => ['type' => 'public-key', 'id' => $c['id']], $cr),
    ]]);
  }

  if ($a === 'auth') {
    if ($wait = flp_throttle_attempt()) flp_json(['ok' => false, 'msg' => 'Trop d’essais. Réessayez dans ' . ceil($wait / 60) . ' min.'], 429);
    $ch = fid_take('auth'); if (!$ch) throw new Exception('Demande expirée, réessayez.');
    $id = (string)($_POST['id'] ?? '');
    $creds = fid_creds(); $k = null;
    foreach ($creds as $i => $c) if (hash_equals($c['id'], $id)) $k = $i;
    if ($k === null) throw new Exception('Cet appareil n’est plus autorisé. Entrez le mot de passe, puis réactivez Face ID.');
    $cdj = fid_b64d((string)($_POST['cd'] ?? '')); $auth = fid_b64d((string)($_POST['ad'] ?? '')); $sig = fid_b64d((string)($_POST['sig'] ?? ''));
    fid_check($cdj, $auth, 'webauthn.get', $ch);
    $ok = openssl_verify($auth . hash('sha256', $cdj, true), $sig, $creds[$k]['pem'], OPENSSL_ALGO_SHA256) === 1;
    if (!$ok) throw new Exception('Signature refusée.');
    $n = unpack('N', substr($auth, 33, 4))[1];
    if ($n && $n <= (int)($creds[$k]['n'] ?? 0)) throw new Exception('Clé copiée détectée : entrez le mot de passe.');
    $creds[$k]['n'] = $n; $creds[$k]['vu'] = date('c');
    fid_save($creds);
    flp_throttle_ok(); flp_login('admin');
    $nx = (string)($_POST['next'] ?? '');
    flp_json(['ok' => true, 'go' => flp_base_path() . (in_array($nx, ['accueil', 'scan'], true) ? $nx : '')]);
  }

  flp_json(['ok' => false, 'msg' => 'Action inconnue.'], 400);
} catch (Throwable $e) {
  flp_json(['ok' => false, 'msg' => $e instanceof Exception && !($e instanceof ErrorException) ? $e->getMessage() : 'Erreur Face ID.'], 400);
}
