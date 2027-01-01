<?php
/**
 * Teil von content-drafts-required: Jede Stelle im Quelltext, die Inhaltstabellen ändert, hat eine Behandlung (4.5.0, T450-50).
 *
 * Nicht durchsucht wird das Community-Modul: Seine Beiträge stehen in eigenen Tabellen.
 *
 * Neue Funktion in der Meldung? Entscheide, was bei Freigabepflicht ohne Freigaberecht geschieht, ergänze die Tabelle „Schreibwege“ in
 * DOC_PLAN/v4/4.5-ARCHITECTURE.md und trage sie hier ein. Für einen Weg, der veröffentlichte Texte ändert, gehört auch ein Fall in
 * `dienst.php`.
 */

declare(strict_types=1);

final class Schreibwege
{
    private const TABELLEN = 'posts|pages|content_entries|content_translations|seo_meta|post_category_rel|post_tag_rel';
    private const SCHREIBER = ['insert', 'update', 'delete', 'replace', 'upsert', 'insertignore'];
    /** Methoden, die Inhalte schreiben und selbst höchstens zum Teil Rechte prüfen; wer sie aufruft, zählt mit */
    private const AUFRUFE = ['savecontentmeta', 'savemeta', 'updatepage', 'createpage', 'applysave', 'rewritetexts'];

