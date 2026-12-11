<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
startAppSession();

function googleCredentialError(string $message, int $status): never
{
    jsonResponse(['message' => $message], $status);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    googleCredentialError('Use the Google sign-in button to continue.', 405);
}
if (!validCsrfToken($_POST['csrf_token'] ?? null)) {
    googleCredentialError('Your sign-in session expired. Reload the page and try again.', 400);
}

$nonce = $_SESSION['google_identity_nonce'] ?? null;
unset($_SESSION['google_identity_nonce']);
$credential = $_POST['credential'] ?? null;
if (!is_string($nonce) || $nonce === ''
    || !is_string($credential) || $credential === '' || strlen($credential) > 16384) {
    googleCredentialError('Google sign-in could not be verified. Reload the page and try again.', 400);
}

$clientId = trim((string) (getenv('GOOGLE_CLIENT_ID') ?: ''));
if ($clientId === '') {
    error_log('Google sign-in failed because GOOGLE_CLIENT_ID is not configured.');
    googleCredentialError('Google sign-in is not configured on the server.', 500);
}

try {
    $curl = curl_init(
        'https://oauth2.googleapis.com/tokeninfo?id_token=' . rawurlencode($credential)
    );
    if ($curl === false) {
        throw new RuntimeException('Unable to initialize the Google token verification request.');
    }

    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
    ]);
    $response = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if ($response === false) {
        $error = curl_error($curl);
        curl_close($curl);
        throw new RuntimeException('Google token verification request failed: ' . $error);
    }
    curl_close($curl);

    $claims = json_decode($response, true);
    if ($status !== 200 || !is_array($claims)) {
        googleCredentialError('Google rejected this sign-in. Please try again.', 401);
    }

    $tokenParts = explode('.', $credential);
    if (count($tokenParts) !== 3) {
        googleCredentialError('Google returned an invalid sign-in token.', 401);
    }
    $payload = base64_decode(strtr($tokenParts[1], '-_', '+/'), true);
    $tokenClaims = $payload === false ? null : json_decode($payload, true);
    if (!is_array($tokenClaims) || !is_string($tokenClaims['nonce'] ?? null)) {
        googleCredentialError('Google returned an invalid sign-in token.', 401);
    }
    $claims['nonce'] = $tokenClaims['nonce'];
    if (!googleWorkspaceClaimsAreValid($claims, $clientId, $nonce)) {
        googleCredentialError('Use a verified @adi.edu.ph Google Workspace account.', 401);
    }

    $email = strtolower((string) $claims['email']);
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
        'full_name' => mb_substr(trim((string) $claims['name']), 0, 120),
        'role' => $role,
    ]);
    $userId = (int) $pdo->lastInsertId();
    if ($userId === 0) {
        $findUser = $pdo->prepare('SELECT id FROM users WHERE google_sub = :google_sub');
        $findUser->execute(['google_sub' => $claims['sub']]);
        $userId = (int) $findUser->fetchColumn();
    }
    if ($userId < 1 || !session_regenerate_id(true)) {
        throw new RuntimeException('Unable to establish a secure sign-in session.');
    }

    $_SESSION['user'] = [
        'id' => $userId,
        'email' => $email,
        'full_name' => mb_substr(trim((string) $claims['name']), 0, 120),
        'role' => $role,
    ];
    unset($_SESSION['csrf_token'], $_SESSION['google_identity_nonce']);
    jsonResponse(['redirect' => '../index.php']);
} catch (Throwable $exception) {
    error_log($exception->getMessage());
    googleCredentialError('Google sign-in could not be completed. Please try again.', 500);
}
