<?php
/**
 * Widerrufs- und Kündigungsfunktion (4.4.0, V44-10): Formulare mit der Verwendung „Widerruf“ oder „Kündigung“.
 *
 * Schritt 1 ist die Schaltfläche in der Fußzeile jeder Seite („Vertrag widerrufen“, „Verträge hier kündigen“), Schritt 2 das
 * Formular mit der Bestätigungsschaltfläche; beides ohne Anmeldung. Der Eingang wird immer gespeichert, bekommt eine
 * Vorgangsnummer und wird sofort mit Inhalt, Datum und Uhrzeit bestätigt – auf der Seite und per E-Mail. Die angegebene
 * Bestell- oder Vertragsnummer (Feld-Bedeutung `reference`) verknüpft den Vorgang mit Bestellung und Paket; ob sie gefunden
 * wurde, steht nur im Admin. Ein Abo ändert der Vorgang nicht, das entscheidet ein Mensch.
 *
 * Eingeschaltet ist die Funktion, solange ein Formular dieser Verwendung aktiv ist.
 *
 * @package CMSv2\Core\Services\Forms
 */

declare(strict_types=1);

namespace CMS\Services\Forms;

use CMS\CacheManager;
use CMS\Database;
use CMS\Services\OptionStore;
use CMS\Services\SettingsService;

if (!defined('ABSPATH')) {
    exit;
}

final class FormCases
{
    public const WITHDRAWAL = 'withdrawal';
    public const CANCELLATION = 'cancellation';
    public const TYPES = [self::WITHDRAWAL, self::CANCELLATION];

    /** Abgleich der angegebenen Nummer: E-Mail oder Konto passt, nur die Nummer passt, nur über das Konto, nichts gefunden. */
    public const MATCH_VERIFIED = 'verified';
    public const MATCH_NUMBER = 'number';
    public const MATCH_ACCOUNT = 'account';
    public const MATCH_NONE = 'none';

    /** Einstellung mit den Schlüsseln der aktiven Formulare je Verwendung (autoload, damit die Fußzeile nichts abfragt). */
    private const SETTING = 'case_forms';

    private static bool $linksPrinted = false;

    /**
     * Verwendung eines Formulars oder ''.
     *
     * @param array<string, mixed> $form
     */
    public static function type(array $form): string
    {
        $type = (string) ($form['settings']['case_type'] ?? '');

        return in_array($type, self::TYPES, true) ? $type : '';
    }

    /** Vorgangsnummer aus Art, Eingangsdatum und Nummer des Eingangs, z. B. `W-20261229-15`. */
    public static function number(string $type, int $submissionId, string $createdAt): string
    {
        $time = strtotime($createdAt);

        return match ($type) {
            self::WITHDRAWAL => 'W',
            self::CANCELLATION => 'K',
            default => 'F',
        } . '-' . date('Ymd', $time !== false ? $time : time()) . '-' . $submissionId;
    }

    /** Eingangszeitpunkt mit Sekunden und Zeitzone. */
    public static function receivedAt(string $createdAt, string $locale): string
    {
        $time = strtotime($createdAt);
        $time = $time !== false ? $time : time();

        return $locale === 'en' ? date('Y-m-d H:i:s T', $time) : date('d.m.Y', $time) . ' um ' . date('H:i:s', $time) . ' Uhr (' . date('T', $time) . ')';
    }

    /**
     * Bestellung und Paket zu den Angaben suchen.
     *
     * @param array<string, mixed> $form
     * @param array<string, mixed> $values
     * @return array{type: string, reference: string, match: string, order_id: int, order_number: string, subscription_id: int, plan: string}
     */
    public static function link(array $form, array $values, int $userId, string $userEmail): array
    {
        $field = FormFieldTypes::fieldByRole($form['fields'] ?? [], 'reference');
        $reference = $field !== null && is_scalar($values[$field['name']] ?? null) ? mb_substr(trim((string) $values[$field['name']]), 0, 64) : '';
        $case = ['type' => self::type($form), 'reference' => $reference, 'match' => self::MATCH_NONE, 'order_id' => 0, 'order_number' => '', 'subscription_id' => 0, 'plan' => ''];

        try {
            $db = Database::instance();
            $prefix = $db->getPrefix();
            $planId = 0;
            $ownerId = 0;
            $order = $reference !== '' ? $db->get_row(
                "SELECT id, order_number, user_id, plan_id, customer_email, email FROM {$prefix}orders WHERE order_number = ? LIMIT 1",
                [ltrim($reference, '# ')]
            ) : null;
            if ($order) {
                $emails = array_filter(array_map(static fn (string $email): string => strtolower(trim($email)), [(string) $order->customer_email, (string) $order->email]));
                $given = array_filter([strtolower(FormSubmissionService::summary($form['fields'] ?? [], $values)['sender_email']), strtolower($userEmail)]);
                $owned = $userId > 0 && (int) $order->user_id === $userId;
                $case['match'] = $owned || array_intersect($emails, $given) !== [] ? self::MATCH_VERIFIED : self::MATCH_NUMBER;
                $case['order_id'] = (int) $order->id;
                $case['order_number'] = (string) $order->order_number;
                $planId = (int) $order->plan_id;
                $ownerId = (int) $order->user_id;
            } elseif ($userId > 0) {
                $ownerId = $userId;
            }
            if ($ownerId > 0) {
                $subscription = $db->get_row(
                    "SELECT s.id, p.name FROM {$prefix}user_subscriptions s LEFT JOIN {$prefix}subscription_plans p ON p.id = s.plan_id
                      WHERE s.user_id = ?" . ($planId > 0 ? ' AND s.plan_id = ?' : '') . "
                      ORDER BY (s.status IN ('active', 'trial', 'suspended')) DESC, s.id DESC LIMIT 1",
                    $planId > 0 ? [$ownerId, $planId] : [$ownerId]
                );
                if ($subscription) {
                    $case['subscription_id'] = (int) $subscription->id;
                    $case['plan'] = (string) $subscription->name;
                    if ($case['match'] === self::MATCH_NONE) {
                        $case['match'] = self::MATCH_ACCOUNT;
                    }
                }
            }
        } catch (\Throwable) {
            // Der Vorgang zählt auch ohne Verknüpfung.
        }

        return $case;
    }

