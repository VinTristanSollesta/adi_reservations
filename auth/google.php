<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
$usePostResponse = googleOAuthUsesPostResponse();
startAppSession($usePostResponse);

$missingSettings = missingGoogleOAuthSettings();
if ($missingSettings !== []) {
    $message = 'Google sign-in setup is incomplete. Missing Apache/PHP environment variable(s): '
        . implode(', ', $missingSettings) . '.';
    header('Location: ../index.php?error=' . rawurlencode($message));
    exit;
}
$clientId = (string) getenv('GOOGLE_CLIENT_ID');
$redirectUri = (string) getenv('GOOGLE_REDIRECT_URI');

if ($usePostResponse && !session_regenerate_id(true)) {
    http_response_code(500);
    exit('Unable to secure the Google sign-in session. Please try again.');
}

$state = bin2hex(random_bytes(32));
$nonce = bin2hex(random_bytes(32));
$verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
$challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
$_SESSION['google_oauth'] = [
    'state' => $state,
    'nonce' => $nonce,
    'verifier' => $verifier,
];

$parameters = [
    'client_id' => $clientId,
    'redirect_uri' => $redirectUri, // must point to .../callback.html
    'response_type' => 'code',
    'response_mode' => 'fragment',
    'scope' => 'openid email profile',
    'state' => $state,
    'nonce' => $nonce,
    'code_challenge' => $challenge,
    'code_challenge_method' => 'S256',
    'hd' => 'adi.edu.ph',
    'prompt' => 'select_account',
];
if ($usePostResponse) {
    $parameters['response_mode'] = 'form_post';
}

header('Location: https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query($parameters));
exit;
