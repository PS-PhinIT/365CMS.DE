<?php
/**
 * Englische Fassung fester deutscher Texte auf Anmelde- und MFA-Seiten sowie im Mitgliederbereich (4.4.4).
 *
 * Standardtexte der Anmeldeseite, Meldungen aus Auth und AuthManager und einige Texte des Mitgliederbereichs liegen nur auf
 * Deutsch vor und erscheinen auch unter `/en/…`. `translateHtml()` ersetzt in der fertigen Seite ausschließlich Texte, die
 * vollständig mit einem bekannten Standardtext übereinstimmen: Vom Admin geänderte Texte und Eingaben bleiben, wie sie sind.
 *
 * @package CMS\Services
 */

declare(strict_types=1);

namespace CMS\Services;

if (!defined('ABSPATH')) {
    exit;
}

final class FixedTextTranslator
{
    private const TEXTS = [
        // Anmeldeseiten: Standardtexte der Einstellungen
        'Willkommen zurück' => 'Welcome back',
        'Neues Konto erstellen' => 'Create a new account',
        'Passwort zurücksetzen' => 'Reset password',
        'Melde dich direkt im CMS an – komplett unabhängig vom aktiven Frontend-Theme.' => 'Sign in to your account.',
        'Registriere dein Konto über die CMS-eigene Anmeldestrecke.' => 'Register your account.',
        'Fordere einen sicheren Reset-Link direkt über die CMS-Loginpage an.' => 'Request a secure reset link.',
        'Benutzername oder E-Mail' => 'Username or email',
        'Benutzername oder E-Mail-Adresse' => 'Username or email address',
        'Benutzername' => 'Username',
        'Passwort' => 'Password',
        'Anmelden' => 'Sign in',
        'Registrieren' => 'Register',
        'Vergessen?' => 'Forgot it?',
        'Dein Passwort' => 'Your password',
        'Angemeldet bleiben' => 'Stay signed in',
        'Mit Passkey anmelden' => 'Sign in with a passkey',
        'Mit Microsoft anmelden' => 'Sign in with Microsoft',
        'Mit Firmenkonto anmelden' => 'Sign in with your company account',
        'Mit Konto dieser Website anmelden' => 'Sign in with an account of this website',
        'Melden Sie sich mit Benutzername und Passwort Ihres Firmenkontos an. Das Passwort verwaltet Ihr Unternehmen.' => 'Sign in with the username and password of your company account. Your company manages the password.',
        'oder' => 'or',
        'E-Mail-Adresse' => 'Email address',
        'Passwort bestätigen' => 'Confirm password',
        'Passwort wiederholen' => 'Repeat password',
        'Neues Passwort' => 'New password',
        'Konto erstellen' => 'Create account',
        'deine@email.de' => 'you@example.com',
        'mein_name' => 'my_name',
        'Ich akzeptiere die Nutzungsbedingungen und die Datenschutzerklärung.' => 'I accept the terms of use and the privacy policy.',
        'Nutzungsbedingungen' => 'Terms of use',
        'Datenschutzerklärung' => 'Privacy policy',
        'Impressum' => 'Legal notice',
        'Barrierefreiheit' => 'Accessibility',
        'Die Registrierung ist aktuell deaktiviert. Bitte kontaktiere uns bei Fragen direkt.' => 'Registration is currently disabled. Please contact us if you have questions.',
        'Reset-Link senden' => 'Send reset link',
        'Passwort ändern' => 'Change password',
        'Jetzt anmelden' => 'Sign in now',
        'Falls ein Konto mit dieser E-Mail-Adresse existiert, haben wir einen Reset-Link versendet.' => 'If an account with this email address exists, we have sent a reset link.',
        'Falls das Konto existiert, wurde ein Reset-Link versendet.' => 'If the account exists, a reset link has been sent.',
        'Dein Passwort wurde erfolgreich geändert.' => 'Your password has been changed.',
        'Zur Anmeldung' => 'Go to sign-in',
        'Passwort vergessen' => 'Forgot password',
        'Zur Startseite' => 'Go to the home page',
        'E-Mail-Adresse bestätigen' => 'Confirm email address',

        // Meldungen der Anmeldung
        'Sicherheitsüberprüfung fehlgeschlagen. Bitte die Loginseite neu laden und erneut versuchen.' => 'The security check failed. Please reload the sign-in page and try again.',
        'Sicherheitsüberprüfung fehlgeschlagen.' => 'The security check failed.',
        'Die Passkey-Anmeldung konnte nicht abgeschlossen werden. Bitte erneut versuchen oder Passwort-Login nutzen.' => 'The passkey sign-in could not be completed. Please try again or use your password.',
        'Passkey-Anmeldung konnte nicht abgeschlossen werden.' => 'The passkey sign-in could not be completed.',
        'Bitte melden Sie sich an, um den geschützten Bereich zu öffnen.' => 'Please sign in to open this protected area.',
        'Anmeldung fehlgeschlagen. Bitte Zugangsdaten prüfen.' => 'Sign-in failed. Please check your credentials.',
        'Anmeldung konnte nicht abgeschlossen werden.' => 'The sign-in could not be completed.',
        'LDAP-Anmeldung konnte nicht abgeschlossen werden.' => 'The company account sign-in could not be completed.',
        'Ungültige Anmeldedaten.' => 'Invalid credentials.',
        'Ihr Konto ist deaktiviert.' => 'Your account is disabled.',
        'Zu viele Versuche. Bitte in einigen Minuten erneut versuchen.' => 'Too many attempts. Please try again in a few minutes.',
        'Zu viele Fehlversuche. Bitte in einigen Minuten erneut versuchen.' => 'Too many failed attempts. Please try again in a few minutes.',
        'Zu viele Fehlversuche. Bitte erneut anmelden.' => 'Too many failed attempts. Please sign in again.',
        'Zu viele ungültige Codes. Bitte erneut anmelden.' => 'Too many invalid codes. Please sign in again.',
        'Keine MFA-Verifizierung ausstehend.' => 'No verification is pending.',
        'Die Zwei-Faktor-Prüfung ist abgelaufen. Bitte erneut anmelden.' => 'The two-factor check has expired. Please sign in again.',
        'Die Passkey-Abfrage ist abgelaufen. Bitte erneut versuchen.' => 'The passkey request has expired. Please try again.',
        'Ungültiger Code.' => 'Invalid code.',
        'Bitte eine gültige E-Mail-Adresse eingeben.' => 'Please enter a valid email address.',
        'Die Passwort-Zurücksetzung konnte gerade nicht verarbeitet werden.' => 'The password reset could not be processed right now.',
        'Die Anfrage konnte nicht verarbeitet werden.' => 'The request could not be processed.',
        'Ungültiger Reset-Link.' => 'Invalid reset link.',
        'Ungültiger oder bereits verwendeter Reset-Link.' => 'This reset link is invalid or has already been used.',
        'Die Passwörter stimmen nicht überein.' => 'The passwords do not match.',
        'Das Passwort konnte nicht zurückgesetzt werden.' => 'The password could not be reset.',
        'Das Passwort konnte nicht geändert werden.' => 'The password could not be changed.',
        'Zu viele Registrierungsversuche. Bitte versuche es später erneut.' => 'Too many registration attempts. Please try again later.',
        'Bitte akzeptiere die Nutzungsbedingungen und die Datenschutzerklärung.' => 'Please accept the terms of use and the privacy policy.',
        'Registrierung erfolgreich! Bitte bestätigen Sie Ihre E-Mail-Adresse über den Link, den wir Ihnen gerade gesendet haben – erst danach ist die Anmeldung möglich.' => 'Registration successful! Please confirm your email address using the link we have just sent you. You can sign in after that.',
        'Registrierung erfolgreich! Sie können sich nun anmelden.' => 'Registration successful! You can now sign in.',
        'Registrierung fehlgeschlagen.' => 'Registration failed.',
        "Feld 'username' ist erforderlich." => 'Please enter a username.',
        "Feld 'email' ist erforderlich." => 'Please enter an email address.',
        "Feld 'password' ist erforderlich." => 'Please enter a password.',
        'Ungültige E-Mail-Adresse.' => 'Invalid email address.',
        'Benutzername bereits vergeben.' => 'This username is already taken.',
        'Bitte das aktuelle Passwort eingeben.' => 'Please enter your current password.',
        'Das Passwort ist nicht korrekt. Gib das Passwort deines Firmenkontos ein.' => 'The password is incorrect. Enter the password of your company account.',
        'Das Passwort dieses Kontos verwaltet dein Unternehmen. Ändere es dort und melde dich hier mit deinem Firmenkonto an.' => 'Your company manages the password of this account. Change it there and sign in here with your company account.',
        'Das aktuelle Passwort ist nicht korrekt.' => 'The current password is incorrect.',

        // Passwortregeln
        'Mindestens ein Großbuchstabe' => 'At least one uppercase letter',
        'Mindestens ein Kleinbuchstabe' => 'At least one lowercase letter',
        'Mindestens eine Ziffer' => 'At least one digit',
        'Mindestens ein Sonderzeichen' => 'At least one special character',
        'Das Passwort muss mindestens einen Großbuchstaben enthalten.' => 'The password must contain at least one uppercase letter.',
        'Das Passwort muss mindestens einen Kleinbuchstaben enthalten.' => 'The password must contain at least one lowercase letter.',
        'Das Passwort muss mindestens eine Ziffer (0–9) enthalten.' => 'The password must contain at least one digit (0–9).',
        'Das Passwort muss mindestens ein Sonderzeichen enthalten (z. B. !@#$%^&*).' => 'The password must contain at least one special character (such as !@#$%^&*).',

        // Zwei-Faktor-Seiten
        'Zwei-Faktor-Authentifizierung' => 'Two-factor authentication',
        'Zwei-Faktor-Authentifizierung einrichten' => 'Set up two-factor authentication',
        '2FA einrichten' => 'Set up 2FA',
        'Bestätige die Anmeldung mit deinem Passkey oder mit dem 6-stelligen Code aus deiner Authenticator-App.' => 'Confirm the sign-in with your passkey or with the 6-digit code from your authenticator app.',
        'Bestätige die Anmeldung mit deinem Passkey (PIN, Fingerabdruck oder Gesichtserkennung).' => 'Confirm the sign-in with your passkey (PIN, fingerprint or face recognition).',
        'Gib den 6-stelligen Code aus deiner Authenticator-App ein.' => 'Enter the 6-digit code from your authenticator app.',
        'Mit Passkey bestätigen' => 'Confirm with passkey',
        'Die Anmeldung mit Passkey ist auf dieser Website gerade nicht verfügbar. Nutze einen Backup-Code oder wende dich an die Verwaltung der Website.' => 'Passkey sign-in is currently unavailable on this website. Use a backup code or contact the website administrators.',
        'Backup-Code' => 'Backup code',
        'Authenticator-Code' => 'Authenticator code',
        'Bestätigen' => 'Confirm',
        'Zurück zum Login' => 'Back to sign-in',
        'Dieser Browser unterstützt keine Passkeys.' => 'This browser does not support passkeys.',
        'Die Bestätigung mit dem Passkey ist fehlgeschlagen. Bitte erneut versuchen.' => 'The passkey confirmation failed. Please try again.',
        'Scanne den QR-Code mit deiner Authenticator-App (z. B. Google Authenticator, Authy) und gib anschließend den 6-stelligen Code ein.' => 'Scan the QR code with your authenticator app (such as Google Authenticator or Authy), then enter the 6-digit code.',
        'Für deine Rolle ist ein zweiter Faktor verpflichtend. Alternativ kannst du auf der' => 'Your role requires a second factor. Alternatively, you can set up a passkey with PIN or biometrics on the',
        'Sicherheitsseite' => 'security page',
        'einen Passkey mit PIN oder Biometrie einrichten.' => '.',
        'Deine Microsoft-Anmeldung hat keinen zweiten Faktor nachgewiesen. Bitte MFA in Entra ID (Conditional Access) aktivieren lassen oder hier lokal einrichten.' => 'Your Microsoft sign-in did not prove a second factor. Have MFA enabled in Entra ID (Conditional Access) or set it up here.',
        'QR-Code für Authenticator' => 'QR code for the authenticator app',
        'Falls du den QR-Code nicht scannen kannst, gib den obigen Schlüssel manuell in deiner App ein.' => 'If you cannot scan the QR code, enter the key above manually in your app.',
        'Aktuelles Passwort' => 'Current password',
        'Du hast dich eben mit Microsoft angemeldet – das Passwort kannst du leer lassen.' => 'You have just signed in with Microsoft, so you can leave the password empty.',
        'Bestätigungscode aus der App' => 'Confirmation code from the app',
        '2FA aktivieren' => 'Enable 2FA',
        'Zurück zur Sicherheitsseite' => 'Back to the security page',
        'Ungültiger Code. Gib den aktuellen Code aus deiner App ein.' => 'Invalid code. Enter the current code from your app.',
        'Der QR-Code ist neu. Entferne den alten Eintrag in deiner App und scanne noch einmal.' => 'The QR code is new. Remove the old entry from your app and scan again.',
        'Kein Zugriff auf die App?' => 'No access to the app?',
        'Gib einen deiner Backup-Codes ein. Jeder Code gilt nur einmal.' => 'Enter one of your backup codes. Each code works only once.',
        'Mit Backup-Code anmelden' => 'Sign in with a backup code',
        'Gib das Passwort deines Firmenkontos ein.' => 'Enter the password of your company account.',

        // Abo im Mitgliederbereich
        'Die Testphase ist gekündigt und läuft bis zu ihrem Ende.' => 'The trial has been cancelled and runs until it ends.',
        'Die Testphase ist bereits gekündigt.' => 'The trial has already been cancelled.',
        'Das Abo ist gekündigt. Nach der Pause läuft es bis zum Ende der bezahlten Periode.' => 'The subscription has been cancelled. After the pause it runs until the end of the paid period.',
        'Das Abo ist gekündigt und läuft bis zum Ende der bezahlten Periode.' => 'The subscription has been cancelled and runs until the end of the paid period.',
        'Das Abo ist bereits gekündigt.' => 'The subscription has already been cancelled.',
        'Die Kündigung beim Zahlungsanbieter ist fehlgeschlagen. Bitte versuche es später erneut oder wende dich an uns.' => 'The cancellation at the payment provider failed. Please try again later or contact us.',
        'Kein aktives Abo.' => 'No active subscription.',
        'Dieses Paket hat keine Laufzeit und muss nicht gekündigt werden.' => 'This package has no term and does not need to be cancelled.',

        // Abgelaufenes Formular im Mitgliederbereich
        'Formular abgelaufen' => 'Form expired',
        'Formular schon abgesendet' => 'Form already sent',
        'Dieses Formular hast du schon einmal abgesendet, etwa mit einem Doppelklick oder vor dem Klick auf „Zurück“. Sieh zuerst nach, ob alles gespeichert ist.' => 'You have already sent this form, for example with a double click or before going back. Check first whether everything was saved.',
        'Sende sie nur erneut ab, wenn du danach etwas geändert hast. Sonst wird die Aktion ein zweites Mal ausgeführt.' => 'Send it again only if you changed something afterwards. Otherwise the action runs a second time.',
        'Seit dem Öffnen des Formulars ist viel Zeit vergangen, oder es waren viele weitere Seiten offen. Zu deiner Sicherheit hat das CMS deshalb noch nichts ausgeführt.' => 'A lot of time has passed since you opened the form, or many other pages were open. For your security, nothing has been done yet.',
        'Deine Eingaben sind noch da.' => 'Your input is still here.',
        'Sende sie jetzt erneut ab.' => 'Send it again now.',
        'Ausgewählte Dateien kann der Browser nicht noch einmal mitsenden. Wähle sie danach neu aus.' => 'The browser cannot send selected files again. Choose them again afterwards.',
        'Erneut absenden' => 'Send again',
        'Eingaben verwerfen und Seite neu laden' => 'Discard input and reload the page',
        '2FA ist bereits aktiv.' => '2FA is already active.',
        '2FA wurde erfolgreich aktiviert.' => '2FA has been enabled.',
        '2FA wurde deaktiviert.' => '2FA has been disabled.',
        'Für deine Rolle ist 2FA verpflichtend. Richte zuerst einen Passkey ein, bevor du die App-Bestätigung abschaltest.' => 'Your role requires 2FA. Set up a passkey before you turn off the app confirmation.',

        // Mitgliederbereich (über `MemberI18n::fixed()`)
        'Sehr gut! Dein Account ist gut geschützt.' => 'Very good! Your account is well protected.',
        'Guter Start – ein paar Maßnahmen können die Sicherheit erhöhen.' => 'A good start. A few steps can improve your security.',
        'Handlungsbedarf: Bitte aktiviere weitere Schutzmaßnahmen.' => 'Action needed: Please enable more protection.',
        'Zwei-Faktor-Authentifizierung ist aktiv' => 'Two-factor authentication is active',
        'Zwei-Faktor-Authentifizierung aktivieren (+30 Punkte)' => 'Enable two-factor authentication (+30 points)',
        'Backup-Codes erzeugen und sicher ablegen (+10 Punkte)' => 'Create backup codes and store them safely (+10 points)',
        'Nach Aktivierung von MFA Backup-Codes erzeugen (+10 Punkte)' => 'Create backup codes after enabling MFA (+10 points)',
        'Mindestens einen Passkey registrieren (+15 Punkte)' => 'Register at least one passkey (+15 points)',
        'Passwort ist älter als 180 Tage – bitte ändern (+20 Punkte)' => 'Your password is older than 180 days, please change it (+20 points)',
        'Passwort noch nie manuell geändert (+20 Punkte)' => 'Password never changed manually (+20 points)',
        'Profilbild' => 'Profile picture',
        'Über mich' => 'About me',
        'Unternehmen' => 'Company',
        'Ort' => 'Location',
        'Social / Profil-Link' => 'Social / profile link',
        'Telefon' => 'Phone',
        'Vorname' => 'First name',
        'Nachname' => 'Last name',
        'Deine Themen, Beiträge und Abos im Forum.' => 'Your topics, posts and subscriptions in the forum.',
        'Beitrag im Forum' => 'Post in the forum',
        'Beiträge im Forum' => 'Posts in the forum',
        'Öffnen' => 'Open',
        // Vorgaben des Mitglieder-Dashboards, solange sie niemand geändert hat
        'Guten Tag, {name}!' => 'Hello {name}!',
        'Konfiguriere dein Profil, sichere deinen Zugang und entdecke die wichtigsten Bereiche.' => 'Set up your profile, secure your account and explore the main sections.',
        'Profil vervollständigen' => 'Complete your profile',
        'Profilbild hochladen' => 'Upload a profile picture',
        'Passwort & Sicherheit prüfen' => 'Check password and security',
        'Erste Bereiche im Member-Dashboard entdecken' => 'Explore the member dashboard',
        'So startest du optimal' => 'Getting started',
        'Jetzt starten' => 'Start now',
        'Aktuell gibt es keine neuen Meldungen.' => 'There are no new notifications.',
    ];

