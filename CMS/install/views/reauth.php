<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}
// Audit 4.3.6 UPD-02: Passwortbestätigung vor einer Neuinstallation über das Web.
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Neuinstallation bestätigen</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%); min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 2rem; }
        .card { max-width: 560px; width: 100%; background: white; border-radius: 16px; padding: 3rem; box-shadow: 0 20px 60px rgba(0,0,0,0.35); }
        h1 { color: #991b1b; font-size: 1.75rem; margin-bottom: 1rem; }
        p { color: #475569; margin-bottom: 1rem; line-height: 1.6; }
        label { display: block; font-weight: 600; margin-bottom: 0.5rem; color: #334155; }
        input[type="password"] { width: 100%; padding: 0.75rem; border: 2px solid #e2e8f0; border-radius: 8px; font-size: 1rem; margin-bottom: 1rem; }
        .error-box { background: #fef2f2; border-left: 4px solid #dc2626; padding: 1rem; border-radius: 8px; color: #991b1b; margin-bottom: 1rem; }
        .btn { background: linear-gradient(135deg,#ef4444 0%,#b91c1c 100%); color: white; border: 0; padding: 0.85rem 1.5rem; border-radius: 8px; font-size: 1rem; font-weight: 600; cursor: pointer; }
    </style>
</head>
<body>
    <div class="card">
        <h1>Neuinstallation bestätigen</h1>
        <p>Eine Neuinstallation überschreibt die Konfiguration und kann alle Datenbank-Tabellen löschen. Bitte zur Bestätigung das Passwort deines Administratorkontos eingeben.</p>
        <?php if (($reauthError ?? '') !== ''): ?>
            <div class="error-box"><?php echo $escape($reauthError); ?></div>
        <?php endif; ?>
        <form method="post" action="?step=<?php echo $escape($reauthStep ?? '2'); ?>">
            <input type="hidden" name="csrf_token" value="<?php echo $escape($csrfToken); ?>">
            <input type="hidden" name="step" value="<?php echo $escape($reauthStep ?? '2'); ?>">
            <input type="hidden" name="installer_reauth" value="1">
            <?php if (!empty($reauthReinstall)): ?>
                <input type="hidden" name="reinstall" value="1">
            <?php endif; ?>
            <label for="reauth_password">Passwort</label>
            <input type="password" id="reauth_password" name="reauth_password" autocomplete="current-password" required autofocus>
            <button type="submit" class="btn">Bestätigen und fortfahren</button>
        </form>
    </div>
</body>
</html>
