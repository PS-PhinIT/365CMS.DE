<?php
/**
 * Teil von content-rights-paths: Jede Abfrage im Quelltext, die Beiträge, Seiten, Einträge, ihre Arbeitsfassungen oder Versionen liest, hat
 * eine Behandlung (4.6.1, T461-51).
 *
 * Neue Funktion in der Meldung? Entscheide, was eine Rolle mit Bereichsregeln davon sehen darf, baue die Prüfung ein und trage sie unter
 * der passenden Behandlung ein. Zahl und sichtbare Zeilen müssen übereinstimmen.
 */

declare(strict_types=1);

final class Lesewege
{
    private const TABELLEN = 'posts|pages|content_entries|content_drafts|content_translations|post_revisions|content_entry_revisions';
    /** Eigene Inhalte ohne Bezug zu Beiträgen und Seiten, Datenbankstruktur, Ausgabe und Sprache */
    private const OHNE = ['cache', 'assets', 'lang', 'uploads', 'logs', 'themes', 'config', 'plugins', 'core/Services/Community', 'admin/modules/community', 'core/Services/Schema'];

    /** @return list<string> Funktionen, die Inhaltstabellen lesen */
    public static function in(string $quelltext, bool $inhaltsordner = false): array
    {
        $tokens = array_values(array_filter(PhpToken::tokenize($quelltext), static fn (PhpToken $token): bool => !$token->is([T_COMMENT, T_DOC_COMMENT, T_WHITESPACE])));
        $benannt = $inhaltsordner || array_any($tokens, static fn (PhpToken $token): bool => $token->is(T_CONSTANT_ENCAPSED_STRING) && preg_match('/^[\'"](?:' . self::TABELLEN . ')[\'"]$/', $token->text) === 1);
        // Zugriffsregeln (4.6.1) nehmen den Tabellennamen aus AccessRuleRepository::table().
        $benannt = $benannt || str_contains($quelltext, 'AccessRuleRepository::table(');
        $funktion = '-';
        $gefunden = [];
        foreach ($tokens as $n => $token) {
            if ($token->is(T_FUNCTION) && ($name = ($tokens[$n + 1]->text ?? '') === '&' ? $tokens[$n + 2]->text : ($tokens[$n + 1]->text ?? '')) !== '(') {
                $funktion = $name;
            }
            if ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE]) && self::liest($tokens, $n, $benannt)) {
                $gefunden[$funktion] = true;
            }
        }

        return array_map(strval(...), array_keys($gefunden));
    }

    /** Steht nach FROM oder JOIN eine Inhaltstabelle, beim Namen oder in einer Variablen? @param list<PhpToken> $tokens */
    private static function liest(array $tokens, int $n, bool $benannt): bool
    {
        $text = (string) preg_replace('/\\\\[nrt]/', ' ', $tokens[$n]->text);
        if (preg_match_all('/\b(?:FROM|JOIN)\s*(?=([^\s(]*))/', $text, $treffer, PREG_OFFSET_CAPTURE) === 0 || preg_match('/\b(?:DELETE|COLUMNS|INDEX)\s+FROM\b/', $text) === 1) {
            return false;
        }
        foreach ($treffer[1] as [$name, $stelle]) {
            $variabel = false;
            if (trim($name, '\'"') === '' && $stelle + strlen($name) >= strlen($text)) {
                // Der Name folgt: Präfix und Tabelle bis zum nächsten Leerzeichen.
                for ($i = $n + 1, $name = ''; isset($tokens[$i]) && $i < $n + 16; $i++) {
                    if ($tokens[$i]->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE])) {
                        $teil = trim($tokens[$i]->text, '\'"');
                        $name .= ' ' . (string) preg_split('/\s/', $teil)[0];
                        if (preg_match('/\s/', $teil) === 1) {
                            break;
                        }
                    } elseif ($tokens[$i]->is(T_VARIABLE)) {
                        $variabel = true;
                    }
                }
            }
            if (preg_match('/[a-z]{3}/', $name) === 1 ? preg_match('/(?:^|_|\b)(?<!community_|kb_)(?:' . self::TABELLEN . ')(?=$|[ `\'",)])/', $name) === 1 : $benannt && $variabel) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> „Datei::Funktion“ */
    public static function alle(string $wurzel): array
    {
        $gefunden = [];
        $dateien = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($wurzel, FilesystemIterator::SKIP_DOTS),
            static fn (SplFileInfo $datei): bool => !$datei->isDir() || !in_array(substr($datei->getPathname(), strlen($wurzel) + 1), self::OHNE, true)
        ));
        foreach ($dateien as $datei) {
            $pfad = substr($datei->getPathname(), strlen($wurzel) + 1);
            if (str_ends_with($pfad, '.php')) {
                foreach (self::in((string) file_get_contents($datei->getPathname()), preg_match('~^core/Services/(?:Trash|Content)/~', $pfad) === 1) as $funktion) {
                    $gefunden[] = $pfad . '::' . $funktion;
                }
            }
        }
        sort($gefunden);

        return $gefunden;
    }
}

