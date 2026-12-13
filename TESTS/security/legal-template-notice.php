<?php
/**
 * Audit 4.2.0 (AP-17, Punkt 17.5): Der Prüfhinweis über jeder generierten Rechtstext-Seite muss für alle Bezeichnungen
 * grammatisch stimmen. Vorher stand „Dieses Datenschutzerklärung wurde …“ und „Dieses Widerrufsbelehrung wurde …“
 * auf den veröffentlichten Seiten, weil das Demonstrativpronomen fest auf das Neutrum gesetzt war.
 * Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

T::run('AP-17 / 17.5: Prüfhinweis der Rechtstext-Vorlagen ist für jede Bezeichnung grammatisch korrekt', static function (): void {
    require_once ABSPATH . 'admin/modules/legal/LegalSitesModule.php';
    $class = new ReflectionClass(\LegalSitesModule::class);
    $module = $class->newInstanceWithoutConstructor();
    $notice = $class->getMethod('buildTemplateNotice');

    $source = (string) file_get_contents(ABSPATH . 'admin/modules/legal/LegalSitesModule.php');
    preg_match_all("/buildTemplateNotice\\(\\\$profile, '([^']+)'\\)/", $source, $m);
    $labels = array_values(array_unique($m[1]));
    T::check(count($labels) >= 5, 'alle Aufrufe gefunden: ' . implode(', ', $labels));

    foreach ($labels as $label) {
        $html = (string) $notice->invoke($module, ['legal_template_profile' => 'dach_de'], $label);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8');
        T::check(str_contains($text, $label), $label . ': Bezeichnung steht im Hinweis');
        T::check(!preg_match('/\bDieses\s+(Datenschutzerklärung|Widerrufsbelehrung|Widerrufs-Hinweis)\b/u', $text), $label . ': kein „Dieses“ vor einem Femininum oder Maskulinum');
        T::check(str_contains($text, 'Die Vorlage „' . $label . '“ wurde') && str_contains($text, 'Sie ist ein überprüfbares Grundgerüst'), $label . ': Hinweis mit festem Genus formuliert');
        T::check(str_contains($text, 'ersetzt keine individuelle rechtliche Beratung'), $label . ': Haftungshinweis bleibt erhalten');
    }
});