    /** Texte mit Zahlen: Muster => Ersatz */
    private const PATTERNS = [
        '/^Zu viele Login-Versuche\. Bitte warten Sie (\d+) Minuten?\.$/u' => 'Too many sign-in attempts. Please wait $1 minute(s).',
        '/^Zu viele fehlgeschlagene Anmeldeversuche\. Bitte versuchen Sie es in (\d+) Sekunde(?:\(n\)|n)? erneut\.$/u' => 'Too many failed sign-in attempts. Please try again in $1 second(s).',
        '/^Der Benutzername muss (\d+) bis (\d+) .*$/u' => 'The username must be $1 to $2 characters long (letters, digits, underscore).',
        '/^Die E-Mail-Adresse darf höchstens (\d+) Zeichen lang sein\.$/u' => 'The email address may be at most $1 characters long.',
        '/^Mindestens (\d+) Zeichen$/u' => 'At least $1 characters',
        '/^Das Passwort muss mindestens (\d+) Zeichen lang sein\.$/u' => 'The password must be at least $1 characters long.',
        '/^Keines der letzten (\d+) Passwörter$/u' => 'None of your last $1 passwords',
        '/^Dieses Passwort wurde kürzlich verwendet\. Bitte wähle ein anderes \(keines der letzten (\d+)\)\.$/u' => 'You have used this password recently. Please choose another one (none of the last $1).',
        '/^Backup-Codes sind hinterlegt \((\d+) verfügbar\)$/u' => 'Backup codes are stored ($1 available)',
        '/^Passkeys sind registriert \((\d+) Geräte?\)$/u' => 'Passkeys are registered ($1)',
        '/^Passwort kürzlich geändert \(vor (\d+) Tagen\)$/u' => 'Password changed recently ($1 days ago)',
        '/^Passwort ist (\d+) Tage alt – bald ändern empfohlen$/u' => 'Your password is $1 days old, consider changing it soon',
        '/^(Registrieren|Anmelden|Passwort zurücksetzen|E-Mail-Adresse bestätigen|2FA einrichten|Zwei-Faktor-Authentifizierung) – (.+)$/u' => null,
    ];

