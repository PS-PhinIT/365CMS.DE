<?php
/** Teil von content-releases, läuft in der Testinstallation: jede Zeile der Prüftabelle und die Sperre für einzelnes Veröffentlichen (T451-53, T451-54). */

declare(strict_types=1);

use CMS\Hooks;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\EditLockService;
use CMS\Services\Content\Releases\ReleasePreflight;
use CMS\Services\Content\Translation\TranslationEditorService;
use CMS\Services\Content\Translation\TranslationRepository;
use CMS\Services\Content\Types\ContentEntryService;
use CMS\Services\ContentTypes\ImportContext;
use CMS\Services\EditorialCalendarService;
use CMS\Services\Exchange\ContentEntryExchangeProvider;
use CMS\Services\Exchange\ContentRowExchangeProvider;
use CMS\Services\RedirectService;

require __DIR__ . '/helfer.php';

$db = Fassung::db();
(new ReflectionProperty(Fassung::class, 'nummer'))->setValue(null, 20000);
// Legt beim ersten Aufruf die mitgelieferten Kategorien an.
new PostsModule();
Pakete::hoere();
$entwurf = static fn (string $art = 'post', array $anders = []): DraftKey => Fassung::inhalt($art, $anders + ['status' => 'draft']);
/** @param list<string> $soll */
$erwarte = static function (array $soll, int $id, string $text, string $konto = 'admin'): void {
    Fassung::gleich($soll, Pakete::gruende($id, $konto), $text);
    $sperrt = array_filter($soll, static fn (string $grund): bool => !str_starts_with($grund, 'hinweis:')) !== [];
    if ($sperrt) {
        $antwort = Pakete::veroeffentliche($id, $konto);
        Fassung::gleich([false, 'blocked', 'draft', 0], [$antwort['success'], $antwort['code'], Pakete::status($id), Pakete::dienst()->find($id)['attempts']], "{$text}: abgelehnt, bleibt Entwurf");
    }
    Fassung::als('admin');
};

Fassung::teil('T451-53 Prüfung: Inhalt und Rechte', static function () use ($db, $entwurf, $erwarte): void {
    $erwarte(['paket:empty'], Pakete::paket([]), 'leeres Paket');
    $weg = $entwurf();
    $id = Pakete::paket([$weg, $entwurf()]);
    $db->execute('DELETE FROM cms_posts WHERE id = ?', [$weg->id]);
    $erwarte(['block:missing'], $id, 'gelöscht');
    $papierkorb = $entwurf('page');
    $id = Pakete::paket([$papierkorb]);
    (new PagesModule())->bulkAction('trash', [$papierkorb->id]);
    $erwarte(['block:missing'], $id, 'im Papierkorb');
    $erwarte(['block:nothing'], Pakete::paket([Fassung::inhalt('post')]), 'veröffentlicht ohne Arbeitsfassung');
    $erwarte(['block:nothing'], Pakete::paket([Fassung::inhalt('post/fr')]), 'veröffentlichte Sprachfassung ohne Arbeitsfassung');
    foreach (['post', 'page', 'content_entry', 'post/fr'] as $art) {
        $erwarte(['block:right'], Pakete::paket([$entwurf($art)]), "{$art}: ohne Recht zum Veröffentlichen", 'autor');
        $erwarte(['block:right'], Pakete::paket([Pakete::fassung(Fassung::inhalt($art), 'Neu')]), "{$art}: Arbeitsfassung ohne Recht", 'autor');
        $erwarte(['block:right'], Pakete::paket([Fassung::inhalt($art)], 'unpublish'), "{$art}: Zurückziehen ohne Recht", 'autor');
    }
    $erwarte(['block:right'], Pakete::paket([Stufen::fassung(Fassung::inhalt('post'), ['title' => 'Eingereicht'])]), 'eingereichte Arbeitsfassung, ohne Recht', 'autor');
    Fassung::gleich([false, 'source_forbidden'], (static function () use ($entwurf): array {
        $antwort = CMS\Services\Content\ChangeSource::during(CMS\Services\Content\ChangeSource::AI, static fn (): array => Pakete::veroeffentliche(Pakete::paket([$entwurf()])));

        return [$antwort['success'], $antwort['code']];
    })(), 'KI veröffentlicht kein Paket');
});

