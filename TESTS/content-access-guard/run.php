<?php
/**
 * Zugriffsregeln im Quelltext (Release 4.6.1, K461-24): ein Dienst für alle Wege. Ohne Datenbank.
 *
 * - Nur `core/Services/Access` vergleicht Regeln. Andere Stellen fragen `ContentAccess`; Ausnahmen stehen mit Grund in ERLAUBT.
 * - Jeder Ausgabeweg nennt in WEGE die Funktion mit der Prüfung und den Abschnitt der Testgruppe, der ihn über HTTP oder im Dienst prüft.
 * - Jede öffentliche Abfrage aus `TESTS/content-rights-paths/lesewege.php` gehört zu einem Weg oder gibt keinen Text aus (OHNE_TEXT).
 *
 * Neue Abfrage in der Meldung? Zeilen mit `ContentAccess::redactRows()` oder `cms_content_access_rows()` prüfen, den Weg eintragen und einen
 * Testfall ergänzen. Gibt sie weder Text noch Auszug oder Feldwerte aus, gehört sie mit Grund zu OHNE_TEXT.
 *
 * Aufruf: php TESTS/content-access-guard/run.php [-v]
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/TestRunner.php';

T::$verbose = in_array('-v', $argv ?? [], true);

/** LESEN und Lesewege */
require dirname(__DIR__) . '/content-rights-paths/lesewege.php';

final class Regelvergleich
{
    private const OHNE = ['cache', 'assets', 'lang', 'uploads', 'logs', 'core/Services/Access'];
    private const ARTEN = [
        // Spalte oder Eigenschaft mit der Nummer der Regel gegen einen Wert halten, in PHP und in SQL
        'Nummer' => '/(?:access_rule_id|accessRuleId)[\'"`\])]*\s*(?:\?\?\s*[\w\'"]+\s*\)?\s*)?(?:===|!==|==|!=|<=?(?!\?)|>=?(?!\w)|\bIN\b|\bIS\b|\bNOT\b|\bBETWEEN\b)/i',
        'Nummer in SQL' => '/access_rule_id`?\s*=\s*(?:\?|:|\d|\{|\$|[a-z]\w*\.)/i',
        // Bedingungen selbst auswerten
        'Bedingung' => '/->isMetBy\(|[=!]==?\s*(?:\w*\\\\)*AccessRule::(?:LOGGED_IN|ROLE|GROUP|PLAN|ANY_PLAN)\b|\bAccessRule::(?:LOGGED_IN|ROLE|GROUP|PLAN|ANY_PLAN)\s*[=!]==?/',
        // Gruppen und Pakete einer Person selbst lesen
        'Mitgliedschaft' => '/\bMembership::(?!flush\b|class\b)\w+/',
        // Regel am Block selbst lesen
        'Block' => '/\[[\'"]tunes[\'"]\]\[[\'"]cmsAccess[\'"]\]|->cmsAccess\b|\$tunes\[[\'"]cmsAccess[\'"]\]/',
    ];

    /** @return list<string> Arten der Vergleiche im Quelltext, ohne Kommentare */
    public static function in(string $quelltext): array
    {
        $code = implode('', array_map(static fn (PhpToken $token): string => $token->is([T_COMMENT, T_DOC_COMMENT]) ? ' ' : $token->text, PhpToken::tokenize($quelltext)));

        return array_keys(array_filter(self::ARTEN, static fn (string $muster): bool => preg_match($muster, $code) === 1));
    }

    /** @return list<string> „Datei: Art“ */
    public static function alle(string $wurzel): array
    {
        $gefunden = [];
        foreach (new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($wurzel, FilesystemIterator::SKIP_DOTS),
            static fn (SplFileInfo $datei): bool => !$datei->isDir() || !in_array(substr($datei->getPathname(), strlen($wurzel) + 1), self::OHNE, true)
        )) as $datei) {
            if (str_ends_with($datei->getPathname(), '.php')) {
                foreach (self::in((string) file_get_contents($datei->getPathname())) as $art) {
                    $gefunden[] = substr($datei->getPathname(), strlen($wurzel) + 1) . ': ' . $art;
                }
            }
        }
        sort($gefunden);

        return $gefunden;
    }
}

