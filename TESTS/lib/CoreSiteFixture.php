<?php
/**
 * Realistische Datenmenge für eine installierte 365CMS-Datenbank (Audit 4.2.0, AP-12.1): Beiträge, Seiten, Benutzer, Medien,
 * Kommentare, Bestellungen und Formulareingänge, verteilt wie auf einer gewachsenen Seite. Schreibt per Mehrzeilen-`INSERT`
 * (MariaDB und MySQL 8, keine Sequenztabellen) und legt die Mediendateien als kleine, je eigene Bilddateien im Upload-Ordner an.
 *
 *   CoreSiteFixture::seed($pdo, 'cms_', ['posts' => 5000, 'users' => 2000, 'media' => 10000], $uploadsDir);
 *
 * Verteilung: 90 % der Beiträge veröffentlicht (drei Jahre zurück), 5 % Entwurf, 3 % geplant (veröffentlicht mit Datum in der Zukunft), 2 % im Papierkorb; 24 Kategorien in
 * zwei Ebenen, 200 Schlagwörter (je Beitrag 3), je Beitrag eine bis zwei Kategorien, Editor.js-Inhalt mit Überschrift, Absätzen
 * und Bild; Kommentare schief (neuere Beiträge mehr), Benutzer mit Rollen und Metadaten, Medien in Monatsordnern.
 */

declare(strict_types=1);

final class CoreSiteFixture
{
    /** @var array<string, int> */
    public const DEFAULT_SIZES = [
        'posts' => 5000,
        'pages' => 300,
        'users' => 2000,
        'media' => 10000,
        'comments' => 20000,
        'orders' => 1000,
        'submissions' => 3000,
        'categories' => 24,
        'tags' => 200,
    ];

    /** Kleinstes gültiges JPEG (1 × 1 Pixel). */
    private const JPEG_BASE64 = '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=';