Fassung::teil('T451-53 Prüfung: Angaben und Termine', static function () use ($db, $entwurf, $erwarte): void {
    $morgen = date('Y-m-d H:i:s', strtotime('+1 day'));
    $erwarte(['block:date'], Pakete::paket([$entwurf('post', ['published_at' => $morgen])]), 'eigener Termin am Entwurf');
    $erwarte(['block:date'], Pakete::paket([Fassung::inhalt('post', ['published_at' => $morgen])], 'unpublish'), 'eigener Termin am geplanten Beitrag');
    $erwarte(['block:invalid'], Pakete::paket([$entwurf('post', ['featured_image' => '', 'meta_description' => ''])]), 'Checkliste unvollständig');
    $erwarte(['block:invalid'], Pakete::paket([$entwurf('page', ['expires_at' => '2024-01-01 00:00:00'])]), 'Ablaufdatum vorbei');
    $ablauf = Pakete::fassung(Fassung::inhalt('page', ['expires_at' => $morgen]), 'Läuft ab');
    $id = Pakete::paket([$ablauf]);
    Fassung::gleich([], Pakete::gruende($id), 'Ablauf morgen: heute kein Grund');
    Fassung::gleich(['invalid'], array_column(Pakete::dienst()->check($id, 1, null, strtotime('+2 days'))['items'][Pakete::dienst()->items($id)[0]['id']]['blocks'], 'code'), 'läuft vor dem Termin des Pakets ab');
    $leer = Fassung::inhalt('post/fr', ['status' => 'draft', 'content' => '']);
    $erwarte(['block:invalid'], Pakete::paket([$leer]), 'Sprachfassung ohne Text');
});

Fassung::teil('T451-53 Prüfung: Konflikte und Freigabe', static function () use ($db, $erwarte): void {
    $beitrag = Pakete::fassung(Fassung::inhalt('post'), 'Meine Fassung');
    $id = Pakete::paket([$beitrag]);
    Fassung::gleich([], Pakete::gruende($id), 'ohne Konflikt bereit');
    $db->execute("UPDATE cms_posts SET title = 'Dazwischen' WHERE id = ?", [$beitrag->id]);
    $erwarte(['block:conflict'], $id, 'veröffentlichter Stand geändert, gleiches Feld');
    update_option('setting_content_review_second_person', '1');
    $bernd = Fassung::als('bernd');
    foreach (['post', 'page', 'content_entry'] as $art) {
        $eigener = Fassung::inhalt($art, ['status' => 'draft', 'author_id' => $bernd]);
        Fassung::als('admin');
        $id = Pakete::paket([$eigener]);
        $erwarte(['block:right'], $id, "{$art}: Vier-Augen-Prinzip, eigener Inhalt", 'bernd');
    }
    Fassung::pruefe(str_contains((string) json_encode(Pakete::veroeffentliche($id, 'bernd'), JSON_UNESCAPED_UNICODE), 'zweite Person'), 'die Meldung sagt es');
    Fassung::als('admin');
    Fassung::gleich([], Pakete::gruende($id), 'eine zweite Person darf');
    update_option('setting_content_review_second_person', '0');
    $typ = Stufen::eingereicht('post');
    Fassung::als('admin');
    $id = Pakete::paket([$typ]);
    Stufen::richteEin(Stufen::EINE, 'post');
    $erwarte(['block:approval'], $id, 'Freigabe fehlt');
    Stufen::richteEin([], 'post');
});

