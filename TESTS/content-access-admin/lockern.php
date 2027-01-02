<?php
/** Teil von content-access-admin: Lockern und Verschärfen ohne Pflicht, mit zweiter Person und mit Freigabestufen (T461-83, T461-86, T461-101, K461-41). */

declare(strict_types=1);

$r->konto('vera', 'redaktion_c', [...$schreiben, 'posts.publish', 'pages.publish', 'content_access.manage']);

T::run('Editor: je ohne Pflicht, mit Pflicht, mit Stufen (T461-83)', static function () use ($r, $p, $speichern, $karte, $paket): void {
    foreach (['', 'zweite', 'stufen'] as $freigabe) {
        $p->leeren();
        $regel = $p->anlegen('Nur Premium', ['plans' => [(string) $paket]]);
        $p->freigabe($freigabe);
        $name = $freigabe ?: 'ohne Pflicht';
        // Konto => darf den fremden Inhalt lockern; manage_content_projekt schließt das Veröffentlichen ein.
        $darf = ['simon' => ['projekt' => $freigabe !== 'stufen'], 'petra' => array_fill_keys(['post', 'page', 'projekt'], $freigabe !== 'stufen'), 'vera' => array_fill_keys(['post', 'page', 'projekt'], true)];
        foreach ($darf as $konto => $arten) {
            foreach (['post', 'page', 'projekt'] as $art) {
                $frei = $arten[$art] ?? false;
                $id = $p->inhalt($art, 'admin', null, $regel);
                $text = $karte($konto, $art, $id);
                T::same(!$frei, str_contains($text, 'Du kannst den Zugriff nur strenger machen.') || str_contains($text, 'Strenger machen kannst du den Zugriff.'), "{$name}, {$konto}, {$art}: Karte sagt, was geht");
                $antwort = $speichern($konto, $art, $id, ['access_rule' => '0']);
                T::same($frei ? 0 : $regel, $p->regelVon($art, $id), "{$name}, {$konto}, {$art}: lockern", $p->folge($konto, $antwort));
                if (!$frei) {
                    Rollenpflege::enthaelt($p->folge($konto, $antwort), $freigabe === 'stufen' ? 'Bei Freigabestufen macht nur' : 'Dafür brauchst du das Recht', "{$name}, {$konto}, {$art}: Grund genannt");
                }
                $offen = $p->inhalt($art, 'admin');
                $speichern($konto, $art, $offen, ['access_rule' => (string) $regel]);
                T::same($regel, $p->regelVon($art, $offen), "{$name}, {$konto}, {$art}: verschärfen geht immer und sofort");
            }
        }
        // Neuer Inhalt öffentlich trotz Vorgabe.
        $r->php("CMS\\Services\\Access\\AccessRuleRepository::getInstance()->setTypeDefault('post', {$regel}, 1);");
        $antwort = $speichern('simon', 'post', 0, ['title' => 'Neu', 'slug' => 'z-neu-offen', 'status' => 'draft', 'access_rule' => '0']);
        T::same(0, (int) $r->wert("SELECT COUNT(*) FROM cms_posts WHERE slug = 'z-neu-offen'"), "{$name}: neuer Beitrag offen trotz Vorgabe nicht angelegt");
        Rollenpflege::enthaelt($antwort['body'], 'z-neu-offen', "{$name}: Eingaben bleiben stehen");
    }
    $p->freigabe('');
});

T::run('Kategorie, Arbeitsfassung, Paket, Sammelaktion, Import (T461-101)', static function () use ($r, $p): void {
    foreach (['', 'zweite', 'stufen'] as $freigabe) {
        $p->leeren();
        $p->freigabe($freigabe);
        $ausgabe = $r->php('define("ZUGRIFF_FREIGABE", "' . $freigabe . '"); require ' . var_export(__DIR__ . '/wege.php', true) . ';');
        $ergebnisse = json_decode(explode('@@', $ausgabe)[1] ?? '', true);
        T::check(is_array($ergebnisse) && count($ergebnisse) > 20, ($freigabe ?: 'ohne Pflicht') . ': Ablauf vollständig', substr($ausgabe, 0, 1500));
        foreach ($ergebnisse ?: [] as [$abschnitt, $ok, $text, $detail]) {
            T::check($ok, ($freigabe ?: 'ohne Pflicht') . ", {$abschnitt}: {$text}", $detail);
        }
    }
    $p->freigabe('');
});
