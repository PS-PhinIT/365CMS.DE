<?php
declare(strict_types=1);

namespace CMS\Services\Alerts;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Zustellweg für Alarme (4.3.0, W3.1): Admin-Hinweis, Webhook, Mail (`Channels\*`, W3.2). Der `AlertService` ruft die Kanäle in
 * fester Reihenfolge; ein Fehler (false oder Ausnahme) stoppt die übrigen nicht. Der Kanal `mail` (Name
 * `AlertService::MAIL_CHANNEL`) zählt gegen das stündliche Mail-Budget.
 */
interface AlertChannel
{
    /** Kurzer Name (`admin_notice`, `webhook`, `mail`), landet in `alert_state.last_channels`. */
    public function name(): string;

    /** Ob der Kanal diese Zustellung übernimmt (Mindestschwere, ausgeschlossene Quellen, Entwarnungen). */
    public function wants(AlertDelivery $delivery, AlertSettings $settings): bool;

    /** Stellt zu; false oder eine Ausnahme gelten als gescheitert. */
    public function deliver(AlertDelivery $delivery, AlertSettings $settings): bool;
}