    /**
     * @param array<string, int> $sizes
     * @return array<string, int> tatsächlich angelegte Zeilen je Art
     */
    public static function seed(\PDO $pdo, string $prefix, array $sizes = [], ?string $uploadsDir = null): array
    {
        $n = array_replace(self::DEFAULT_SIZES, $sizes);
        $now = time();
        $p = $prefix;
        mt_srand(4212);

        // Benutzer: 1 Administrator besteht schon (ID 1); 2 % Redaktion, Rest Mitglieder.
        $hash = password_hash('Test-Passwort-2026!', PASSWORD_BCRYPT, ['cost' => 4]);
        $rows = [];
        for ($i = 2; $i <= $n['users']; $i++) {
            $role = $i <= 10 ? 'editor' : ($i <= 40 ? 'author' : 'member');
            $created = date('Y-m-d H:i:s', $now - mt_rand(0, 3 * 365 * 86400));
            $rows[] = [$i, 'user' . $i, 'user' . $i . '@example.test', $hash, 'Mitglied ' . $i, $role, $i % 50 === 0 ? 'inactive' : 'active', $created, $created];
        }
        self::insert($pdo, $p . 'users', ['id', 'username', 'email', 'password', 'display_name', 'role', 'status', 'created_at', 'last_login'], $rows);
        $rows = [];
        for ($i = 2; $i <= $n['users']; $i++) {
            $rows[] = [$i, 'first_name', 'Vorname' . $i];
            $rows[] = [$i, 'last_name', 'Nachname' . $i];
            $rows[] = [$i, 'bio', 'Kurzprofil von Mitglied ' . $i . '. ' . str_repeat('Interessiert an Technik und Betrieb. ', 3)];
        }
        self::insert($pdo, $p . 'user_meta', ['user_id', 'meta_key', 'meta_value'], $rows);

        // Kategorien (6 Hauptkategorien mit je 3 Unterkategorien) und Schlagwörter.
        $rows = [];
        for ($i = 1; $i <= $n['categories']; $i++) {
            $parent = $i > 6 ? (($i - 7) % 6) + 1 : null;
            $rows[] = [$i, 'Kategorie ' . $i, 'kategorie-' . $i, 'Beschreibung der Kategorie ' . $i, $parent, $i];
        }
        self::insert($pdo, $p . 'post_categories', ['id', 'name', 'slug', 'description', 'parent_id', 'sort_order'], $rows);
        $rows = [];
        for ($i = 1; $i <= $n['tags']; $i++) {
            $rows[] = [$i, 'Schlagwort ' . $i, 'schlagwort-' . $i];
        }
        self::insert($pdo, $p . 'post_tags', ['id', 'name', 'slug'], $rows);

        // Beiträge.
        $rows = [];
        $catRel = [];
        $tagRel = [];
        $tagCounts = [];
        $published = [];
        for ($i = 1; $i <= $n['posts']; $i++) {
            $r = $i % 100;
            $status = $r < 90 ? 'published' : ($r < 95 ? 'draft' : ($r < 98 ? 'scheduled' : 'trash'));
            $age = (int) (($n['posts'] - $i) / max(1, $n['posts']) * 3 * 365 * 86400) + mt_rand(0, 3600);
            $pub = $status === 'scheduled' ? date('Y-m-d H:i:s', $now + 86400 * mt_rand(1, 30)) : date('Y-m-d H:i:s', $now - $age);
            $cat = mt_rand(1, $n['categories']);
            $tags = [mt_rand(1, $n['tags']), mt_rand(1, $n['tags']), mt_rand(1, $n['tags'])];
            $tags = array_values(array_unique($tags));
            $image = '/uploads/' . self::mediaPath(($i * 7) % max(1, $n['media']));
            $content = self::editorJs('Beitrag ' . $i, $image, 6);
            $rows[] = [
                $i, 'Beitrag Nummer ' . $i . ' über Betrieb und Technik', 'beitrag-' . $i, $content,
                'Zusammenfassung von Beitrag ' . $i . ': ' . str_repeat('Betrieb, Technik und Praxis. ', 4),
                $image, $status === 'scheduled' ? 'published' : $status, 1 + ($i % 40), $cat,
                implode(',', array_map(static fn (int $t): string => 'Schlagwort ' . $t, $tags)),
                mt_rand(0, 5000), $status === 'scheduled' ? date('Y-m-d H:i:s', $now) : $pub, in_array($status, ['published', 'scheduled'], true) ? $pub : null,
                $status === 'trash' ? date('Y-m-d H:i:s', $now - 86400) : null,
                $status === 'scheduled' ? $pub : null,
            ];
            $catRel[] = [$i, $cat];
            if ($i % 3 === 0) {
                $catRel[] = [$i, ($cat % $n['categories']) + 1];
            }
            foreach ($tags as $t) {
                $tagRel[] = [$i, $t];
                if ($status === 'published') {
                    $tagCounts[$t] = ($tagCounts[$t] ?? 0) + 1;
                }
            }
            if ($status === 'published') {
                $published[] = $i;
            }
        }
        self::insert($pdo, $p . 'posts', ['id', 'title', 'slug', 'content', 'excerpt', 'featured_image', 'status', 'author_id', 'category_id', 'tags', 'views', 'created_at', 'published_at', 'trashed_at', 'planned_at'], $rows, 200);
        self::insert($pdo, $p . 'post_category_rel', ['post_id', 'category_id'], $catRel);
        self::insert($pdo, $p . 'post_tag_rel', ['post_id', 'tag_id'], $tagRel);
        foreach ($tagCounts as $tag => $count) {
            $pdo->prepare('UPDATE ' . $p . 'post_tags SET post_count = ? WHERE id = ?')->execute([$count, $tag]);
        }

        // Seiten (je ein Drittel als Unterseite einer anderen Seite über den Slug).
        $rows = [];
        for ($i = 1; $i <= $n['pages']; $i++) {
            $created = date('Y-m-d H:i:s', $now - mt_rand(0, 3 * 365 * 86400));
            $rows[] = [$i, 'seite-' . $i, 'Seite ' . $i, self::editorJs('Seite ' . $i, '/uploads/' . self::mediaPath($i % max(1, $n['media'])), 4), $i % 20 === 0 ? 'draft' : 'published', 1, $created, $created];
        }
        self::insert($pdo, $p . 'pages', ['id', 'slug', 'title', 'content', 'status', 'author_id', 'created_at', 'published_at'], $rows, 200);

        // Kommentare: neuere Beiträge bekommen mehr (quadratische Verteilung über die veröffentlichten).
        $rows = [];
        $count = count($published);
        for ($i = 1; $i <= $n['comments'] && $count > 0; $i++) {
            $post = $published[(int) floor((1 - (mt_rand() / mt_getrandmax()) ** 2) * ($count - 1))];
            $user = $i % 3 === 0 ? mt_rand(2, max(2, $n['users'])) : null;
            $status = $i % 20 === 0 ? 'pending' : ($i % 50 === 0 ? 'spam' : 'approved');
            $rows[] = [$post, $user, 'Kommentator ' . $i, 'kommentar' . $i . '@example.test', '203.0.113.' . ($i % 250), 'Kommentar ' . $i . ': ' . str_repeat('Danke für den Beitrag, das hilft im Betrieb. ', 2), $status, date('Y-m-d H:i:s', $now - mt_rand(0, 365 * 86400))];
        }
        self::insert($pdo, $p . 'comments', ['post_id', 'user_id', 'author', 'author_email', 'author_ip', 'content', 'status', 'post_date'], $rows);

        // Abo-Pakete, Bestellungen und Abos.
        self::insert($pdo, $p . 'subscription_plans', ['id', 'name', 'slug', 'description', 'price_monthly', 'price_yearly', 'is_active', 'sort_order'], [
            [1, 'Basis', 'basis', 'Basispaket', 9.00, 90.00, 1, 1],
            [2, 'Plus', 'plus', 'Pluspaket', 19.00, 190.00, 1, 2],
            [3, 'Team', 'team', 'Teampaket', 49.00, 490.00, 1, 3],
        ]);
        $rows = [];
        $subs = [];
        $statuses = ['pending', 'paid', 'paid', 'paid', 'cancelled', 'refunded'];
        for ($i = 1; $i <= $n['orders']; $i++) {
            $user = mt_rand(2, max(2, $n['users']));
            $plan = 1 + $i % 3;
            $amount = [9.00, 19.00, 49.00][$plan - 1];
            $created = date('Y-m-d H:i:s', $now - mt_rand(0, 2 * 365 * 86400));
            $status = $statuses[$i % count($statuses)];
            $rows[] = ['ORD-' . str_pad((string) $i, 6, '0', STR_PAD_LEFT), $user, $plan, 'Mitglied ' . $user, 'user' . $user . '@example.test', $amount, round($amount * 0.19, 2), round($amount * 1.19, 2), $status, 'invoice', 'monthly', $created, $status === 'paid' ? $created : null];
            if ($status === 'paid' && $i % 2 === 0) {
                $subs[] = [$user, $plan, 'active', 'monthly', $created];
            }
        }
        self::insert($pdo, $p . 'orders', ['order_number', 'user_id', 'plan_id', 'customer_name', 'customer_email', 'amount', 'tax_amount', 'total_amount', 'status', 'payment_method', 'billing_cycle', 'created_at', 'paid_at'], $rows);
        self::insert($pdo, $p . 'user_subscriptions', ['user_id', 'plan_id', 'status', 'billing_cycle', 'start_date'], $subs);

        // Formular und Eingänge.
        $pdo->prepare('INSERT INTO ' . $p . 'form_forms (form_key, title, status, fields_json, settings_json) VALUES (?, ?, ?, ?, ?)')
            ->execute(['kontakt-last', 'Kontakt (Last)', 'active', json_encode([['type' => 'text', 'name' => 'name', 'label' => 'Name'], ['type' => 'email', 'name' => 'email', 'label' => 'E-Mail'], ['type' => 'textarea', 'name' => 'message', 'label' => 'Nachricht']]), '{}']);
        $formId = (int) $pdo->lastInsertId();
        $rows = [];
        for ($i = 1; $i <= $n['submissions']; $i++) {
            $created = date('Y-m-d H:i:s', $now - mt_rand(0, 365 * 86400));
            $rows[] = [$formId, $i % 4 === 0 ? 'read' : 'new', 'Absender ' . $i, 'absender' . $i . '@example.test', 'Anfrage ' . $i, json_encode(['name' => 'Absender ' . $i, 'email' => 'absender' . $i . '@example.test', 'message' => str_repeat('Bitte um Rückruf. ', 10)]), '{}', $created, $created];
        }
        self::insert($pdo, $p . 'form_submissions', ['form_id', 'status', 'sender_name', 'sender_email', 'subject', 'data_json', 'meta_json', 'created_at', 'updated_at'], $rows);

        // Medien: Dateien im Upload-Ordner (Monatsordner) und Metadaten (Alternativtext) für jede zweite Datei.
        $rows = [];
        $jpeg = base64_decode(self::JPEG_BASE64);
        for ($i = 0; $i < $n['media']; $i++) {
            $rel = self::mediaPath($i);
            if ($uploadsDir !== null) {
                $file = rtrim($uploadsDir, '/') . '/' . $rel;
                if (!is_dir(dirname($file))) {
                    mkdir(dirname($file), 0755, true);
                }
                // Jede Datei eigen (Füllbytes hinter dem Bildende): sonst hält die Duplikatsuche der Mediathek alle für gleich.
                file_put_contents($file, $jpeg . str_repeat(chr($i % 251), 64 + ($i * 37) % 4000));
            }
            if ($i % 2 === 0) {
                $rows[] = [basename($rel), $rel, 'image/jpeg', strlen($jpeg) + 64 + ($i * 37) % 4000, 'Bild ' . $i, 'Alternativtext ' . $i, 1, date('Y-m-d H:i:s', $now - $i * 600)];
            }
        }
        self::insert($pdo, $p . 'media', ['filename', 'filepath', 'filetype', 'filesize', 'title', 'alt_text', 'uploaded_by', 'uploaded_at'], $rows);

        foreach (['users', 'user_meta', 'posts', 'pages', 'comments', 'post_category_rel', 'post_tag_rel', 'orders', 'form_submissions', 'media'] as $table) {
            $pdo->query('ANALYZE TABLE ' . $p . $table)->fetchAll();
        }

        return $n;
    }

