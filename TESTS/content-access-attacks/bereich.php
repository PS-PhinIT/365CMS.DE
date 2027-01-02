<?php
/** Bereichsregeln zusammen mit Zugriffs- und Blockregeln: nur eine Sprache, fremder Bereich, Übersetzung, Papierkorb. */

declare(strict_types=1);

T::run('S461-43 Wer nur Französisch pflegt, ändert den Zugriff des ganzen Inhalts nicht', static function () use ($r, $p, $schreiben): void {
    $p->leeren();
    $mild = $p->anlegen('Mild');
    $streng = $p->anlegen('Streng', ['roles' => ['editor']]);
    if (!isset($r->id['franz'])) {
        $r->konto('franz', 'nurfranz', [...$schreiben, 'posts.publish', 'pages.publish']);
    }
    foreach (['post', 'page'] as $typ) {
        $r->einfuegen('role_content_rules', ['role' => 'nurfranz', 'content_type' => $typ, 'name' => 'Nur Französisch', 'category_mode' => 'all', 'actions' => 'view,edit,publish', 'locales_json' => '["fr"]', 'created_at' => '2027-01-01 10:00:00', 'updated_at' => '2027-01-01 10:00:00']);
    }
    $p->merker();
    foreach (['post' => ['/admin/posts', 'postForm'], 'page' => ['/admin/pages', 'pageForm']] as $art => [$seite, $formular]) {
        foreach (['gelockert' => [$streng, '0'], 'verschärft' => [null, (string) $streng]] as $was => [$vorher, $wahl]) {
            $id = $p->inhalt($art, 'admin', null, $vorher);
            $antwort = $p->senden('franz', "{$seite}?action=edit&id={$id}", $formular, ['access_rule' => $wahl]);
            T::same($vorher, $p->regelVon($art, $id), "{$art}, Editor: nicht {$was}, " . mb_substr(preg_replace('/\s+/u', ' ', strip_tags(Rollenpflege::dokument($antwort['status'] >= 300 && $antwort['status'] < 400 ? $r->holen('franz', $antwort['location'])['body'] : $antwort['body'])->querySelector('.alert')?->textContent ?? '')), 0, 200));
            $aus = $r->php('require_once ' . var_export(dirname(__DIR__) . '/content-access/helfer.php', true) . "; CMS\\Bootstrap::instance(); Zugriff::als({$r->id['franz']}); echo '@@', json_encode(CMS\\Services\\Access\\AccessChange::assignMany('{$art}', [{$id}], {$wahl}, {$r->id['franz']}), JSON_UNESCAPED_UNICODE), '@@';");
            T::same($vorher, $p->regelVon($art, $id), "{$art}, Sammelaktion: nicht {$was}, " . (explode('@@', $aus)[1] ?? $aus));
        }
    }
});

