<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';

$clientId = 'reservation-test-client.apps.googleusercontent.com';
$nonce = bin2hex(random_bytes(16));
$claims = [
    'aud' => $clientId,
    'exp' => (string) (time() + 300),
    'iat' => (string) time(),
    'email' => 'teacher@adi.edu.ph',
    'email_verified' => 'true',
    'iss' => 'https://accounts.google.com',
    'hd' => 'adi.edu.ph',
    'sub' => 'google-user-id',
    'name' => 'ADI Teacher',
    'nonce' => $nonce,
];

if (!googleWorkspaceClaimsAreValid($claims, $clientId, $nonce)) {
    throw new RuntimeException('Valid Google Workspace claims were rejected.');
}

$invalidCases = [
    'wrong audience' => ['aud' => 'another-client.apps.googleusercontent.com'],
    'expired token' => ['exp' => (string) (time() - 1)],
    'unverified email' => ['email_verified' => 'false'],
    'wrong issuer' => ['iss' => 'https://attacker.example'],
    'wrong hosted domain' => ['hd' => 'example.com'],
    'wrong email domain' => ['email' => 'teacher@example.com'],
    'wrong nonce' => ['nonce' => 'another-nonce'],
];

foreach ($invalidCases as $case => $changes) {
    $invalidClaims = array_replace($claims, $changes);
    if (googleWorkspaceClaimsAreValid($invalidClaims, $clientId, $nonce)) {
        throw new RuntimeException('Google claims validation accepted ' . $case . '.');
    }
}

echo "Google Workspace ID-token claim validation checks passed.\n";