    /** @return list<string> Funktionen, die Inhaltstabellen ändern */
    public static function in(string $quelltext, bool $inhaltsordner = false): array
    {
        $tokens = array_values(array_filter(PhpToken::tokenize($quelltext), static fn (PhpToken $token): bool => !$token->is([T_COMMENT, T_DOC_COMMENT, T_WHITESPACE])));
        // Eine Tabelle aus einer Variablen zählt nur dort, wo eine Inhaltstabelle beim Namen genannt ist.
        $benannt = $inhaltsordner || array_filter($tokens, static fn (PhpToken $token): bool => $token->is(T_CONSTANT_ENCAPSED_STRING) && preg_match('/^[\'"](?:' . self::TABELLEN . ')[\'"]$/', $token->text) === 1) !== [];
        $uebersetzungen = str_contains($quelltext, 'TranslationRepository');
        $funktion = '-';
        $gefunden = [];
        foreach ($tokens as $n => $token) {
            $text = static fn (int $versatz): string => $tokens[$n + $versatz]->text ?? '';
            if ($token->is(T_FUNCTION) && ($name = $text(1) === '&' ? $text(2) : $text(1)) !== '(') {
                $funktion = $name;
            }
            $aufruf = $token->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON]) && $text(2) === '(' ? strtolower($text(1)) : '';
            $trifft = match (true) {
                in_array($aufruf, self::AUFRUFE, true) => true,
                in_array($aufruf, ['save', 'delete'], true) && in_array($text(-1), ['$repository', 'repository'], true) => $uebersetzungen,
                in_array($aufruf, self::SCHREIBER, true) => in_array($text(-1), ['$db', 'db', ')'], true) && self::tabelle(self::argument($tokens, $n + 3), $benannt),
                $token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE]) => self::anweisung($tokens, $n, $benannt),
                default => false,
            };
            if ($trifft) {
                $gefunden[$funktion] = true;
            }
        }

        return array_map(strval(...), array_keys($gefunden));
    }

    /** Tokens des ersten Arguments. @param list<PhpToken> $tokens @return list<PhpToken> */
    private static function argument(array $tokens, int $n): array
    {
        $argument = [];
        for ($tiefe = 0; isset($tokens[$n]); $n++) {
            $zeichen = $tokens[$n]->text;
            $tiefe += in_array($zeichen, ['(', '[', '{', '${', '{$'], true) ? 1 : (in_array($zeichen, [')', ']', '}'], true) ? -1 : 0);
            if ($tiefe < 0 || ($tiefe === 0 && $zeichen === ',')) {
                break;
            }
            $argument[] = $tokens[$n];
        }

        return $argument;
    }

    /** Beginnt in diesem Text eine Anweisung, die schreibt? @param list<PhpToken> $tokens */
    private static function anweisung(array $tokens, int $n, bool $benannt): bool
    {
        if (preg_match('/(?<!FOR )\b(?:UPDATE|INSERT\s+(?:IGNORE\s+)?INTO|REPLACE\s+INTO|DELETE\s+(?:\w+\s+)?FROM)(?:\s+(?!CASCADE|NOW|CURRENT)|[\'"]?$)(.*)$/s', self::ohneUmbruch($tokens[$n]), $treffer) !== 1) {
            return false;
        }
        $ende = '/\b(?:SET|WHERE|VALUES)\b|[(;]/';
        $rest = trim($treffer[1], '\'"');
        $ausdruck = [new PhpToken(T_ENCAPSED_AND_WHITESPACE, (string) preg_split($ende, $rest)[0])];
        for ($i = $n + 1; preg_match($ende, $rest) !== 1 && $i < $n + 24 && isset($tokens[$i]); $i++) {
            $text = $tokens[$i]->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE]);
            $rest = $text ? self::ohneUmbruch($tokens[$i]) : '';
            $ausdruck[] = $text ? new PhpToken($tokens[$i]->id, (string) preg_split($ende, $rest)[0]) : $tokens[$i];
        }

        return self::tabelle($ausdruck, $benannt);
    }

    /** `\n` im Quelltext trennt Wörter wie ein echter Umbruch. */
    private static function ohneUmbruch(PhpToken $token): string
    {
        return (string) preg_replace('/\\\\[nrt]/', ' ', $token->text);
    }

    /** Nennt der Ausdruck eine Inhaltstabelle, oder steht sie in einer Variablen? @param list<PhpToken> $tokens */
    private static function tabelle(array $tokens, bool $benannt): bool
    {
        $name = '';
        foreach ($tokens as $n => $token) {
            // Der Schlüssel in `$ziel['table']` ist kein Tabellenname.
            if ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE]) && ($tokens[$n - 1]->text ?? '') !== '[') {
                $name .= ' ' . trim($token->text, '\'"');
            }
        }
        if (preg_match('/[a-z]{3}/', $name) === 1) {
            return preg_match('/\b(?:' . self::TABELLEN . ')\b/', $name) === 1;
        }

        return $benannt && array_filter($tokens, static fn (PhpToken $token): bool => $token->is([T_VARIABLE, T_DOUBLE_COLON])) !== [];
    }

    /** @return list<string> „Datei::Funktion“ */
    public static function alle(string $wurzel): array
    {
        $gefunden = [];
        $dateien = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($wurzel, FilesystemIterator::SKIP_DOTS),
            static fn (SplFileInfo $datei): bool => !$datei->isDir() || !in_array(substr($datei->getPathname(), strlen($wurzel) + 1), ['cache', 'assets', 'lang', 'uploads', 'logs', 'core/Services/Community', 'admin/modules/community'], true)
        ));
        foreach ($dateien as $datei) {
            $pfad = str_replace('\\', '/', substr($datei->getPathname(), strlen($wurzel) + 1));
            if (str_ends_with($pfad, '.php')) {
                foreach (self::in((string) file_get_contents($datei->getPathname()), preg_match('~^core/Services/(?:(?:Trash|Content)/|UserDataEraser\.php)~', $pfad) === 1) as $funktion) {
                    $gefunden[] = $pfad . '::' . $funktion;
                }
            }
        }
        sort($gefunden);

        return $gefunden;
    }
}