    /** Relativer Pfad der n-ten Mediendatei: 24 Monatsordner, gleichmäßig verteilt. */
    public static function mediaPath(int $i): string
    {
        $month = $i % 24;

        return sprintf('%04d/%02d/bild-%05d.jpg', 2025 + intdiv($month, 12), ($month % 12) + 1, $i);
    }

    /** Editor.js-Inhalt: Überschrift, Absätze, Bild, Liste. */
    private static function editorJs(string $title, string $image, int $paragraphs): string
    {
        $blocks = [['id' => 'h1', 'type' => 'header', 'data' => ['text' => $title, 'level' => 2]]];
        for ($i = 0; $i < $paragraphs; $i++) {
            $blocks[] = ['id' => 'p' . $i, 'type' => 'paragraph', 'data' => ['text' => str_repeat('Dieser Absatz beschreibt Betrieb, Technik und Praxis einer gewachsenen Seite mit <b>Hervorhebung</b> und <a href="https://example.test/">Verweis</a>. ', 4)]];
            if ($i === 1) {
                $blocks[] = ['id' => 'img', 'type' => 'image', 'data' => ['file' => ['url' => $image, 'width' => 1200, 'height' => 800], 'caption' => 'Bildunterschrift', 'withBorder' => false, 'stretched' => false, 'withBackground' => false]];
            }
        }
        $blocks[] = ['id' => 'l1', 'type' => 'list', 'data' => ['style' => 'unordered', 'items' => ['Punkt eins', 'Punkt zwei', 'Punkt drei']]];

        return (string) json_encode(['time' => 1733800000000, 'blocks' => $blocks, 'version' => '2.31.0'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param list<string> $columns
     * @param list<list<mixed>> $rows
     */
    private static function insert(\PDO $pdo, string $table, array $columns, array $rows, int $chunk = 500): void
    {
        $placeholders = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
        foreach (array_chunk($rows, $chunk) as $batch) {
            $sql = 'INSERT INTO ' . $table . ' (' . implode(', ', $columns) . ') VALUES ' . implode(', ', array_fill(0, count($batch), $placeholders));
            $pdo->prepare($sql)->execute(array_merge(...$batch));
        }
    }
}