Fassung::teil('T451-53 Prüfung: Adressen', static function () use ($entwurf, $erwarte, $db): void {
    $a = Fassung::inhalt('post', ['slug' => 'tausch-a']);
    $b = Fassung::inhalt('post', ['slug' => 'tausch-b']);
    $dienst = ContentDraftService::getInstance();
    $admin = Fassung::als('admin');
    $dienst->save($a, ['slug' => 'doppelt'], $admin);
    $dienst->save($b, ['slug' => 'doppelt'], $admin);
    $erwarte(['block:slug', 'block:slug'], Pakete::paket([$a, $b]), 'zweimal dieselbe neue Adresse');
    $c = Fassung::inhalt('post', ['slug' => 'platz-c', 'slug_en' => '']);
    $d = Fassung::inhalt('post', ['slug' => 'platz-d', 'slug_en' => '']);
    $dienst->save($d, ['slug' => 'frei-d'], $admin);
    $neu = $dienst->save($c, ['slug' => 'platz-d'], $admin);
    if ($neu['success']) {
        Fassung::pruefe(in_array('block:slug', Pakete::gruende(Pakete::paket([$c, $d])), true), 'Adresse gehört noch einem Inhalt des Pakets');
    } else {
        // Der Editor lehnt eine belegte Adresse schon beim Speichern ab; die Fassung bekommt sie deshalb am Dienst vorbei.
        $dienst->save($c, ['slug' => 'frei-c'], $admin);
        $zeile = Fassung::fassung($c);
        $db->execute('UPDATE cms_content_drafts SET fields_json = REPLACE(fields_json, ?, ?) WHERE id = ?', ['frei-c', 'platz-d', $zeile['id']]);
        $gruende = Pakete::gruende($id = Pakete::paket([$c, $d]));
        Fassung::pruefe(in_array('block:slug', $gruende, true), 'Adresse gehört noch einem Inhalt des Pakets', $gruende);
        Fassung::pruefe(!Pakete::veroeffentliche($id)['success'], 'Tausch abgelehnt');
    }
    // Deutsch und Englisch teilen sich eine Liste, deutsche Adressen gelten auch in weiteren Sprachen.
    foreach (['post', 'page', 'content_entry', 'post/fr'] as $n => $art) {
        $e = Fassung::inhalt($art === 'post/fr' ? 'post' : $art);
        $f = Fassung::inhalt($art);
        $gespeichert = [$dienst->save($e, ['slug' => "kreuz-{$n}"], $admin)['success'], $dienst->save($f, [$f->locale !== '' ? 'slug' : 'slug_en' => "kreuz-{$n}"], $admin, '')['success']];
        Fassung::gleich([true, true], $gespeichert, "{$art}: beide Fassungen gespeichert");
        $erwarte(['block:slug', 'block:slug'], Pakete::paket([$e, $f]), "{$art}: Adresse in zwei Sprachen an zwei Inhalte vergeben");
    }
    $eigen = Fassung::inhalt('post/fr');
    $dienst->save(new DraftKey('post', $eigen->id), ['slug' => 'selbst'], $admin);
    $dienst->save($eigen, ['slug' => 'selbst'], $admin);
    Fassung::gleich([], Pakete::gruende(Pakete::paket([new DraftKey('post', $eigen->id), $eigen])), 'derselbe Inhalt darf sie in zwei Sprachen verwenden');
    $ziel = $entwurf('page', ['slug' => 'umgeleitet']);
    $id = Pakete::paket([$ziel]);
    Fassung::gleich([], Pakete::gruende($id), 'ohne Weiterleitung bereit');
    RedirectService::getInstance()->saveRedirect(['source_path' => '/umgeleitet', 'target_url' => '/woanders', 'redirect_type' => 301, 'is_active' => 1]);
    $erwarte(['block:slug'], $id, 'Weiterleitung auf der neuen Adresse');
});