    /** Ein vollständiger Text; unbekannte Texte bleiben unverändert. */
    public static function translate(string $text): string
    {
        if (isset(self::TEXTS[$text])) {
            return self::TEXTS[$text];
        }
        foreach (self::PATTERNS as $pattern => $replacement) {
            if (preg_match($pattern, $text, $match) === 1) {
                return $replacement === null ? self::TEXTS[$match[1]] . ' – ' . $match[2] : (string) preg_replace($pattern, $replacement, $text);
            }
        }
        // Mehrere Passwortregeln in einem Satz
        if (str_contains($text, ' · ')) {
            return implode(' · ', array_map(self::translate(...), explode(' · ', $text)));
        }

        return $text;
    }

    /** Bekannte Texte einer fertigen Seite ersetzen: Textknoten, `placeholder`, `alt`, `data-error-text` und Meldungen des Passkey-Skripts. */
    public static function translateHtml(string $html): string
    {
        $replace = static function (string $raw): string {
            // Symbole und Leerraum am Rand („🔐 “, „← “) bleiben stehen.
            if (preg_match('/^([^\p{L}\p{N}]*)(.*?)(\s*)$/us', $raw, $part) !== 1 || $part[2] === '') {
                return $raw;
            }
            $text = html_entity_decode($part[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $translated = self::translate((string) preg_replace('/\s+/u', ' ', $text));

            return $translated === $text ? $raw : $part[1] . htmlspecialchars($translated, ENT_QUOTES, 'UTF-8') . $part[3];
        };
        $parts = preg_split('~(<(?:script|style|textarea)\b.*?</(?:script|style|textarea)>)~is', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return $html;
        }
        foreach ($parts as $index => $part) {
            if ($index % 2 === 1) {
                $parts[$index] = preg_replace_callback(
                    "/(textContent = ')([^'\\\\]+)(')/",
                    static fn (array $match): string => $match[1] . addcslashes(self::translate($match[2]), "'\\") . $match[3],
                    $part
                ) ?? $part;
                continue;
            }
            $part = preg_replace_callback('/>([^<>]+)</u', static fn (array $match): string => '>' . $replace($match[1]) . '<', $part) ?? $part;
            $parts[$index] = preg_replace_callback(
                '/( (?:placeholder|alt|data-error-text)=")([^"]+)(")/u',
                static fn (array $match): string => $match[1] . $replace($match[2]) . $match[3],
                $part
            ) ?? $part;
        }

        return implode('', $parts);
    }

    /** Rest der Antwort puffern und übersetzen, wenn die Seite auf Englisch ausgeliefert wird. */
    public static function bufferFor(string $locale): void
    {
        if (\CMS\Member\MemberI18n::normalizeLocale($locale) === 'en') {
            ob_start(self::translateHtml(...));
        }
    }
}