/** Stelle => Grund. Keine davon entscheidet, wer einen Inhalt lesen darf. */
const ERLAUBT = [
    'core/Services/Content/Types/ContentTypeRepository.php: Nummer' => 'behält die Vorgabe beim Speichern des Inhaltstyps',
    'core/Services/Exchange/AccessRuleExchangeProvider.php: Bedingung' => 'ersetzt beim Export Nummern durch Namen',
    'core/Services/Content/Access/RuleFlags.php: Nummer' => 'Merker, ob es überhaupt Regeln gibt',
    'admin/modules/subscriptions/OrdersModule.php: Mitgliedschaft' => 'Export der Nutzung: Rang, wenn ein Konto mehrere Abos hat',
    'admin/modules/subscriptions/PackagesModule.php: Mitgliedschaft' => 'Zahl der Konten mit Zugang je Paket',
    'admin/modules/users/UsersModule.php: Mitgliedschaft' => 'angezeigtes Paket eines Kontos wie bei den Limits',
    'core/Services/Payments/PaymentService.php: Mitgliedschaft' => 'Rang der kündbaren Abos eines Mitglieds',
    'core/Services/Downloads/DownloadService.php: Mitgliedschaft' => 'eigene Stufen der Downloads, dieselben Pakete',
    'core/SubscriptionManager.php: Mitgliedschaft' => 'Stichtag laufender Abos an einer Stelle',
    'includes/functions/membership.php: Mitgliedschaft' => 'Helfer für die Anzeige von Paketen und Gruppen, kein Urteil',
    'core/Services/EditorJs/EditorJsSanitizer.php: Block' => 'prüft die Schreibweise der Angabe beim Speichern',
    'core/Services/AI/EditorJsTranslationPipeline.php: Block' => 'behält die Angabe beim Übersetzen',
];