/** Behandlung => Datei => Funktionen */
const LESEN = [
    // Die Abfrage selbst beschränkt sich auf den Bereich der Rolle (`RightsScope`, `ReviewScope`).
    'Bereich' => [
        'admin/modules/pages/PagesModule.php' => ['getListData'],
        'admin/modules/posts/PostsModule.php' => ['getListData', 'getTrashedPostIds'],
        'core/Routing/ApiRouter.php' => ['jsonAdminPages', 'jsonAdminPosts'],
        'core/Services/Accessibility/AccessibilityScope.php' => ['forUser'],
        'core/Services/AdminMenu/CommandSearchService.php' => ['byText'],
        'core/Services/Content/Access/BulkRights.php' => ['allowed'],
        'core/Services/Content/Approval/ApprovalInbox.php' => ['contents', 'counts', 'missing', 'submittedBy'],
        'core/Services/Content/ContentWorkflow.php' => ['countPendingInDatabase', 'pendingRows'],
        'core/Services/Content/Notes/ContentNoteRepository.php' => ['ofUser'],
        'core/Services/Content/Types/ContentEntryRepository.php' => ['adminList', 'statusCounts'],
        'core/Services/DashboardService.php' => ['getPageStats', 'getPostStats'],
        'core/Services/EditorialCalendarService.php' => ['getFilterOptions', 'getMyDrafts', 'getUpcoming', 'queryEvents'],
        'core/Services/TranslationStatusService.php' => ['rowBlocks'],
        'core/Services/Trash/AbstractContentTrashProvider.php' => ['countTrashed', 'deletableIds', 'listTrashed'],
    ],
    // Der Aufrufer oder die Funktion prüft den einzelnen Inhalt (`RightsSubject`), bevor etwas davon nach außen geht.
    'je Inhalt' => [
        'admin/accessibility-check.php' => ['-'],
        'admin/modules/pages/PagesModule.php' => ['getEditData', 'runBulkAction', 'storedRow'],
        'admin/modules/posts/PostsModule.php' => ['autosave', 'canAccessPost', 'getEditData', 'partitionPostsByPublishChecklist', 'runBulkAction', 'saveMemberDraft', 'storedRow'],
        'core/PageManager.php' => ['captureRevision', 'storedPage'],
        'core/Routing/ThemeRouter.php' => ['renderPreview'],
        'core/Services/Access/AccessChange.php' => ['rows'],
        'core/Services/Access/AccessEditor.php' => ['teaser'],
        'core/Services/Content/Access/EditorActions.php' => ['viewableRow'],
        'core/Services/Content/Access/RightsSubject.php' => ['load'],
        'core/Services/Content/Approval/ApprovalRunService.php' => ['approve', 'decisions', 'editors'],
        'core/Services/Content/ContentWorkflow.php' => ['loadContent', 'loadContentRows'],
        'core/Services/Content/Drafts/AbstractDraftProvider.php' => ['whileUnchanged'],
        'core/Services/Content/Drafts/ContentDraftRepository.php' => ['contentRows', 'fieldsOf', 'find', 'findMany', 'pending', 'update'],
        'core/Services/Content/Drafts/EditorDraftProvider.php' => ['row'],
        'core/Services/Content/Drafts/TranslationDraftProvider.php' => ['apply'],
        'core/Services/Content/EditLockService.php' => ['storedRow'],
        'core/Services/Content/Notes/ContentNoteAccess.php' => ['content'],
        'core/Services/Content/Notes/ContentNoteBlocks.php' => ['storedText'],
        'core/Services/Content/Notes/ContentNoteRepository.php' => ['anchored', 'delete', 'find', 'mentionIds', 'mentions', 'ofContent'],
        'core/Services/Content/Releases/ReleasableEntity.php' => ['lockRow', 'row'],
        'core/Services/Content/Releases/ReleasableTranslation.php' => ['lockRow'],
        'core/Services/Content/Releases/ReleaseRepository.php' => ['itemsOf', 'titles'],
        'core/Services/Content/Translation/TranslationRepository.php' => ['addRevision', 'find', 'latestRevision', 'revision', 'revisions', 'states', 'textsOf'],
        'core/Services/Content/Types/ContentEntryRepository.php' => ['stored'],
        'core/Services/Content/Types/ContentEntryRevisions.php' => ['find', 'list', 'record'],
        'core/Services/EditorialCalendarService.php' => ['loadMoveRow'],
        'core/Services/FeatureHooks/SponsoredContentHooks.php' => ['loadStoredRow'],
        'core/Services/PostRevisionService.php' => ['buildSnapshotFromPost', 'getPreviousRevision', 'getRevision', 'listRevisions'],
        'core/Services/TranslationStatusService.php' => ['loadRow'],
        'core/Services/Trash/AbstractContentTrashProvider.php' => ['fetchRow'],
    ],
    // Gibt keinen Titel, Text oder Link aus: Nummern nach einer Prüfung, belegte Adressen, Stand eines schon geöffneten Inhalts.
    'ohne Auskunft' => [
        'admin/modules/pages/PagesModule.php' => ['getExistingPageIds', 'isLocalizedSlugTaken', 'isSlugTaken', 'pageExists', 'pageIdsWithOtherStatus', 'withoutTrashedPages'],
        'admin/modules/posts/PostsModule.php' => ['getExistingPostIds', 'getPostCategoryIds', 'isLocalizedSlugTaken', 'isSlugTaken', 'postExists', 'postIdsWithOtherStatus', 'withoutTrashedPosts'],
        'core/Services/Access/AccessImpact.php' => ['groups'],
        'core/Services/Access/ContentAccess.php' => ['complete', 'hiddenIds', 'readableHidden', 'readableIds'],
        'core/Services/Accessibility/AccessibilityReportService.php' => ['isVisible'],
        'core/Services/Content/Approval/ApprovalRunService.php' => ['open', 'openLocales'],
        'core/Services/Content/ContentWorkflow.php' => ['expiryError', 'requiredFieldError'],
        'core/Services/Content/Drafts/ContentDraftRepository.php' => ['countFor', 'listOf', 'pendingCondition', 'pendingCounts', 'pendingIds', 'pendingInLocales', 'states', 'withEnglishText'],
        'core/Services/Content/PostTags.php' => ['slugTaken'],
        'core/Services/Content/Releases/ReleaseRepository.php' => ['count', 'counts', 'drafts', 'find', 'openFor', 'page', 'scheduledBetween'],
        'core/Services/Content/Translation/TranslationRepository.php' => ['slugTaken', 'trashNote'],
        'core/Services/Content/Types/ContentEntryRepository.php' => ['slugTaken', 'typeOf'],
        'core/Services/PostRevisionService.php' => ['getLatestFingerprint', 'getLatestStatus', 'hasRecentRevisionOfType', 'hasTrackedRevisions'],
        'core/Services/Trash/AbstractContentTrashProvider.php' => ['isLocalizedSlugTaken', 'isSlugTaken', 'isTrashed'],
    ],
    // Nur von Seiten der Verwaltung, die Administratoren vorbehalten sind oder Konten mit Bereichsregeln ablehnen.
    'nur Verwaltung' => [
        'admin/modules/comments/CommentsModule.php' => ['askBulk'],
        'admin/modules/custom-fields/CustomFieldsModule.php' => ['usage'],
        'admin/modules/hub/HubSitesModule.php' => ['pageSlugExists'],
        'admin/modules/knowledgebase/KnowledgebaseModule.php' => ['getDashboardData'],
        'admin/modules/legal/CookieManagerModule.php' => ['runScanner'],
        'admin/modules/legal/LegalSitesModule.php' => ['cleanupLegacyNotices', 'getData', 'getPublishedPageIds', 'localizedPageData'],
        'admin/modules/menus/MenuEditorModule.php' => ['getPages'],
        'admin/modules/newsletter/NewsletterDigestForm.php' => ['available', 'tags', 'topics'],
        'admin/modules/posts/PostsModule.php' => ['countAssignedPostsForCategory', 'getCategoryAdminData', 'reassignPostsFromDeletedCategory'],
        'admin/modules/seo/SeoSuiteModule.php' => ['loadFirstTaxonomySample'],
        'admin/modules/settings/SettingsModule.php' => ['ensureUniqueSlug', 'findExistingContentMatch', 'migrateDraftUrls', 'repairImportedSlugs'],
        'admin/modules/subscriptions/SubscriptionSettingsModule.php' => ['fetchPublishedPageIds', 'fetchPublishedPages'],
        'admin/modules/translations/TranslationsModule.php' => ['localeConflict', 'localeData', 'termsContext', 'textOverview'],
        'admin/modules/users/RoleAreasModule.php' => ['contents'],
        'core/Services/Access/AccessExchange.php' => ['rows'],
        'core/Services/Access/AccessRuleRepository.php' => ['assign', 'countEffective', 'mentions', 'replace'],
        'core/Services/CmsAuthPageService.php' => ['getPageOptions'],
        'core/Services/CommentService.php' => ['countComments', 'getComments'],
        'core/Services/Content/Types/ContentTypeRepository.php' => ['all', 'delete', 'entryCounts', 'prefixError'],
        'core/Services/ContentChangesService.php' => ['unionSql', 'users'],
        'core/Services/Downloads/DownloadStatsService.php' => ['sourceTitles'],
        'core/Services/Downloads/DownloadUsageService.php' => ['rebuild', 'usagesFor'],
        'core/Services/Exchange/ContentEntryExchangeProvider.php' => ['countExport', 'exchangeAuthorIds', 'exportBatch', 'idBySlug'],
        'core/Services/Exchange/ContentExchangeService.php' => ['authors'],
        'core/Services/Exchange/ContentRowExchangeProvider.php' => ['countExport', 'exportBatch', 'idBySlug', 'reconcileSponsorship', 'resolveTerm', 'slugEnTaken', 'withTermSlugs', 'write'],
        'core/Services/Exchange/CustomFieldGroupExchangeProvider.php' => ['exchangeAuthorIds'],
        'core/Services/IndexingService.php' => ['getRecentContentUrls'],
        'core/Services/Links/LinkReplacer.php' => ['draftTexts'],
        'core/Services/Links/LinkSources.php' => ['hubTemplates', 'ids', 'load', 'removeVanished', 'termDescriptions', 'translations'],
        'core/Services/Media/MediaUsageIndex.php' => ['completeScope'],
        'core/Services/Media/Usage/ContentTableReferenceExtractor.php' => ['describeMany', 'ids', 'load'],
        'core/Services/MediaUsageService.php' => ['fetchFeaturedRows', 'fetchPages', 'fetchPosts'],
        'core/Services/Newsletter/NewsletterDigestPosts.php' => ['find', 'hasViews', 'load', 'pick', 'unavailable'],
        'core/Services/RedirectService.php' => ['getAvailablePageTargets', 'getAvailablePostTargets'],
        'core/Services/SEO/PostSeoMetaCsvService.php' => ['findPost', 'getExportRows'],
        'core/Services/SEO/SeoAuditService.php' => ['getAuditRows'],
        'core/Services/SiteTable/SiteTableContentSource.php' => ['loadAdminPages', 'loadAdminPosts'],
        'core/Services/SystemService.php' => ['checkDatabaseTables', 'getCMSStatistics'],
        'core/Services/Trash/HubSiteTrashProvider.php' => ['isSlugTaken'],
        'core/Services/UserDataExporter.php' => ['collect'],
    ],
    // Liefert nur, was Besucher sehen, oder den eigenen Bereich eines Mitglieds.
    'öffentlich' => [
        'core/Services/Access/MemberContents.php' => ['items', 'scheduled', 'sources'],
        'core/PageManager.php' => ['search', 'storedPageBySlug'],
        'core/Router.php' => ['latestReachedPublication', 'redirectLegacyEnglishPostSlug'],
        'core/Routing/PublicRouter.php' => ['commentLocale', 'resolveCommentRedirect'],
        'core/Routing/RedirectGate.php' => ['post'],
        'core/Routing/ThemeArchiveRepository.php' => ['computeCategoryPostCounts', 'computeTagOverview', 'hasUndatedPublishedPosts', 'nextScheduledPublication', 'publicTermCondition'],
        'core/Routing/ThemeRouter.php' => ['addTranslatedTermMatches', 'buildLocalizedPostSearchClause', 'hiddenPick', 'redirectToArchive', 'redirectToSourceLanguage', 'renderAuthorPage', 'renderBlogIndex', 'renderBlogSingle', 'renderCategoryArchive', 'renderTagArchive', 'resolveAuthorPageProfile', 'termHasArchive', 'translatedSearchSource'],
        'core/Services/CmsAuthPageService.php' => ['resolvePageLink'],
        'core/Services/CommentService.php' => ['isCommentablePost'],
        'core/Services/Content/CustomFields/CustomFieldReferences.php' => ['users'],
        'core/Services/Content/SponsoredContentService.php' => ['loadMetaJson'],
        'core/Services/Content/Translation/EnglishTextReader.php' => ['publishedPageSlugs'],
        'core/Services/Content/Translation/MenuLocalizer.php' => ['archives', 'localizedSlugs', 'resolve'],
        'core/Services/Content/Translation/TranslationRepository.php' => ['availabilitySql', 'findIdBySlug', 'prime', 'publishedSlugsFor'],
        'core/Services/Content/Types/ContentEntryRepository.php' => ['countPublic', 'lastPublicChange', 'publicRows', 'storedBySlug', 'storedPublic'],
        'core/Services/Cookies/CookiePage.php' => ['post'],
        'core/Services/FeedService.php' => ['serveRssFeed'],
        'core/Services/Knowledgebase/Repository/EntryRepository.php' => ['getFallbackRelatedPosts', 'getRelatedPosts', 'newestPostIds'],
        'core/Services/Knowledgebase/Support/RequestInspector.php' => ['isPostSingleRequest'],
        'core/Services/Links/InternalLinkAdvisor.php' => ['bodies', 'source'],
        'core/Services/Links/InternalLinkResolver.php' => ['countPosts', 'findPost', 'term'],
        'core/Services/Links/SlugSuggestions.php' => ['slugs'],
        'core/Services/MemberContentService.php' => ['getContentStats', 'getFavoritePosts', 'getRecentComments', 'isPublishedPost'],
        'core/Services/PublicApi/ApiContentReader.php' => ['addresses', 'availableLocales', 'changedSql', 'page', 'rows', 'tags', 'termsOf'],
        'core/Services/RedirectService.php' => ['getPageTargetUrl', 'getPostTargetUrl'],
        'core/Services/SEO/AiCrawlerService.php' => ['pages', 'posts'],
        'core/Services/SEO/SeoSitemapService.php' => ['getEnglishPageSitemapEntries', 'getEnglishPostSitemapEntries', 'getImageSitemapEntries', 'getNewsSitemapEntries', 'getPageSitemapEntries', 'getPostSitemapEntries', 'getTranslatedSitemapEntries', 'loadTranslationCanonicals', 'resolveHomepageLastmod'],
        'core/Services/SearchService.php' => ['fetchRowsByIds', 'registerDefaultIndices', 'updateDocument', 'withoutLockedMatches'],
        'core/Services/SiteTable/SiteTableContentSource.php' => ['loadPages', 'loadPagesByCategory', 'loadPagesByIds', 'loadPosts', 'loadPostsByCategory', 'loadPostsByIds'],
        'core/Services/SiteTable/SiteTableExportGuard.php' => ['inPublicCustomField', 'inPublicTexts'],
        'orders.php' => ['cms_checkout_resolve_page_link'],
    ],
    // Läuft ohne Konto oder gehört zu einem Vorgang des CMS (Cron, Update, Sicherung, Löschen eines Kontos).
    'Kern' => [
        'core/Bootstrap.php' => ['initializeCore'],
        'core/Ops/ScheduledPages.php' => ['remember', 'report'],
        'core/SchemaManager.php' => ['ensureSiteTableSlugs', 'ensureUserMetaUniqueKey', 'repairViewCounterUpdatedAt'],
        'core/Services/BackupService.php' => ['countRowsInConnection', 'foreignTablesOfStatement', 'logBackup', 'writeDatabaseDumpBody'],
        'core/Services/CommentService.php' => ['notifyAdminForPendingComment'],
        'core/Services/Content/Approval/ApprovalRunService.php' => ['keepDuring', 'withoutRun'],
        'core/Services/Content/CollaborationData.php' => ['deleteChildren', 'deleteOrphans', 'remove'],
        'core/Services/Content/ContentExpiryService.php' => ['processDueReviews', 'processExpired'],
        'core/Services/Content/ContentWorkflow.php' => ['migrateCapabilities'],
        'core/Services/Content/Drafts/ContentDraftRepository.php' => ['deleteOrphans', 'interrupted', 'rewriteTexts'],
        'core/Services/Content/Notes/ContentNoteRepository.php' => ['dueForReminder'],
        'core/Services/Content/PublicationClock.php' => ['next'],
        'core/Services/Content/Releases/ReleaseRepository.php' => ['due', 'keepDuring', 'unfinished'],
        'core/Services/Content/Translation/EnglishTextReader.php' => ['rows'],
        'core/Services/Content/Translation/EnglishTextWriter.php' => ['write'],
        'core/Services/Content/Translation/TranslationMirror.php' => ['pending'],
        'core/Services/FeatureHooks/ReusableBlockHooks.php' => ['idsWithBlocks', 'index'],
        'core/Services/IndexingService.php' => ['buildContentIndexNowUrls', 'queueNewlyPublishedContent'],
        'core/Services/Media/MediaReferenceRewriter.php' => ['entity', 'rewriteRows'],
        'core/Services/Media/UploadPathRepairService.php' => ['__construct'],
        'core/Services/PostRevisionService.php' => ['prune'],
        'core/Services/RedirectService.php' => ['releaseForContent'],
        'core/Services/RevisionMaintenanceService.php' => ['perContent', 'prune'],
        'core/Services/SiteTimeZone.php' => ['shiftTable'],
        'core/Services/Trash/AbstractContentTrashProvider.php' => ['expiredIds'],
        'core/Services/UserDataEraser.php' => ['eraseEditor', 'eraseRemovedAccounts'],
    ],
    // Liest eine andere Tabelle; die Suche sieht nur eine Variable.
    'andere Tabelle' => [
        'core/Services/Content/Access/RuleFlags.php' => ['exists'],
        'core/Services/Content/Approval/ApprovalStages.php' => ['writeTypes'],
        'core/Services/Content/CustomFields/CustomFieldDefinitionRepository.php' => ['groups'],
        'core/Services/Content/Translation/HubTranslationService.php' => ['copy', 'map', 'prime'],
        'core/Services/Content/Translation/TermTranslationService.php' => ['all', 'occupied', 'save', 'slugTaken'],
        'core/Services/DashboardService.php' => ['getOrderStats', 'getSessionStats'],
        'core/Services/Downloads/DownloadStatsService.php' => ['aggregate', 'rateLimitRetryAfter'],
        'core/Services/PublicApi/ApiClientService.php' => ['all', 'authenticate', 'countPurgeableUsage', 'failed', 'find', 'forToken', 'usage'],
        'core/Services/ReusableBlocks/ReusableBlockService.php' => ['insertUnused'],
    ],
];