/** Behandlung bei Freigabepflicht => Datei => Funktionen. Reihenfolge und Namen wie in der Tabelle „Schreibwege“ der Architektur. */
const BEHANDLUNG = [
    // Ohne Freigaberecht kommt die Änderung in die Arbeitsfassung.
    'Arbeitsfassung' => [
        'admin/modules/posts/PostsModule.php' => ['persist', 'writeRevision', 'writeEnglish'],
        'admin/modules/pages/PagesModule.php' => ['persist', 'writeEnglish'],
        'core/Services/Content/Types/ContentEntryService.php' => ['writeRevision'],
    ],
    // Innere Phasen der Wege darüber und des Veröffentlichens einer Arbeitsfassung; gefragt wird vorher.
    'Phase' => [
        'admin/modules/posts/PostsModule.php' => ['applySave', 'insertRow', 'updateRow', 'syncPostCategories', 'syncPostTags'],
        'admin/modules/pages/PagesModule.php' => ['applySave', 'insertRow'],
        'core/Services/Content/Types/ContentEntryService.php' => ['apply'],
        'core/Services/Content/Translation/TranslationEditorService.php' => ['apply'],
        'core/Services/Content/Drafts/EditorDraftProvider.php' => ['write'],
        'core/Services/Content/Drafts/PageDraftProvider.php' => ['write'],
        'core/Services/Content/Drafts/EnglishSeo.php' => ['apply'],
        'core/Services/Content/Translation/TranslationMirror.php' => ['sync', 'releaseSlug'],
        'core/Services/Content/Translation/TranslationRepository.php' => ['save', 'saveMeta', 'delete', 'addRevision', 'setStatus'],
        // Release-Pakete (4.5.1): Die Prüfung des Pakets verlangt Freigabe und Recht an jedem Inhalt.
        'core/Services/Content/Releases/ReleasableEntity.php' => ['setStatus', 'stamp'],
        'core/Services/Content/Releases/ReleasableTranslation.php' => ['restoreOrigin', 'stamp'],
        'core/Services/SEO/SeoMetaRepository.php' => ['write'],
        'core/Services/SEO/SeoMetaService.php' => ['saveContentMeta'],
        'core/Services/Links/LinkReplacer.php' => ['storePage', 'update'],
        'core/Services/Content/ContentExpiryService.php' => ['saveDates'],
    ],
    // Ohne Freigaberecht bleibt der Inhalt, die Meldung nennt den Editor.
    'Ablehnung' => [
        'admin/modules/posts/PostsModule.php' => ['runBulkAction'],
        'admin/modules/pages/PagesModule.php' => ['runBulkAction'],
        'admin/modules/seo/SeoSuiteModule.php' => ['saveAuditItem'],
        'admin/modules/seo/SeoDashboardModule.php' => ['saveAuditItem'],
        'core/Services/SEO/PostSeoMetaCsvService.php' => ['importRecords'],
        'core/Services/SEOService.php' => ['saveContentMeta'],
        'core/PageManager.php' => ['writePage'],
        'core/Services/Content/Translation/EnglishTextWriter.php' => ['write'],
        'core/Services/Exchange/ContentRowExchangeProvider.php' => ['write'],
        'core/Services/Exchange/ContentEntryExchangeProvider.php' => ['write'],
        'core/Services/Exchange/TranslationExchange.php' => ['import'],
        'plugins/cms-importer/includes/class-importer.php' => ['save_seo_meta', 'sync_post_tags'],
    ],
    // Verlangt das Freigaberecht schon seit 4.4, mit und ohne Pflicht.
    'Freigaberecht' => [
        'core/Services/EditorialCalendarService.php' => ['move'],
        'core/Services/Content/ContentWorkflow.php' => ['publishPending', 'endReview', 'submit'],
        'core/Services/Content/Translation/TranslationEditorService.php' => ['delete'],
    ],
    // Vorgänge der Verwaltung, die alle Inhalte betreffen; nur Admins oder Konten mit dem Recht für diesen Bereich.
    'Ausnahme' => [
        'core/Services/Links/LinkReplacer.php' => ['store', 'replaceInDrafts'],
        'admin/modules/legal/LegalSitesModule.php' => ['cleanupLegacyNotices', 'publishArea', 'syncAssignedPageContent', 'updatePage'],
        'admin/modules/settings/SettingsModule.php' => ['migrateSiteUrls', 'migrateDraftUrls', 'repairImportedSlugs'],
        'admin/modules/posts/PostsModule.php' => ['deleteCategoryResolved', 'reassignPostsFromDeletedCategory', 'deleteTagInternal', 'reassignPostsFromDeletedTag'],
        'core/Services/Media/MediaReferenceRewriter.php' => ['rewriteRows'],
        'core/Services/Content/Types/ContentTypeRepository.php' => ['delete'],
        'core/Services/Content/CustomFields/CustomFieldDefinitionRepository.php' => ['deleteField', 'deleteGroup', 'write'],
        'core/Services/UserDataEraser.php' => ['deleteRows', 'eraseEditor', 'erase', 'nullify'],
        'plugins/cms-importer/includes/class-importer.php' => ['clear_source_canonicals'],
        'plugins/cms-importer/includes/trait-admin-cleanup.php' => ['cleanup_content_dependents', 'cleanup_content_entries', 'cleanup_pages_entries', 'cleanup_posts_entries', 'cleanup_seo_entries', 'delete_rows_by_content_ids', 'delete_rows_by_ids', 'delete_rows_by_target_ids', 'delete_stale_import_mappings'],
    ],
    // Eigenes Recht zum Löschen; der Text ändert sich nicht.
    'Papierkorb' => [
        'admin/modules/posts/PostsModule.php' => ['deletePermanently'],
        'admin/modules/pages/PagesModule.php' => ['deletePermanently'],
        'core/Services/Trash/AbstractContentTrashProvider.php' => ['trash', 'restore', 'deletePermanently', 'deleteFrom', 'expiredIds'],
        'core/Services/Trash/HubSiteTrashProvider.php' => ['deletePermanently'],
        'core/Services/Content/Translation/TranslationRepository.php' => ['deleteEntity', 'deleteType'],
    ],
    // Läuft ohne Konto oder als Teil eines Updates.
    'System' => [
        'core/Services/Content/ContentExpiryService.php' => ['processExpired', 'processDueReviews'],
        'core/Services/PostViewCounter.php' => ['writeCounts'],
        'core/Services/SiteTimeZone.php' => ['shiftTable'],
        'core/Services/RevisionMaintenanceService.php' => ['prune'],
        'core/Services/Schema/SchemaV29.php' => ['fillPublishedAt', 'fillTagSortAt', 'migrateLegacyTags', 'refreshTagSortAt', 'hashVisitorKeys', 'mergeFeatureUsageDuplicates'],
        'core/SchemaManager.php' => ['ensurePostStatusColumn', 'ensureSiteTableSlugs', 'repairViewCounterUpdatedAt'],
        'core/Services/Content/ContentWorkflow.php' => ['migrateCapabilities'],
    ],
    // Berührt nichts, was Besucher von einem veröffentlichten Inhalt sehen: neue Zeilen, Redaktionsangaben, Versionen, Arbeitsfassungen.
    'nicht öffentlich' => [
        'core/PageManager.php' => ['createPage'],
        'core/Services/Content/Translation/EnglishTextWriter.php' => ['insert'],
        'core/Services/EditorialCalendarService.php' => ['savePlannedAt'],
        'core/Services/Content/ContentExpiryService.php' => ['markReviewed'],
        'core/Services/Content/Translation/TranslationRepository.php' => ['markSource'],
        'core/Services/Content/Types/ContentEntryRevisions.php' => ['record'],
        'core/Services/Content/CollaborationData.php' => ['deleteChildren', 'remove'],
        'core/Services/Content/Drafts/ContentDraftRepository.php' => ['delete', 'deleteEntity', 'deleteLocale', 'deleteOrphans', 'deleteType', 'insert', 'rewriteTexts', 'update'],
        'core/Services/Content/Drafts/ContentDraftService.php' => ['closeSubmission', 'deleteDraft', 'loadActive', 'markPublished', 'store', 'storeMovedMedia', 'submit', 'writeRevert'],
    ],
    // Schreibt in eine andere Tabelle; die Suche sieht nur eine Variable.
    'andere Tabelle' => [
        // Notizen der Redaktion (4.5.1); am Inhalt ändern sie nichts.
        'core/Services/Content/Notes/ContentNoteRepository.php' => ['claim', 'delete', 'insert', 'setMentions', 'update'],
        // Release-Pakete und ihre Einträge (4.5.1).
        'core/Services/Content/Releases/ReleaseRepository.php' => ['add', 'announced', 'claimKeys', 'countAnnouncement', 'countAttempt', 'create', 'delete', 'forgetBefore', 'keepDuring', 'planned', 'releaseKeys', 'remove', 'unplan', 'update', 'written'],
        // Durchläufe, Entscheidungen und Stufen (4.5.1); den Inhalt selbst schreiben ContentWorkflow, die Arbeitsfassung und der Übersetzungseditor.
        'core/Services/Content/Approval/ApprovalRunService.php' => ['approve', 'begin', 'closeType', 'decide', 'emergency', 'finish', 'keep'],
        'core/Services/Content/Approval/ApprovalStages.php' => ['save', 'writeTypes'],
        'admin/admin-ui.php' => ['-'],
        'admin/modules/translations/TranslationsModule.php' => ['restore', 'deleteGlossaryTerm'],
        'core/Services/BackupService.php' => ['foreignTablesOfStatement', 'logBackup', 'probeBackupTables', 'writeDatabaseDumpBody'],
        'core/Services/Content/Translation/HubTranslationService.php' => ['copy', 'delete', 'save'],
        'core/Services/Content/Translation/TermTranslationService.php' => ['delete', 'save'],
        'core/Services/Content/Translation/MachineTranslationService.php' => ['reserve', 'translate'],
        'core/Services/DashboardService.php' => ['getOrderStats', 'invalidateMediaStatsCache'],
        'core/Services/Downloads/DownloadStatsService.php' => ['aggregate', 'rateLimitRetryAfter'],
        'core/Services/Media/MediaRepository.php' => ['updateMeta'],
        'core/Services/PublicApi/ApiClientService.php' => ['consume', 'countUsage', 'create', 'delete', 'failed', 'forgetUser', 'purgeUsage', 'revoke', 'rotate', 'update'],
    ],
];