/** Gruppe => Weg => [Stellen „Datei::Funktion“ => Aufruf der Prüfung, Testgruppe, Abschnitt] */
const WEGE = [
    'Website und Listen' => [
        'Beitrag' => [['core/Routing/ThemeRouter.php::renderBlogSingle' => 'ContentAccess::redact('], 'content-access-output', 'Einzelansichten'],
        'Seite' => [['core/Router.php::dispatchDynamicPage' => 'ContentAccess::redact(', 'core/Routing/ThemeRouter.php::renderPageFallback' => 'ContentAccess::redact('], 'content-access-output', 'Einzelansichten'],
        'Eigener Eintrag' => [['core/Services/Content/Types/ContentEntryController.php::renderEntry' => 'ContentAccess::redact(', 'core/Services/Content/Types/ContentEntryController.php::single' => 'ContentGate::decide('], 'content-access-output', 'Einzelansichten'],
        'Privat mit Regel' => [['core/Routing/ContentGate.php::decide' => 'ContentAccess::decide('], 'content-access-output', 'Privat mit Regel'],
        'Gemeinsame Ausgabe' => [['core/Router.php::prepareRenderableContent' => 'readableContent(', 'core/Router.php::readableContent' => 'ContentAccess::decide('], 'content-access-output', 'Zweite Sicherung'],
        'PDF' => [['core/Routing/ThemeRouter.php::renderBlogSingle' => 'ContentAccess::redact('], 'content-access-output', 'kein PDF ohne Zugang'],
        'Blog und Archive' => [['core/Routing/ThemeRouter.php::renderBlogIndex' => 'ContentAccess::redactRows(', 'core/Routing/ThemeRouter.php::renderCategoryArchive' => 'ContentAccess::redactRows(', 'core/Routing/ThemeRouter.php::renderTagArchive' => 'ContentAccess::redactRows(', 'core/Routing/ThemeRouter.php::renderAuthorPage' => 'ContentAccess::redactRows('], 'content-access-output', 'Listen, Archive, Startseite'],
        'Suche im Archiv' => [['core/Routing/ThemeRouter.php::buildLocalizedPostSearchClause' => 'ContentAccess::fullTextSql(', 'core/Routing/ThemeRouter.php::buildLocalizedPostSearchHaystack' => 'ContentAccess::redact('], 'content-access-output', 'Suche im Archiv'],
        'Übersicht eigener Typen' => [['core/Services/Content/Types/ContentEntryController.php::archive' => 'ContentAccess::redactRows(', 'core/Services/Content/Types/ContentEntryRepository.php::publicWhere' => 'ContentAccess::listSql('], 'content-access-output', 'Listen, Archive, Startseite'],
        'Startseite, Karten, Widgets, 404' => [['themes/cms-default/functions.php::meridian_localize_post_rows' => 'cms_content_access_rows(', 'themes/cms-default/functions.php::meridian_post_list_where' => 'cms_content_access_list_sql('], 'content-access-output', 'Listen, Archive, Startseite, Fehlerseite'],
        'Kennzeichen in Karten' => [['themes/cms-default/functions.php::meridian_access_badge' => 'cms_content_access_badge('], 'content-access-theme', 'Kennzeichen in Karten und Listen'],
        'Weiterleitung' => [['core/Routing/PublicRouter.php::resolveCommentRedirect' => 'ContentAccess::listSql(', 'core/Routing/ThemeRouter.php::renderBlogSingle' => 'ContentGate::decide('], 'content-access-output', 'Umleitungen und Urteil'],
    ],
    'Suche' => [
        'Seitensuche' => [['core/Routing/ThemeRouter.php::searchPostsForQuery' => 'ContentAccess::listSql(', 'core/Routing/ThemeRouter.php::searchPagesForQuery' => 'ContentAccess::listSql(', 'core/Routing/ThemeRouter.php::readableSearchResults' => 'ContentAccess::redactRows('], 'content-access-output', 'Suche ohne Index'],
        'Suchdienst, Felder, Übersetzungen' => [['core/Services/SiteSearchService.php::searchTable' => 'ContentAccess::fullTextSql('], 'content-access-output', 'Suche ohne Index'],
        'Volltextindex' => [['core/Services/SiteSearchService.php::indexCandidates' => 'ContentAccess::readableIds(', 'core/Services/SearchService.php::searchAll' => 'ContentAccess::redactRows(', 'core/Services/SearchService.php::withoutLockedMatches' => 'ContentAccess::redactRows(', 'core/Services/FeatureHooks/SearchIndexHooks.php::appendIndexResults' => 'ContentAccess::readableIds('], 'content-access-output', 'Suche mit Index'],
        'Aufbau des Index' => [['core/Services/SearchService.php::updateDocument' => 'ContentAccess::withoutRuledBlocks(', 'core/Services/SiteSearchService.php::plainText' => 'ContentAccess::withoutRuledBlocks('], 'content-access-output', 'Index mit getrenntem Feld'],
        'Anbieter' => [['core/Services/Search/AbstractTableSearchProvider.php::documentsForViewer' => 'ContentAccess::redactRows('], 'content-access-output', 'Suche mit Index'],
        'Suche der API' => [['core/Routing/ThemeRouter.php::searchPublicIds' => 'ContentAccess::asGuest('], 'content-access-channels', 'öffentliche API'],
    ],
    'Feed, Sitemap, Suchmaschinen' => [
        'Feed' => [['core/Services/FeedService.php::serveRssFeed' => 'ContentAccess::asGuest(', 'core/Services/FeedService.php::publicFeedItems' => 'ContentAccess::redactRows('], 'content-access-channels', 'Feed in beiden Arten'],
        'Sitemaps' => [['core/Services/SEO/SeoSitemapService.php::getNewsSitemapEntries' => 'ContentAccess::indexedRows('], 'content-access-channels', 'T461-73 Sitemaps'],
        'Sitemap der Inhaltstypen' => [['core/Services/Content/Types/EntrySitemapProvider.php::entriesOf' => 'ContentAccess::indexedRows('], 'content-access-channels', 'Inhaltstypen, Meldedienste und llms.txt'],
        'llms.txt' => [['core/Services/SEO/AiCrawlerService.php::posts' => 'self::readable(', 'core/Services/SEO/AiCrawlerService.php::pages' => 'self::readable(', 'core/Services/SEO/AiCrawlerService.php::readable' => 'ContentAccess::fullTextSql('], 'content-access-channels', 'Inhaltstypen, Meldedienste und llms.txt'],
        'Meldedienste' => [['core/Services/IndexingService.php::buildIndexNowUrlsFromRow' => 'ContentAccess::indexedRows('], 'content-access-channels', 'Inhaltstypen, Meldedienste und llms.txt'],
        'Beschreibung und strukturierte Daten' => [['core/Services/SEO/SeoHeadRenderer.php::getCurrentSeoPayload' => 'ContentAccess::isTeaserRow('], 'content-access-channels', 'Beschreibung und Stellenanzeige'],
    ],
    'API und Vorschau' => [
        'Öffentliche API' => [['core/Services/PublicApi/ApiController.php::run' => 'ContentAccess::asGuest(', 'core/Services/PublicApi/ApiContentReader.php::rows' => 'ContentAccess::redactRows(', 'core/Services/PublicApi/ApiContentReader.php::localize' => 'ContentAccess::redact(', 'core/Services/PublicApi/ApiContentReader.php::addresses' => 'ContentAccess::indexedSql('], 'content-access-channels', 'öffentliche API'],
        'Medien der API' => [['core/Services/PublicApi/ApiMediaReader.php::queryPaths' => 'ContentAccess::fullTextSql('], 'content-access-channels', 'Medien der API'],
        'Ältere API' => [['core/Api.php::readablePageView' => 'ContentAccess::asGuest(', 'core/PageManager.php::search' => 'ContentAccess::redactRows('], 'content-access-output', 'Ältere API'],
        'Vorschau-Links' => [['core/Router.php::previewContent' => 'AccessPreview::render('], 'content-access-channels', 'Vorschau-Links zeigen alles'],
        'Vorschau als Gast' => [['core/Routing/ThemeRouter.php::renderPostPreview' => 'AccessPreview::row(', 'core/Routing/ThemeRouter.php::renderPagePreview' => 'AccessPreview::row(', 'core/Services/Content/Types/ContentEntryController.php::renderEntry' => 'AccessPreview::row('], 'content-access-preview', 'drei Ansichten'],
    ],
    'Einbettungen' => [
        'Tabellen und Hub' => [['core/Services/SiteTable/SiteTableContentSource.php::loadPages' => 'ContentAccess::columnsSql(', 'core/Services/SiteTable/SiteTableContentSource.php::loadPagesByCategory' => 'ContentAccess::columnsSql(', 'core/Services/SiteTable/SiteTableContentSource.php::loadPagesByIds' => 'ContentAccess::columnsSql(', 'core/Services/SiteTable/SiteTableContentSource.php::loadPosts' => 'ContentAccess::columnsSql(', 'core/Services/SiteTable/SiteTableContentSource.php::loadPostsByCategory' => 'ContentAccess::columnsSql(', 'core/Services/SiteTable/SiteTableContentSource.php::loadPostsByIds' => 'ContentAccess::columnsSql('], 'content-access-channels', 'Tabellen aus Inhalten'],
        'Tabellenexport' => [['core/Services/SiteTable/SiteTableExportGuard.php::publicWhere' => 'ContentAccess::fullTextSql(', 'core/Services/SiteTable/SiteTableExportGuard.php::inPublicTexts' => '$this->publicWhere(', 'core/Services/SiteTable/SiteTableExportGuard.php::inPublicCustomField' => 'ContentAccess::redact('], 'content-access-channels', 'Export einer Tabelle'],
        'Wiederverwendbare Blöcke' => [['core/Services/ReusableBlocks/ReusableBlockService.php::render' => 'ContentAccess::filterBlocks('], 'content-access-channels', 'wiederverwendbarer Block'],
        'Beschreibung eines Downloads' => [['core/Services/Downloads/DownloadFrontendController.php::single' => 'ContentAccess::filterBlocks('], 'content-access-channels', 'Kopierter Block in der Beschreibung'],
        'Kopierte Blöcke außerhalb von Inhalten' => [['core/Services/Knowledgebase/Service/SectionContent.php::renderSection' => 'ContentAccess::filterBlocks(', 'core/Services/Forms/FormRenderer.php::richText' => 'ContentAccess::filterBlocks(',
            'core/Services/SiteTable/SiteTableHubRenderer.php::renderCardSummary' => 'ContentAccess::filterBlocks(', 'core/Services/SiteTable/SiteTableHubRenderer.php::buildHubMetaDescription' => 'ContentAccess::withoutRuledBlocks(',
            'member/includes/class-member-controller.php::sanitizeWysiwygProfileFieldValue' => 'ContentAccess::withoutRuledBlocks('], 'content-access-channels', 'Kopierte Blöcke außerhalb von Inhalten'],
        'Newsletter' => [['core/Services/Newsletter/NewsletterDigestPosts.php::load' => 'ContentAccess::asGuest(', 'core/Services/Newsletter/NewsletterDigestPosts.php::item' => 'ContentAccess::redact('], 'content-access-channels', 'Newsletter'],
        'Kommentare' => [['core/Services/CommentService.php::isReadable' => 'ContentAccess::decide(', 'core/Services/CommentService.php::isCommentablePost' => '$this->isReadable('], 'content-access-output', 'Kommentare'],
        'Deine Inhalte' => [['core/Services/Access/MemberContents.php::sources' => 'ContentAccess::memberSql(', 'core/Services/Access/MemberContents.php::items' => 'ContentAccess::decideRows('], 'content-access-schedule', 'K462-19 „Deine Inhalte“'],
        'Nachricht über neu freie Inhalte' => [['core/Services/Access/MemberDigest.php::run' => 'MemberContents::scheduled(', 'core/Services/Access/MemberDigest.php::opened' => 'ContentAccess::decideRows('], 'membership-admin', 'Sammelnachricht'],
        'Merkliste und eigene Kommentare' => [['core/Services/MemberContentService.php::getFavoritePosts' => '$this->withoutHidden(', 'core/Services/MemberContentService.php::getRecentComments' => '$this->withoutHidden(', 'core/Services/MemberContentService.php::withoutHidden' => 'ContentAccess::decideRows('], 'content-access-channels', 'Merkliste und eigene Kommentare'],
        'Wissensdatenbank' => [['core/Services/Knowledgebase/Repository/EntryRepository.php::getRelatedPosts' => 'ContentAccess::redactRows(', 'core/Services/Knowledgebase/Repository/EntryRepository.php::getFallbackRelatedPosts' => 'ContentAccess::redactRows('], 'content-access-channels', 'Wissensdatenbank'],
        'Blockregeln auf der Website' => [['core/Router.php::readableContent' => 'ContentAccess::filterBlocks('], 'content-access-blocks', 'nur für, nicht für'],
    ],
    'Export und fremde Abfragen' => [
        'Export und Import' => [['core/Services/Exchange/ContentExchangeService.php' => 'AccessExchange::export('], 'content-access-exchange', 'Regel fehlt'],
        'Lesedienste für Themes und Plugins' => [['core/PageManager.php::getPage' => '$this->readable(', 'core/PageManager.php::getPageBySlug' => '$this->readable(', 'core/PageManager.php::readable' => 'ContentAccess::delivered(', 'core/PageManager.php::getRevisions' => 'ContentAccess::delivered(',
            'core/Services/Content/Types/ContentEntryRepository.php::find' => 'ContentAccess::delivered(', 'core/Services/Content/Types/ContentEntryRepository.php::findBySlug' => 'ContentAccess::delivered(', 'core/Services/Content/Types/ContentEntryRepository.php::listPublic' => 'ContentAccess::redactRows(',
            'core/Services/Content/Translation/EnglishTextReader.php::find' => 'self::readable(', 'core/Services/Content/Translation/EnglishTextReader.php::match' => 'self::readable(', 'core/Services/Content/Translation/EnglishTextReader.php::readable' => 'ContentAccess::delivered('], 'content-access-output', 'Lesedienste des Kerns'],
        'Zeitangabe auf allen Wegen' => [['core/Services/Access/ContentAccess.php::judge' => 'AccessSchedule::ofRow(', 'core/Services/Access/ContentAccess.php::readable' => 'AccessSchedule::sql('], 'content-access-schedule', 'T462-13 gemeinsame Ausgaben'],
        'Themes und Plugins' => [['core/Database.php' => 'ContentColumnWatch::'], 'content-access-watch', 'Ungeprüfte Abfragen werden gemeldet'],
    ],
];