Fassung::teil('T451-53 Prüfung: Tabellen und Plugins', static function () use ($db, $entwurf, $erwarte): void {
    $id = Pakete::paket([$entwurf('page')]);
    $db->getPdo()->exec('ALTER TABLE cms_page_revisions ENGINE = MyISAM');
    $erwarte(['paket:engine'], $id, 'Tabelle ohne InnoDB');
    $db->getPdo()->exec('ALTER TABLE cms_page_revisions ENGINE = InnoDB');
    $antwort = null;
    Hooks::addFilter(ReleasePreflight::FILTER, static function (mixed $gruende, mixed $inhalte) use (&$antwort): mixed {
        return match (true) {
            $antwort === null => $gruende,
            $antwort === 'Fehler' => throw new RuntimeException('kaputt'),
            default => [...(array) $gruende, ['item' => $antwort === 'Eintrag' ? $inhalte[0]['item'] : 0, 'text' => '<b>Shop</b> ist noch nicht bereit.'], 'Unsinn', ['item' => 7]],
        };
    });
    $antwort = 'Eintrag';
    $erwarte(['block:plugin'], $id, 'Plugin nennt einen Grund am Eintrag');
    $antwort = 'Paket';
    $erwarte(['paket:plugin'], $id, 'Plugin nennt einen Grund am Paket');
    Fassung::gleich('Shop ist noch nicht bereit.', Pakete::dienst()->check($id, 1)['general'][0]['text'], 'Text ohne Auszeichnung');
    $antwort = 'Fehler';
    $erwarte(['paket:plugin'], $id, 'kaputtes Plugin sperrt');
    $antwort = null;
    Fassung::gleich([], Pakete::gruende($id), 'danach wieder bereit');
});

Fassung::teil('T451-53 Hinweise sperren nicht', static function () use ($entwurf): void {
    $verlinkt = static fn (string $adresse): string => (string) json_encode(['time' => 1, 'version' => '2.31.0', 'blocks' => [['id' => 'linkblock1', 'type' => 'paragraph', 'data' => ['text' => "Siehe <a href=\"{$adresse}\">dort</a>."]]]], JSON_UNESCAPED_SLASHES);
    $bearbeitet = $entwurf();
    EditLockService::getInstance()->acquire('post', $bearbeitet->id, Fassung::als('bernd'));
    Fassung::als('admin');
    $ziel = $entwurf('page', ['slug' => 'noch-nicht-da']);
    $abschied = Fassung::inhalt('page', ['slug' => 'verschwindet']);
    $a = $entwurf('page', ['content' => $verlinkt('/noch-nicht-da')]);
    $b = $entwurf('page', ['content' => $verlinkt('/verschwindet')]);
    $id = Pakete::paket([$bearbeitet, $a, $b]);
    Fassung::gleich(['hinweis:editing', 'hinweis:link'], Pakete::gruende($id), 'wird bearbeitet, Link auf einen Entwurf');
    Pakete::nimm($id, [$ziel]);
    Pakete::nimm($id, [$abschied], 'unpublish');
    Fassung::gleich(['hinweis:editing', 'hinweis:link'], Pakete::gruende($id), 'Ziel erscheint mit, ein anderes verschwindet');
    Fassung::pruefe(Pakete::veroeffentliche($id)['success'], 'trotzdem veröffentlicht');
});

