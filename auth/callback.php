<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
startAppSession($requestMethod === 'POST');

function authFailure(string $message): never
{
    unset($_SESSION['google_oauth']);
    header('Location: ../index.php?error=' . rawurlencode($message));
    exit;
}

function googleJsonRequest(string $url, ?array $form = null): array
{
    $curl = curl_init($url);
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
    ];
    if ($form !== null) {
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = http_build_query($form);
        $options[CURLOPT_HTTPHEADER][] = 'Content-Type: application/x-www-form-urlencoded';
    }
    curl_setopt_array($curl, $options);
    $response = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if ($response === false) {
        $error = curl_error($curl);
        curl_close($curl);
        throw new RuntimeException('Google request failed: ' . $error);
    }
    curl_close($curl);

    $decoded = json_decode($response, true);
    if ($status < 200 || $status >= 300 || !is_array($decoded)) {
        throw new RuntimeException('Google returned an invalid response.');
    }
    return $decoded;
}

if (isset($_GET['payload']) && is_string($_GET['payload'])) {
    $decoded = base64_decode(strtr($_GET['payload'], '-_', '+/'), true);
    parse_str($decoded !== false ? $decoded : '', $callbackParameters);
} elseif ($requestMethod === 'POST') {
    $callbackParameters = $_POST;
} elseif ($requestMethod === 'GET') {
    $callbackParameters = $_GET;
} else {
    authFailure('Google sign-in could not be verified. Please try again.');
}

if (isset($callbackParameters['error'])) {
    authFailure('Google sign-in was cancelled or could not be completed.');
}

$oauth = $_SESSION['google_oauth'] ?? null;
$state = $callbackParameters['state'] ?? '';
$code = $callbackParameters['code'] ?? '';
$issuer = $callbackParameters['iss'] ?? null;
if (!is_array($oauth) || !is_string($state) || !is_string($code)
    || $code === '' || !hash_equals((string) $oauth['state'], $state)) {
    authFailure('Google sign-in could not be verified. Please try again.');
}
if ($issuer !== null
    && (!is_string($issuer)
        || !in_array($issuer, ['https://accounts.google.com', 'accounts.google.com'], true))) {
    authFailure('Google sign-in could not be verified. Please try again.');
}
unset($_SESSION['google_oauth']);

$clientId = getenv('GOOGLE_CLIENT_ID') ?: '';
$clientSecret = getenv('GOOGLE_CLIENT_SECRET') ?: '';
$redirectUri = getenv('GOOGLE_REDIRECT_URI') ?: '';
if (missingGoogleOAuthSettings() !== []) {
    authFailure('Google sign-in setup is incomplete. Configure the required Apache/PHP environment variables.');
}

try {
    $tokens = googleJsonRequest('https://oauth2.googleapis.com/token', [
        'code' => $code,
        'client_id' => $clientId,
        'client_secret' => $clientSecret,
        'redirect_uri' => $redirectUri,
        'grant_type' => 'authorization_code',
        'code_verifier' => $oauth['verifier'],
    ]);
    $idToken = $tokens['id_token'] ?? '';
    if (!is_string($idToken) || $idToken === '') {
        throw new RuntimeException('Google did not return an ID token.');
    }

    $claims = googleJsonRequest('https://oauth2.googleapis.com/tokeninfo?id_token=' . rawurlencode($idToken));
    $tokenParts = explode('.', $idToken);
    if (count($tokenParts) !== 3) {
        throw new RuntimeException('Google returned a malformed ID token.');
    }
    $payload = base64_decode(strtr($tokenParts[1], '-_', '+/'), true);
    $tokenClaims = $payload === false ? null : json_decode($payload, true);
    if (!is_array($tokenClaims)) {
        throw new RuntimeException('Google returned a malformed ID token.');
    }

    $email = strtolower((string) ($claims['email'] ?? ''));
    $emailDomain = substr(strrchr($email, '@') ?: '', 1);
    $expiry = filter_var($claims['exp'] ?? null, FILTER_VALIDATE_INT);
    $emailVerified = ($claims['email_verified'] ?? null) === true
        || ($claims['email_verified'] ?? null) === 'true';
    $issuer = $claims['iss'] ?? '';
    $nonce = $tokenClaims['nonce'] ?? null;
    $valid = ($claims['aud'] ?? '') === $clientId
        && $expiry !== false && $expiry > time()
        && $emailVerified
        && in_array($issuer, ['https://accounts.google.com', 'accounts.google.com'], true)
        && ($claims['hd'] ?? '') === 'adi.edu.ph'
        && $emailDomain === 'adi.edu.ph'
        && isset($claims['sub'], $claims['name'], $nonce)
        && is_string($claims['sub']) && $claims['sub'] !== ''
        && is_string($claims['name']) && trim($claims['name']) !== ''
        && is_string($nonce)
        && hash_equals((string) $oauth['nonce'], $nonce);
    if (!$valid) {
        throw new RuntimeException('Google account claims failed validation.');
    }

    $role = in_array($email, adminEmails(), true) ? 'admin' : 'user';
    $pdo = db();
    $saveUser = $pdo->prepare(
        'INSERT INTO users (google_sub, email, full_name, role)
         VALUES (:google_sub, :email, :full_name, :role)
         ON DUPLICATE KEY UPDATE
            id = LAST_INSERT_ID(id),
            email = VALUES(email),
            full_name = VALUES(full_name),
            role = VALUES(role),
            updated_at = CURRENT_TIMESTAMP'
    );
    $saveUser->execute([
        'google_sub' => $claims['sub'],
        'email' => $email,
        'full_name' => mb_substr(trim($claims['name']), 0, 120),
        'role' => $role,
    ]);
    $userId = (int) $pdo->lastInsertId();
    if ($userId === 0) {
        $findUser = $pdo->prepare('SELECT id FROM users WHERE google_sub = :google_sub');
        $findUser->execute(['google_sub' => $claims['sub']]);
        $userId = (int) $findUser->fetchColumn();
    }

    session_regenerate_id(true);
    $_SESSION['user'] = [
        'id' => $userId,
        'email' => $email,
        'full_name' => mb_substr(trim($claims['name']), 0, 120),
        'role' => $role,
    ];
    unset($_SESSION['csrf_token']);
    header('Location: ../index.php');
    exit;
} catch (Throwable $exception) {
    error_log($exception->getMessage());
    authFailure('Google sign-in could not be completed. Please try again.');
}