/** Öffentliche Abfragen ohne Text, Auszug und Feldwerte oder mit der Prüfung im Aufrufer: Grund => Stellen */
const OHNE_TEXT = [
    'lädt nur; der Aufrufer in WEGE prüft' => [
        'core/Services/Access/MemberContents.php::scheduled',
        'core/PageManager.php::storedPageBySlug', 'core/Services/Content/Types/ContentEntryRepository.php::storedBySlug', 'core/Services/Content/Types/ContentEntryRepository.php::storedPublic',
        'core/Services/Content/Types/ContentEntryRepository.php::publicRows', 'core/Services/SearchService.php::fetchRowsByIds', 'core/Services/SearchService.php::registerDefaultIndices',
        'core/Services/PublicApi/ApiContentReader.php::page', 'core/Routing/ThemeRouter.php::translatedSearchSource', 'core/Services/Content/Translation/TranslationRepository.php::prime',
        'core/Services/SEO/SeoSitemapService.php::getEnglishPageSitemapEntries', 'core/Services/SEO/SeoSitemapService.php::getEnglishPostSitemapEntries', 'core/Services/SEO/SeoSitemapService.php::getImageSitemapEntries',
        'core/Services/SEO/SeoSitemapService.php::getPageSitemapEntries', 'core/Services/SEO/SeoSitemapService.php::getPostSitemapEntries', 'core/Services/SEO/SeoSitemapService.php::getTranslatedSitemapEntries',
    ],
    'nur Adressen, Nummern oder ob es den Inhalt gibt' => [
        'core/Router.php::redirectLegacyEnglishPostSlug', 'core/Routing/PublicRouter.php::commentLocale', 'core/Routing/RedirectGate.php::post', 'core/Routing/ThemeArchiveRepository.php::publicTermCondition',
        'core/Routing/ThemeRouter.php::addTranslatedTermMatches', 'core/Routing/ThemeRouter.php::hiddenPick', 'core/Routing/ThemeRouter.php::redirectToArchive', 'core/Routing/ThemeRouter.php::redirectToSourceLanguage', 'core/Routing/ThemeRouter.php::termHasArchive',
        'core/Services/Content/Translation/EnglishTextReader.php::publishedPageSlugs', 'core/Services/Content/Translation/MenuLocalizer.php::archives', 'core/Services/Content/Translation/MenuLocalizer.php::localizedSlugs',
        'core/Services/Content/Translation/MenuLocalizer.php::resolve', 'core/Services/Content/Translation/TranslationRepository.php::availabilitySql', 'core/Services/Content/Translation/TranslationRepository.php::findIdBySlug',
        'core/Services/Content/Translation/TranslationRepository.php::publishedSlugsFor', 'core/Services/Knowledgebase/Repository/EntryRepository.php::newestPostIds', 'core/Services/Knowledgebase/Support/RequestInspector.php::isPostSingleRequest',
        'core/Services/Links/InternalLinkResolver.php::findPost', 'core/Services/Links/InternalLinkResolver.php::term', 'core/Services/Links/SlugSuggestions.php::slugs', 'core/Services/MemberContentService.php::isPublishedPost',
        'core/Services/PublicApi/ApiContentReader.php::availableLocales', 'core/Services/RedirectService.php::getPageTargetUrl', 'core/Services/RedirectService.php::getPostTargetUrl',
        'core/Services/SEO/SeoSitemapService.php::loadTranslationCanonicals',
    ],
    'nur Zahlen und Zeiten' => [
        'core/Router.php::latestReachedPublication', 'core/Routing/ThemeArchiveRepository.php::computeCategoryPostCounts', 'core/Routing/ThemeArchiveRepository.php::computeTagOverview',
        'core/Routing/ThemeArchiveRepository.php::hasUndatedPublishedPosts', 'core/Routing/ThemeArchiveRepository.php::nextScheduledPublication', 'core/Services/Content/Types/ContentEntryRepository.php::countPublic',
        'core/Services/Content/Types/ContentEntryRepository.php::lastPublicChange', 'core/Services/Links/InternalLinkResolver.php::countPosts', 'core/Services/MemberContentService.php::getContentStats',
        'core/Services/PublicApi/ApiContentReader.php::changedSql', 'core/Services/SEO/SeoSitemapService.php::resolveHomepageLastmod',
    ],
    'Namen von Autoren und Begriffen, Werbekennzeichnung' => [
        'core/Routing/ThemeRouter.php::resolveAuthorPageProfile', 'core/Services/Content/CustomFields/CustomFieldReferences.php::users', 'core/Services/Content/SponsoredContentService.php::loadMetaJson',
        'core/Services/PublicApi/ApiContentReader.php::tags', 'core/Services/PublicApi/ApiContentReader.php::termsOf',
    ],
    'Linkvorschläge in der Redaktion, nennt nur vorhandene Links' => ['core/Services/Links/InternalLinkAdvisor.php::bodies', 'core/Services/Links/InternalLinkAdvisor.php::source'],
    'Seiten, die keine Regel tragen (Cookies, Rechtstexte, Anmeldung, Bestellung)' => ['core/Services/CmsAuthPageService.php::resolvePageLink', 'core/Services/Cookies/CookiePage.php::post', 'orders.php::cms_checkout_resolve_page_link'],
];