T::run('T450-50 Die Suche findet neue Schreibwege', static function (): void {
    foreach ([
        'SQL mit Namen' => '$db->execute("UPDATE {$p}posts SET title = ? WHERE id = ?");',
        'SQL über mehrere Zeilen' => '$db->execute("UPDATE\n {$this->db->getPrefix()}content_entries\n SET title = ?");',
        'zusammengesetzter Name' => '$db->execute("UPDATE {$this->prefix}" . ($seite ? "pages" : "posts") . " SET title = ?");',
        'Name aus einer Variablen' => '$tabelle = "pages"; $db->execute("UPDATE {$this->prefix}{$tabelle} SET title = ?");',
        'update()' => '$this->db->update("posts", $werte, ["id" => 1]);',
        'insert() mit Auswahl' => 'Database::instance()->insert($seite ? "pages" : "posts", $werte);',
        'Sprachfassung' => 'TranslationRepository::getInstance(); $repository->save("post", 1, "fr", []);',
        'SEO-Angaben' => 'SEOService::getInstance()->saveContentMeta("post", 1, []);',
        'Seite über PageManager' => '$seiten->updatePage(1, []);',
    ] as $name => $code) {
        T::same(['neuerWeg'], Schreibwege::in("<?php class A { function neuerWeg(): void { {$code} } }"), $name);
    }
    T::same([], Schreibwege::in('<?php function lesen() { $db->execute("SELECT * FROM {$p}posts WHERE id = ? FOR UPDATE"); $db->update("settings", $w, []); $dienst->update($id); /* UPDATE posts */ }'), 'Lesen, andere Tabellen und Kommentare zählen nicht');
});

T::run('T450-50 Jeder Schreibweg im Quelltext hat eine Behandlung', static function (): void {
    $bekannt = [];
    foreach (BEHANDLUNG as $behandlung => $dateien) {
        foreach ($dateien as $datei => $funktionen) {
            foreach ($funktionen as $funktion) {
                T::check(!isset($bekannt["{$datei}::{$funktion}"]), "nur einmal zugeordnet: {$datei}::{$funktion}");
                $bekannt["{$datei}::{$funktion}"] = $behandlung;
            }
        }
    }
    $gefunden = Schreibwege::alle((string) realpath(dirname(__DIR__, 2) . '/CMS'));
    T::check(count($gefunden) > 100, 'Suche liest den Quelltext', (string) count($gefunden));
    T::same([], array_values(array_diff($gefunden, array_keys($bekannt))), 'kein Schreibweg ohne Behandlung');
    T::same([], array_values(array_diff(array_keys($bekannt), $gefunden)), 'keine Zuordnung ohne Fundstelle');
});