T::run('S461-43 Blockregel einer Sprachfassung, Karte „Zugriff“ bei nur einer Sprache', static function () use ($r, $p, $text): void {
    $regel = (int) $r->wert("SELECT id FROM cms_access_rules WHERE name = 'Streng'");
    $id = $p->inhalt('post', 'admin', null, $regel, ['content' => $text($regel)]);
    $aus = $r->php('require_once ' . var_export(dirname(__DIR__) . '/content-access/helfer.php', true) . "; CMS\\Bootstrap::instance(); update_option('content_additional_locales', '[\"fr\"]');
        \$dienst = CMS\\Services\\Content\\Translation\\TranslationEditorService::getInstance();
        CMS\\Services\\Content\\Translation\\TranslationRepository::getInstance()->save('post', {$id}, 'fr', ['title' => 'Titre', 'content' => " . var_export($text($regel), true) . ", 'status' => 'published', 'method' => 'manual']);
        Zugriff::als({$r->id['franz']});
        \$karte = CMS\\Services\\Access\\AccessEditor::card('post', {$id}, {$r->id['franz']});
        \$sprache = CMS\\Services\\Access\\BlockRules::refusal(CMS\\Services\\Content\\Access\\RightsSubject::load('post', {$id}), true, ['content' => " . var_export($text($regel), true) . "], ['content' => " . var_export($text(null), true) . "], {$r->id['franz']}, 'fr');
        \$deutsch = CMS\\Services\\Access\\BlockRules::refusal(CMS\\Services\\Content\\Access\\RightsSubject::load('post', {$id}), true, ['content' => " . var_export($text($regel), true) . "], ['content' => " . var_export($text(null), true) . "], {$r->id['franz']});
        echo '@@', json_encode([array_values(array_diff(array_map(strval(...), array_keys(\$karte['options'])), \$karte['blocked'])), \$sprache, \$deutsch['code'] ?? null]), '@@';");
    T::same([[(string) $regel], null, 'access_loosening'], json_decode(explode('@@', $aus)[1] ?? '', true) ?? $aus, 'Karte lässt nur die geltende Regel wählbar; der französische Text gehört franz, der deutsche nicht');
});

T::run('S461-15 S461-45 Blockregel und Bereich auf der Website, im Papierkorb und beim Zurückholen', static function () use ($r, $p, $text, $news, $technik, $bereich): void {
    $p->leeren();
    $regel = $p->anlegen('Nur Redaktion', ['roles' => ['editor']]);
    $bereich();
    $sieht = static fn (string $konto, int $id): array => array_map(static fn (string $wort): bool => str_contains($r->holen($konto, '/blog/' . $r->wert('SELECT slug FROM cms_posts WHERE id = ?', [$id]))['body'], $wort), ['Freier Absatz', 'Geheimer Absatz']);
    [$drin, $draussen] = [$p->inhalt('post', 'admin', $news, null, ['content' => $text($regel)]), $p->inhalt('post', 'admin', $technik, null, ['content' => $text($regel)])];
    T::same([[true, false], [true, false], [true, true], [true, false], [true, true]], [$sieht('', $drin), $sieht('otto', $drin), $sieht('nina', $drin), $sieht('nina', $draussen), $sieht('admin', $draussen)], 'Gast, Mitglied, Ressort im Bereich, Ressort außerhalb, Administrator');
    [$zu, $fremd] = [$p->inhalt('post', 'admin', $news, $regel, ['status' => 'trash', 'content' => $text($regel)]), $p->inhalt('post', 'admin', $technik, $regel, ['status' => 'trash'])];
    $token = preg_match('/name="csrf_token" value="([^"]+)"/', $r->holen('nina', '/admin/posts?status=trash')['body'], $m) === 1 ? html_entity_decode($m[1]) : '';
    $r->holen('nina', '/admin/posts', ['_action' => 'bulk', 'action' => 'bulk', 'bulk_action' => 'set_access', 'access_rule' => '0', 'ids[0]' => (string) $zu, 'ids[1]' => (string) $fremd, 'csrf_token' => $token]);
    T::same([$regel, $regel], [$p->regelVon('post', $zu), $p->regelVon('post', $fremd)], 'Sammelaktion ändert im Papierkorb keinen Zugriff');
    $token = preg_match('/name="csrf_token" value="([^"]+)"/', $r->holen('nina', '/admin/posts?status=trash')['body'], $m) === 1 ? html_entity_decode($m[1]) : '';
    $r->holen('nina', '/admin/posts', ['_action' => 'bulk', 'action' => 'bulk', 'bulk_action' => 'restore', 'ids[0]' => (string) $zu, 'ids[1]' => (string) $fremd, 'csrf_token' => $token]);
    T::same([true, 'trash', $regel, 1], [$r->wert('SELECT status FROM cms_posts WHERE id = ?', [$zu]) !== 'trash', $r->wert('SELECT status FROM cms_posts WHERE id = ?', [$fremd]), $p->regelVon('post', $zu), substr_count((string) $r->wert('SELECT content FROM cms_posts WHERE id = ?', [$zu]), 'cmsAccess')], 'Zurückholen: nur im Bereich, Regel und Blockregel bleiben');
});

T::run('S461-17 S461-19 Hinweis bei wiederverwendbaren Blöcken, Protokoll nur für Administratoren', static function () use ($r): void {
    $hinweis = static fn (string $rolle): bool => str_contains(html_entity_decode($r->holen('admin', '/admin/roles?tab=areas&role=' . $rolle)['body']), 'Das wirkt auch auf Inhalte außerhalb ihrer Bereiche.');
    $mit = $hinweis('ressort');
    $r->site->grant('ressort', 'blocks.reusable', false);
    T::same([true, false, false], [$mit, $hinweis('ressort'), $hinweis('redaktion_a')], 'mit Regel und Recht, ohne das Recht, ohne Regel');
    $r->site->grant('ressort', 'blocks.reusable');
    foreach (['/admin/security-audit', '/admin/roles?tab=areas&role=ressort'] as $weg) {
        T::same([false, false, false], array_map(static fn (string $konto): bool => $r->holen($konto, $weg)['status'] === 200, ['regina', 'nina', 'otto']), $weg . ': kein Zugang');
    }
});