$wurzel = (string) realpath(dirname(__DIR__, 2) . '/CMS');

/** Rumpf einer Funktion ohne Kommentare, ohne Funktionsnamen die ganze Datei; leer, wenn es sie nicht gibt */
$rumpf = static function (string $stelle) use ($wurzel): string {
    [$datei, $funktion] = explode('::', $stelle, 2) + [1 => ''];
    $tokens = is_file("{$wurzel}/{$datei}") ? PhpToken::tokenize((string) file_get_contents("{$wurzel}/{$datei}")) : [];
    $tokens = array_values(array_filter($tokens, static fn (PhpToken $token): bool => !$token->is([T_COMMENT, T_DOC_COMMENT])));
    if ($funktion === '') {
        return implode('', array_column($tokens, 'text'));
    }
    foreach ($tokens as $n => $token) {
        if (!$token->is(T_FUNCTION) || ($tokens[$n + 2]->text ?? '') !== $funktion) {
            continue;
        }
        $text = '';
        for ($tiefe = 0, $i = $n; isset($tokens[$i]); $i++) {
            $text .= $tokens[$i]->text;
            $tiefe += $tokens[$i]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES]) || $tokens[$i]->text === '{' ? 1 : 0;
            if ($tokens[$i]->text === '}' && --$tiefe === 0) {
                return $text;
            }
        }
    }

    return '';
};