Fassung::teil('T451-53 Zwischen Prüfung und Transaktion entstanden', static function () use ($db, $entwurf): void {
    GestoertesPdo::setzeEin();
    $andere = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME, DB_USER, DB_PASS);
    $faelle = [
        'Papierkorb' => [static fn (): DraftKey => $entwurf(), static fn (DraftKey $key): string => "UPDATE cms_posts SET status = 'trash' WHERE id = {$key->id}"],
        'eigener Termin' => [static fn (): DraftKey => $entwurf(), static fn (DraftKey $key): string => "UPDATE cms_posts SET published_at = '2099-01-01 00:00:00' WHERE id = {$key->id}"],
        'Konflikt' => [static fn (): DraftKey => Pakete::fassung(Fassung::inhalt('page'), 'Meine'), static fn (DraftKey $key): string => "UPDATE cms_pages SET title = 'Fremd' WHERE id = {$key->id}"],
    ];
    foreach ($faelle as $fall => [$neu, $sql]) {
        $key = $neu();
        $mit = $entwurf('page');
        $id = Pakete::paket([$mit, $key]);
        $mal = 0;
        // Die erste Anweisung der Transaktion sperrt das Paket; die Prüfung davor ist gelaufen.
        GestoertesPdo::$vor = static function (GestoertesPdo $pdo, string $anweisung) use ($andere, $sql, $key, &$mal): void {
            if ($mal === 0 && str_contains($anweisung, 'content_releases') && str_contains($anweisung, 'FOR UPDATE')) {
                $mal++;
                $andere->exec($sql($key));
            }
        };
        $antwort = Pakete::veroeffentliche($id);
        GestoertesPdo::$vor = null;
        Fassung::gleich([1, false, 'failed', 'draft'], [$mal, $antwort['success'], Pakete::status($id), Pakete::zeile($mit)['status']], "{$fall}: nichts veröffentlicht");
        Fassung::pruefe($antwort['details'] !== [] && str_contains($antwort['details'][0], '„'), "{$fall}: der Grund steht dabei", $antwort['details']);
    }
});