T::run('T461-51 Die Suche findet neue Abfragen', static function (): void {
    foreach ([
        'SQL mit Namen' => '$db->get_results("SELECT title FROM {$p}posts WHERE id = ?");',
        'JOIN über mehrere Zeilen' => '$db->get_results("SELECT 1 FROM {$p}users u\n LEFT JOIN {$this->db->getPrefix()}content_entries e ON e.id = u.id");',
        'zusammengesetzter Name' => '$db->get_var("SELECT COUNT(*) FROM {$this->prefix}" . ($seite ? "pages" : "posts") . " WHERE 1");',
        'Name aus einer Variablen' => '$tabelle = "pages"; $db->execute("SELECT id FROM {$this->prefix}{$tabelle} WHERE 1");',
        'Arbeitsfassungen' => '$db->get_var("SELECT COUNT(*) FROM {$p}content_drafts");',
    ] as $name => $code) {
        T::same(['neueAbfrage'], Lesewege::in("<?php class A { function neueAbfrage(): void { {$code} } }"), $name);
    }
    T::same([], Lesewege::in('<?php function andere() { $db->execute("UPDATE {$p}posts SET title = ?"); $db->get_var("SELECT 1 FROM {$p}post_categories"); $db->get_var("SELECT 1 FROM {$p}community_posts"); /* FROM posts */ }'), 'Schreiben, andere Tabellen und Kommentare zählen nicht');
});