T::run('K461-24 Die Suche erkennt einen eigenen Vergleich', static function (): void {
    foreach ([
        'Nummer' => ['if ((int) $row["access_rule_id"] === 3) {}', '$db->get_results("SELECT title FROM {$p}posts WHERE access_rule_id IS NULL");', 'if (($row[\'access_rule_id\'] ?? 0) > 0) {}', 'if ($type->accessRuleId !== null) {}'],
        'Nummer in SQL' => ['$db->get_var("SELECT 1 FROM {$p}posts WHERE p.access_rule_id = ?");', '$sql = "access_rule_id = {$id}";'],
        'Bedingung' => ['if ($rule->isMetBy(1, "member", $a, $b)) {}', 'if ($c["kind"] === AccessRule::PLAN) {}'],
        'Mitgliedschaft' => ['$plans = Membership::plans($userId);'],
        'Block' => ['if ($block["tunes"]["cmsAccess"]["rule"] === 3) {}'],
    ] as $art => $beispiele) {
        foreach ($beispiele as $code) {
            T::check(in_array($art, Regelvergleich::in('<?php ' . $code), true), "{$art}: {$code}");
        }
    }
    T::same([], Regelvergleich::in('<?php /* access_rule_id = 3 */ $values["access_rule_id"] = 3; $a = ["access_rule_id" => null]; ContentAccess::decide($row, "post"); Membership::flush();'), 'Zuweisungen, Kommentare und der Dienst zählen nicht');
});

