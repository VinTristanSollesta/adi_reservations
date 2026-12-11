<?php
declare(strict_types=1);

require_once __DIR__ . '/../config.php';
startAppSession();

if (currentUser() !== null) {
    header('Location: ../index.php');
    exit;
}

$clientId = trim((string) (getenv('GOOGLE_CLIENT_ID') ?: ''));
$setupError = $clientId === ''
    ? 'Google sign-in is not configured. Set GOOGLE_CLIENT_ID on the server.'
    : '';
$nonce = bin2hex(random_bytes(32));
$_SESSION['google_identity_nonce'] = $nonce;
$csrf = csrfToken();
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <meta name="theme-color" content="#102b4e">
    <title>Sign in | Ateneo de Iloilo Projector Reservations</title>
    <link rel="stylesheet" href="../assets/style.css">
</head>
<body>
<main class="page-shell">
    <section class="panel google-login-panel">
        <p class="eyebrow">ATENEO DE ILOILO</p>
        <h1>Sign in to reserve equipment</h1>
        <p class="intro-copy">Use your verified @adi.edu.ph Google Workspace account.</p>
        <?php if ($setupError !== ''): ?>
            <div class="notice notice-error" role="alert"><?= h($setupError) ?></div>
        <?php else: ?>
            <div id="google-button" aria-label="Sign in with Google"></div>
            <p id="google-signin-message" class="availability-message" role="status" aria-live="polite"></p>
            <script>
                const googleClientId = <?= json_encode($clientId, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>;
                const googleNonce = <?= json_encode($nonce, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>;
                const googleCsrfToken = <?= json_encode($csrf, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>;

                async function handleGoogleCredential(response) {
                    const message = document.getElementById('google-signin-message');
                    message.textContent = 'Signing in…';
                    try {
                        const result = await fetch('google_credential.php', {
                            method: 'POST',
                            credentials: 'same-origin',
                            headers: { Accept: 'application/json' },
                            body: new URLSearchParams({
                                credential: response.credential,
                                csrf_token: googleCsrfToken
                            })
                        });
                        const data = await result.json().catch(() => null);
                        if (!data) {
                            throw new Error(
                                result.status === 406
                                    ? 'The server rejected the sign-in request. Try again or contact the site administrator.'
                                    : 'The server returned an invalid sign-in response.'
                            );
                        }
                        if (!result.ok) {
                            throw new Error(data.message || 'Sign-in failed. Please try again.');
                        }
                        window.location.assign(data.redirect);
                    } catch (error) {
                        message.textContent = error.message || 'Sign-in failed. Please try again.';
                    }
                }

                function initializeGoogleSignIn() {
                    if (!window.google || !window.google.accounts || !window.google.accounts.id) {
                        document.getElementById('google-signin-message').textContent =
                            'Google sign-in could not load. Check your connection and try again.';
                        return;
                    }
                    window.google.accounts.id.initialize({
                        client_id: googleClientId,
                        callback: handleGoogleCredential,
                        nonce: googleNonce
                    });
                    window.google.accounts.id.renderButton(
                        document.getElementById('google-button'),
                        { type: 'standard', theme: 'outline', size: 'large', text: 'signin_with' }
                    );
                }
            </script>
            <script
                src="https://accounts.google.com/gsi/client"
                async
                defer
                onload="initializeGoogleSignIn()"
                onerror="document.getElementById('google-signin-message').textContent='Google sign-in could not load. Check your connection and try again.'"
            ></script>
        <?php endif; ?>
        <p><a href="../index.php">Back to reservations</a></p>
    </section>
</main>
</body>
</html>