Fassung::teil('T451-54 Einzeln gesperrt', static function () use ($entwurf, $db): void {
    $admin = Fassung::als('admin');
    $muss = static function (mixed $antwort, DraftKey $key, string $status, string $weg): void {
        $text = is_array($antwort) ? (string) ($antwort['error'] ?? $antwort['message'] ?? '') : (string) $antwort;
        Fassung::pruefe(str_contains($text, 'Release-Paket') || str_contains($text, '„Herbstaktion“'), "{$weg}: verweist auf das Paket", $antwort);
        Fassung::gleich($status, Pakete::zeile($key)['status'], "{$weg}: bleibt, wie er ist");
    };
    foreach (['post', 'page', 'content_entry'] as $art) {
        $key = $entwurf($art);
        Pakete::paket([$key]);
        $felder = ContentDraftService::getInstance()->providerFor($key)->currentFields($key);
        $formular = ['id' => (string) $key->id, 'status' => 'published', 'publish_intent' => 'publish', 'editor_locale' => 'de'] + $felder;
        $muss(Fassung::speichere($key, $formular, $admin), $key, 'draft', "{$art} speichern und veröffentlichen");
        $antwort = Fassung::speichere($key, ['status' => 'draft', 'publish_intent' => '', 'title' => 'Weiter bearbeitet'] + $formular, $admin);
        Fassung::gleich('Weiter bearbeitet', Pakete::zeile($key)['title'], "{$art}: Bearbeiten als Entwurf geht weiter");
        $live = Pakete::fassung(Fassung::inhalt($art), 'Neuer Titel');
        Pakete::paket([$live]);
        $muss(ContentDraftService::getInstance()->publish($live, $admin, Fassung::fassung($live)['version']), $live, 'published', "{$art}: Arbeitsfassung veröffentlichen");
        $wartet = Stufen::eingereicht($art);
        Fassung::als('admin');
        Pakete::paket([$wartet]);
        $muss(ContentWorkflow::instance()->approve(Stufen::typ($wartet), $wartet->id, $admin), $wartet, 'pending', "{$art}: freigeben");
    }
    $pruefung = Stufen::fassung(Fassung::inhalt('post'), ['title' => 'Zur Prüfung']);
    Fassung::als('admin');
    Pakete::paket([$pruefung]);
    $muss(ContentDraftService::getInstance()->approve($pruefung, Fassung::als('bernd'), Fassung::fassung($pruefung)['version']), $pruefung, 'published', 'eingereichte Arbeitsfassung freigeben');
    foreach (['post' => PostsModule::class, 'page' => PagesModule::class] as $art => $modul) {
        [$drin, $frei] = [$entwurf($art), $entwurf($art)];
        Pakete::paket([$drin]);
        $antwort = (new $modul())->bulkAction('publish', [$drin->id, $frei->id]);
        $muss($antwort, $drin, 'draft', "{$art}: Sammelaktion");
        Fassung::gleich('published', Pakete::zeile($frei)['status'], "{$art}: die übrigen gehen durch");
        $muss((new $modul())->bulkAction('publish', [$drin->id]), $drin, 'draft', "{$art}: Sammelaktion nur mit gesperrten");
    }
    $termin = Fassung::inhalt('post', ['published_at' => date('Y-m-d 10:00:00', strtotime('+5 days'))]);
    Pakete::paket([$termin]);
    $antwort = EditorialCalendarService::getInstance()->move('post', $termin->id, date('Y-m-d', strtotime('+3 days')), false);
    Fassung::pruefe(str_contains((string) json_encode($antwort, JSON_UNESCAPED_UNICODE), 'in_release'), 'Kalender: Termin verschieben abgelehnt', $antwort);
    $sprache = Fassung::inhalt('post/fr', ['status' => 'draft']);
    Pakete::paket([$sprache]);
    $zeile = Fassung::zeile($sprache);
    $muss(TranslationEditorService::getInstance()->save('post', $sprache->id, 'fr', ['status' => 'published'] + TranslationEditorService::snapshot($zeile), $admin), $sprache, 'draft', 'Sprachfassung veröffentlichen');
    foreach (['post' => new ContentRowExchangeProvider('post'), 'page' => new ContentRowExchangeProvider('page'), 'content_entry' => new ContentEntryExchangeProvider()] as $art => $einfuhr) {
        $key = $entwurf($art);
        Pakete::paket([$key]);
        $satz = ['id' => 900000 + $key->id, 'content_type' => 'notiz', 'title' => 'Importiert'] + Fassung::zeile($key);
        $antwort = $einfuhr->import(['status' => 'published'] + $satz, new ImportContext('overwrite', $admin));
        $muss($antwort->message, $key, 'draft', "{$art}: Import, der veröffentlicht");
        Fassung::pruefe(!$antwort->succeeded(), "{$art}: Import abgelehnt");
        $antwort = $einfuhr->import($satz, new ImportContext('overwrite', $admin));
        Fassung::gleich([true, 'draft', 'Importiert'], [$antwort->succeeded(), Pakete::zeile($key)['status'], Pakete::zeile($key)['title']], "{$art}: Import als Entwurf geht weiter");
        $antwort = $einfuhr->import(['translations' => [['locale' => 'fr', 'title' => 'Nouveau', 'slug' => "nouveau-{$key->id}", 'content' => Fassung::text('Nouveau'), 'status' => 'published']]] + $satz, new ImportContext('overwrite', $admin));
        Fassung::gleich('published', Pakete::zeile(new DraftKey($key->type, $key->id, 'fr'))['status'] ?? null, "{$art}: Sprachfassung ohne Paket kommt hinein");
    }
    $antwort = (new ContentRowExchangeProvider('post'))->import(['id' => 900000, 'translations' => [['status' => 'published', 'title' => 'Nouveau', 'locale' => 'fr', 'content' => Fassung::text('Nouveau')]]] + Fassung::zeile(new DraftKey('post', $sprache->id)), new ImportContext('overwrite', $admin));
    Fassung::gleich('draft', Pakete::zeile($sprache)['status'], 'Sprachfassung in einem Paket bleibt beim Import Entwurf');
    Fassung::gleich(null, Pakete::dienst()->refusal('post', $sprache->id), 'der deutsche Inhalt dazu ist nicht gesperrt');
    Fassung::pruefe(!Pakete::nimm(Pakete::paket([], 'publish', 'Anderes'), [$sprache])['success'], 'ein Inhalt steht nur in einem offenen Paket');
});

Stufen::ausgabe();