T::run('T461-51 Jede Abfrage im Quelltext hat eine Behandlung', static function (): void {
    $wurzel = (string) realpath(dirname(__DIR__, 2) . '/CMS');
    $bekannt = [];
    foreach (LESEN as $behandlung => $dateien) {
        foreach ($dateien as $datei => $funktionen) {
            // Wer den Bereich in der Abfrage begrenzt, nennt ihn auch.
            T::check($behandlung !== 'Bereich' || preg_match('/RightsScope|ReviewScope|RightsActor|ContentRights|AccessibilityScope/', (string) file_get_contents($wurzel . '/' . $datei)) === 1, 'begrenzt den Bereich: ' . $datei);
            foreach ($funktionen as $funktion) {
                T::check(!isset($bekannt["{$datei}::{$funktion}"]), "nur einmal zugeordnet: {$datei}::{$funktion}");
                $bekannt["{$datei}::{$funktion}"] = $behandlung;
            }
        }
    }
    $gefunden = Lesewege::alle($wurzel);
    T::check(count($gefunden) > 250, 'Suche liest den Quelltext', (string) count($gefunden));
    T::same([], array_values(array_diff($gefunden, array_keys($bekannt))), 'keine Abfrage ohne Behandlung');
    T::same([], array_values(array_diff(array_keys($bekannt), $gefunden)), 'keine Zuordnung ohne Fundstelle');
});