    /**
     * Eingangsbestätigung als Text: Vorgangsnummer, Zeitpunkt und Inhalt der Erklärung.
     */
    public static function receipt(string $type, string $number, string $receivedAt, string $fields, string $locale): string
    {
        return FormI18n::t('forms.case.' . $type . '.receipt', $locale) . "\n\n"
            . FormI18n::t('forms.case.number', $locale) . ': ' . $number . "\n"
            . FormI18n::t('forms.case.received', $locale) . ': ' . $receivedAt . "\n\n"
            . $fields;
    }

    /**
     * Schaltflächen der eingeschalteten Funktionen.
     *
     * @return list<array{type: string, label: string, url: string}>
     */
    public static function links(string $locale): array
    {
        $links = [];
        foreach (self::activeForms() as $type => $key) {
            $links[] = [
                'type' => $type,
                'label' => FormI18n::t('forms.case.' . $type . '.link', $locale),
                'url' => (defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : '') . FormFrontendController::formPath($key, $locale),
            ];
        }

        return $links;
    }

    /** Links für die Fußzeile eines Themes; danach entfällt die Ausgabe am Seitenende. */
    public static function linksHtml(?string $locale = null, string $class = ''): string
    {
        self::$linksPrinted = true;
        $html = '';
        foreach (self::links($locale ?? FormI18n::requestLocale()) as $link) {
            $html .= '<a href="' . FormRenderer::esc($link['url']) . '"' . ($class !== '' ? ' class="' . FormRenderer::esc($class) . '"' : '') . '>' . FormRenderer::esc($link['label']) . '</a>';
        }

        return $html;
    }

    /** Themes ohne eigene Ausgabe: Die Schaltflächen müssen trotzdem auf jeder Seite stehen (Hook `body_end`). */
    public static function printFallbackLinks(): void
    {
        if (self::$linksPrinted) {
            return;
        }
        $links = self::linksHtml();
        if ($links !== '') {
            echo '<style ' . \CMS\Security::instance()->nonceAttr() . '>.cms-case-links{display:flex;flex-wrap:wrap;justify-content:center;gap:1rem;padding:1rem}</style>'
                . '<nav class="cms-case-links" aria-label="' . FormRenderer::esc(FormI18n::t('forms.case.nav', FormI18n::requestLocale())) . '">' . $links . '</nav>';
        }
    }

    /** @return array<string, string> Verwendung => Formularschlüssel */
    public static function activeForms(): array
    {
        try {
            $stored = SettingsService::getInstance()->get(FormSettings::GROUP, self::SETTING, []);
        } catch (\Throwable) {
            return [];
        }

        return array_filter(
            array_intersect_key(is_array($stored) ? $stored : [], array_flip(self::TYPES)),
            static fn (mixed $key): bool => is_string($key) && preg_match(FormService::KEY_PATTERN, $key) === 1
        );
    }

    /** Nach jeder Änderung an Formularen: Zuordnung neu bestimmen und bei Änderung zwischengespeicherte Seiten verwerfen. */
    public static function sync(): void
    {
        $active = [];
        foreach (FormService::getInstance()->list(['status' => FormService::STATUS_ACTIVE], 0, 500) as $form) {
            $type = self::type($form);
            $id = (int) $form['id'];
            // Bei mehreren gilt das älteste.
            if ($type !== '' && (!isset($active[$type]) || $id < $active[$type][0])) {
                $active[$type] = [$id, (string) $form['form_key']];
            }
        }
        $active = array_map(static fn (array $entry): string => $entry[1], $active);
        ksort($active);
        $current = self::activeForms();
        ksort($current);
        if ($active === $current) {
            return;
        }
        SettingsService::getInstance()->set(FormSettings::GROUP, self::SETTING, $active, false, 1);
        OptionStore::getInstance()->flush();
        try {
            CacheManager::instance()->clearAll();
        } catch (\Throwable) {
            // Ohne Leerung laufen zwischengespeicherte Seiten regulär ab.
        }
    }
}