T::run('K461-24 Kein Regelvergleich außerhalb von Services/Access', static function () use ($wurzel): void {
    $gefunden = Regelvergleich::alle($wurzel);
    T::same([], array_values(array_diff($gefunden, array_keys(ERLAUBT))), 'keine neue Stelle');
    T::same([], array_values(array_diff(array_keys(ERLAUBT), $gefunden)), 'keine Ausnahme ohne Fundstelle');
});

T::run('K461-24 Jeder Ausgabeweg hat eine Prüfung und einen Testfall', static function () use ($rumpf): void {
    foreach (WEGE as $gruppe => $wege) {
        foreach ($wege as $weg => [$stellen, $tests, $abschnitt]) {
            foreach ($stellen as $stelle => $aufruf) {
                T::check(str_contains($rumpf($stelle), $aufruf), "{$gruppe}, {$weg}: {$stelle} ruft {$aufruf}…) auf");
            }
            $quelltext = implode("\n", array_map(static fn (string $datei): string => (string) file_get_contents($datei), glob(dirname(__DIR__) . "/{$tests}/*.php") ?: []));
            T::check(preg_match("/(?:T::run|\\\$section)\\(['\"][^'\"]*" . preg_quote($abschnitt, '/') . '/u', $quelltext) === 1, "{$weg}: Abschnitt „{$abschnitt}“ in {$tests}");
        }
    }
});

T::run('K461-24 Jede öffentliche Abfrage gehört zu einem Weg', static function () use ($wurzel): void {
    $wege = [];
    foreach (WEGE as $gruppe) {
        foreach ($gruppe as [$stellen]) {
            $wege += $stellen;
        }
    }
    $ohne = array_merge(...array_values(OHNE_TEXT));
    $offen = [];
    foreach (LESEN['öffentlich'] as $datei => $funktionen) {
        foreach ($funktionen as $funktion) {
            $offen[] = "{$datei}::{$funktion}";
        }
    }
    T::same([], array_values(array_diff($offen, array_keys($wege), $ohne)), 'keine Abfrage ohne Zuordnung');
    T::same([], array_values(array_diff($ohne, $offen)), 'keine Zuordnung ohne Abfrage');
    T::same([], array_values(array_intersect($ohne, array_keys($wege))), 'keine Abfrage doppelt zugeordnet');
});

T::finish('content-access-guard');
