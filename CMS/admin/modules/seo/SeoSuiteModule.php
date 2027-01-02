<?php
declare(strict_types=1);

if (!defined('ABSPATH')) {
	exit;
}

use CMS\Database;
use CMS\AuditLogger;
use CMS\Http\BulkAction;
use CMS\Services\AnalyticsService;
use CMS\Services\CsvExchange;
use CMS\Services\IndexingService;
use CMS\Services\Content\Drafts\ContentDraftService;
use CMS\Services\Content\Drafts\DraftKey;
use CMS\Services\Content\Translation\LocaleRegistry;
use CMS\Services\Links\InternalLinkAdvisor;
use CMS\Services\Links\LinkCheckService;
use CMS\Services\Links\LinkReplacer;
use CMS\Services\Links\LinkTarget;
use CMS\Services\RedirectService;
use CMS\Services\SEO\PostSeoMetaCsvService;
use CMS\Services\SEO\SearchEngineVerification;
use CMS\Services\SEOService;
use CMS\Services\SeoAnalysisService;
use CMS\Services\SeoTrendService;

final class SeoSuiteModule
{
	private const POST_META_CSV_MAX_BYTES = 5 * 1024 * 1024;

	private const META_DEFAULTS = [
		'seo_site_title_format' => '%%title%% %%sep%% %%sitename%%',
		'seo_title_separator' => '|',
		'seo_analysis_min_words' => '300',
		'seo_analysis_sentence_words' => '24',
		'seo_analysis_paragraph_words' => '120',
		'seo_default_robots_index' => '1',
		'seo_default_robots_follow' => '1',
		'seo_self_referencing_canonical' => '1',
		'seo_homepage_title' => '',
		'seo_homepage_description' => '',
		'seo_meta_description' => '',
	];

	private const SOCIAL_DEFAULTS = [
		'seo_social_default_og_type' => 'website',
		'seo_social_default_image' => '',
		'seo_social_default_twitter_card' => 'summary_large_image',
		'seo_social_brand_name' => '',
		'seo_social_facebook_page' => '',
		'seo_social_twitter_profile' => '',
	];

	private const SCHEMA_DEFAULTS = [
		'seo_schema_organization_enabled' => '1',
		'seo_schema_breadcrumb_enabled' => '1',
		'seo_schema_person_enabled' => '1',
		'seo_schema_org_name' => '',
		'seo_schema_org_logo' => '',
	];

	private const TECHNICAL_DEFAULTS = [
		'seo_technical_auto_redirect_slug' => '1',
		'seo_technical_hreflang_enabled' => '1',
		'seo_technical_noindex_archives' => '0',
		'seo_technical_noindex_tags' => '0',
		'seo_technical_pagination_rel' => '1',
		// Linkregel für als Anzeige gekennzeichnete Beiträge (4.3.5, D435-06): externe Links zusätzlich nofollow.
		'seo_sponsored_add_nofollow' => '1',
		// Sichtbarer Werbehinweis „(Werbung)“ hinter Werbelinks nicht gekennzeichneter Beiträge (4.3.5, D435-18), Standard aus.
		'seo_sponsored_link_marker' => '0',
		'seo_custom_header_code' => '',
	];

	private const SEARCH_ENGINE_DEFAULTS = [
		'seo_indexnow_key' => '',
		'seo_indexnow_key_file' => '',
		'seo_indexnow_auto_submit' => '0',
		'seo_analytics_gsc_property' => '',
		'seo_verification_google' => '',
		'seo_verification_bing' => '',
		'seo_verification_yandex' => '',
		'seo_verification_seznam' => '',
		'seo_verification_naver' => '',
		'seo_verification_baidu' => '',
	];

	private const ANALYTICS_DEFAULTS = [
		'seo_analytics_ga4_id' => '',
		'seo_analytics_matomo_url' => '',
		'seo_analytics_matomo_site_id' => '1',
		'seo_analytics_gtm_id' => '',
		'seo_analytics_fb_pixel_id' => '',
		'seo_analytics_exclude_admins' => '1',
		'seo_analytics_respect_dnt' => '1',
		'seo_analytics_anonymize_ip' => '1',
		'seo_analytics_consent_mode' => '1',
		'seo_analytics_web_vitals_enabled' => '1',
		'seo_analytics_web_vitals_sample_rate' => '100',
	];

	private const SITEMAP_EXTRA_DEFAULTS = [
		'seo_sitemap_image_enabled' => '1',
		'seo_sitemap_news_enabled' => '0',
		'seo_sitemap_news_publication_name' => '365CMS',
		'seo_sitemap_news_language' => 'de',
		// Als Anzeige gekennzeichnete Beiträge nicht in news.xml (4.3.5, D435-17), Standard an.
		'seo_sitemap_news_exclude_sponsored' => '1',
	];

	private const MAX_INDEXING_URLS = 100;
	private const ALLOWED_SUBMISSION_TARGETS = ['indexnow', 'google'];
	private const ALLOWED_OG_TYPES = ['website', 'article', 'profile'];
	private const ALLOWED_TWITTER_CARDS = ['summary', 'summary_large_image'];

	private const ALLOWED_CHANGEFREQ = [
		'always',
		'hourly',
		'daily',
		'weekly',
		'monthly',
		'yearly',
		'never',
	];

	/** Beispielzeilen in den Bereichen Meta und Schema. */
	private const EXAMPLE_ROWS = 8;

	private Database $db;
	private string $prefix;
	private SEOService $seoService;
	private SeoAnalysisService $analysisService;
	private AnalyticsService $analyticsService;
	private IndexingService $indexingService;
	private RedirectService $redirectService;
	private SeoTrendService $trendService;
	private ?array $knownSiteAuthorities = null;

	public function __construct()
	{
		$this->db = Database::instance();
		$this->prefix = $this->db->getPrefix();
		$this->seoService = SEOService::getInstance();
		$this->analysisService = SeoAnalysisService::getInstance();
		$this->analyticsService = AnalyticsService::getInstance();
		$this->indexingService = IndexingService::getInstance();
		$this->redirectService = RedirectService::getInstance();
		$this->trendService = SeoTrendService::getInstance();
	}

	public function getData(string $section = 'dashboard'): array
	{
		$context = $this->buildSectionContext();
		$overview = $context['overview'];
		$decoratedAuditRows = $context['audit_rows'];

		return [
			'section' => $section,
			'overview' => $overview,
			'dashboard' => $this->getDashboardData($decoratedAuditRows, $overview),
			'analytics' => $this->getAnalyticsData(),
			'audit' => $this->getAuditData($decoratedAuditRows),
			'meta' => $this->getMetaData($decoratedAuditRows),
			'social' => $this->getSocialData($decoratedAuditRows),
			'schema' => $this->getSchemaData($decoratedAuditRows),
			'sitemap' => $this->getSitemapData($decoratedAuditRows),
			'technical' => $this->getTechnicalData($decoratedAuditRows),
			'search_engines' => $this->getSearchEnginesData(),
		];
	}

	public function getSectionData(string $section = 'dashboard'): array
	{
		$section = strtolower(trim($section));

		// Benötigt keine Audit-Auswertung aller Inhalte.
		if ($section === 'search_engines') {
			return [
				'section' => 'search_engines',
				'search_engines' => $this->getSearchEnginesData(),
			];
		}

		if ($section === 'broken_links') {
			return ['section' => 'broken_links', 'broken_links' => $this->getBrokenLinksData($_GET)];
		}

		if ($section === 'internal_links') {
			return ['section' => 'internal_links', 'internal_links' => $this->getInternalLinksData($_GET)];
		}

		// Analysen zeigen Aufrufzahlen, keine Inhalte.
		if ($section === 'analytics') {
			return ['section' => 'analytics', 'analytics' => $this->getAnalyticsData()];
		}

		// Meta und Schema zeigen nur wenige Beispiele; dafür müssen nicht alle Inhalte geladen und bewertet werden.
		$context = $this->buildSectionContext(in_array($section, ['meta', 'schema'], true) ? self::EXAMPLE_ROWS : null);
		$overview = $context['overview'];
		$decoratedAuditRows = $context['audit_rows'];

		return match ($section) {
			'dashboard' => [
				'section' => 'dashboard',
				'overview' => $overview,
				'dashboard' => $this->getDashboardData($decoratedAuditRows, $overview),
			],
			'audit' => [
				'section' => 'audit',
				'overview' => $overview,
				'audit' => $this->getAuditData($decoratedAuditRows, $_GET),
			],
			'meta' => [
				'section' => 'meta',
				'meta' => $this->getMetaData($decoratedAuditRows),
			],
			'social' => [
				'section' => 'social',
				'social' => $this->getSocialData($decoratedAuditRows),
			],
			'schema' => [
				'section' => 'schema',
				'schema' => $this->getSchemaData($decoratedAuditRows),
			],
			'sitemap' => [
				'section' => 'sitemap',
				'sitemap' => $this->getSitemapData($decoratedAuditRows),
			],
			'technical' => [
				'section' => 'technical',
				'technical' => $this->getTechnicalData($decoratedAuditRows),
			],
			default => $this->getData($section),
		};
	}

	public function handleAction(string $section, string $action, array $post): array
	{
		return match ($action) {
			'regenerate_sitemap', 'regenerate_sitemap_bundle' => $this->regenerateSitemapBundle(),
			'submit_indexing_urls' => $this->submitIndexingUrls($post),
			'submit_recent_content_indexnow' => $this->submitRecentContentIndexNow($post),
			'delete_google_url' => $this->deleteGoogleUrl($post),
			'save_google_access_token' => $this->saveGoogleAccessToken($post),
			'clear_google_access_token' => $this->clearGoogleAccessToken(),
			'save_templates' => $this->saveMetaTemplates($post),
			'save_sitemap_settings' => $this->saveSitemapSettings($post),
			'save_meta_defaults' => $this->saveMetaDefaults($post),
			'save_social_defaults' => $this->saveSocialDefaults($post),
			'save_schema_defaults' => $this->saveSchemaDefaults($post),
			'save_technical_settings' => $this->saveTechnicalSettings($post),
			'save_search_engine_settings' => $this->saveSearchEngineSettings($post),
			'generate_indexnow_key' => $this->generateIndexNowKey($post),
			'write_indexnow_key_file' => $this->writeIndexNowKeyFile(),
			'flush_indexnow_queue' => $this->flushIndexNowQueue(),
			'clear_indexnow_queue' => $this->clearIndexNowQueue(),
			'run_link_check' => LinkCheckService::getInstance()->runManually(),
			'save_link_check_settings' => $this->saveLinkCheckSettings($post),
			'recheck_link' => LinkCheckService::getInstance()->recheck((int)($post['target_id'] ?? 0)),
			'ignore_link' => LinkCheckService::getInstance()->setIgnored((int)($post['target_id'] ?? 0), true),
			'unignore_link' => LinkCheckService::getInstance()->setIgnored((int)($post['target_id'] ?? 0), false),
			'replace_link' => (new LinkReplacer(LinkCheckService::getInstance()))->apply((int)($post['target_id'] ?? 0), (string)($post['new_url'] ?? ''), (int)(\CMS\Auth::getCurrentUser()->id ?? 0)),
			'redirect_link' => $this->redirectLink($post),
			'bulk_links' => $this->bulkLinks($post),
			'save_analytics_settings' => $this->saveAnalyticsSettings($post),
			'save_audit_item' => $this->saveAuditItem($post),
			'save_robots' => $this->saveRobotsTxt(),
			'save_ai_crawlers' => $this->saveAiCrawlers($post),
			default => ['success' => false, 'error' => 'Unbekannte SEO-Aktion für Bereich „' . $section . '“.'],
		};
	}

	public function streamPostMetaCsvExport(): never
	{
		$refused = \CMS\Services\Content\Access\ContentRights::siteWideRefusal();
		if ($refused !== null) {
			$_SESSION['admin_alert'] = ['type' => 'danger', 'message' => $refused];
			header('Location: /admin/seo-meta', true, 303);
			exit;
		}
		$rows = PostSeoMetaCsvService::getInstance()->getExportRows();

		AuditLogger::instance()->log(
			AuditLogger::CAT_SETTING,
			'seo.post_meta.export.csv',
			'SEO-Metadaten der Beiträge wurden als CSV exportiert.',
			'post',
			null,
			['format' => 'csv', 'rows' => count($rows)],
			'info'
		);

		CsvExchange::stream('beitraege-seo-metadaten', PostSeoMetaCsvService::EXPORT_COLUMNS, $rows);
	}

	public function importPostMetaCsv(mixed $file): array
	{
		try {
			$content = CsvExchange::readUploadedFile($file, self::POST_META_CSV_MAX_BYTES);
		} catch (\InvalidArgumentException $e) {
			return ['success' => false, 'error' => $e->getMessage()];
		}

		if (function_exists('set_time_limit')) {
			set_time_limit(300);
		}

		$result = PostSeoMetaCsvService::getInstance()->importFromCsv($content);

		AuditLogger::instance()->log(
			AuditLogger::CAT_SETTING,
			'seo.post_meta.import.csv',
			'SEO-Metadaten der Beiträge wurden per CSV importiert.',
			'post',
			null,
			array_merge(['format' => 'csv'], is_array($result['summary'] ?? null) ? $result['summary'] : []),
			!empty($result['success']) ? 'info' : 'warning'
		);

		return $result;
	}

	public function regenerateSitemapBundle(): array
	{
		try {
			$bundleSaved = (bool)$this->seoService->saveSitemapBundle();
			$lastError = $this->sanitizeLogValue((string)$this->seoService->getLastSitemapError(), 240);

			if (!$bundleSaved) {
				AuditLogger::instance()->log(
					AuditLogger::CAT_SETTING,
					'seo.sitemap.regenerate_failed',
					'Sitemap-Bundle konnte nicht geschrieben werden',
					'seo',
					null,
					['reason' => $lastError],
					'warning'
				);
			}

			return $bundleSaved
				? ['success' => true, 'message' => 'Sitemap-Bundle neu generiert.']
				: ['success' => false, 'error' => 'Sitemap-Bundle konnte nicht geschrieben werden. Bitte Serverrechte und Zielverzeichnis prüfen.'];
		} catch (\Throwable $e) {
			AuditLogger::instance()->log(
				AuditLogger::CAT_SETTING,
				'seo.sitemap.regenerate_exception',
				'Sitemap-Bundle-Generierung fehlgeschlagen',
				'seo',
				null,
				['exception' => $this->sanitizeLogValue($e->getMessage(), 240)],
				'error'
			);

			return ['success' => false, 'error' => 'Sitemap-Bundle konnte nicht generiert werden. Bitte Logs prüfen.'];
		}
	}

	public function saveRobotsTxt(): array
	{
		return $this->seoService->saveRobotsTxt()
			? ['success' => true, 'message' => 'robots.txt wurde aktualisiert.']
			: ['success' => false, 'error' => 'robots.txt konnte nicht gespeichert werden.'];
	}

	public function saveMetaTemplates(array $post): array
	{
		$rejected = new \CMS\Http\RejectedInput();
		$current = $this->loadSettings(['seo_analysis_min_words' => '300', 'seo_analysis_sentence_words' => '24', 'seo_analysis_paragraph_words' => '120']);
		$this->persistSettings([
			'seo_site_title_format' => trim((string)($post['site_title_format'] ?? self::META_DEFAULTS['seo_site_title_format'])),
			'seo_title_separator' => trim((string)($post['title_separator'] ?? self::META_DEFAULTS['seo_title_separator'])),
			'seo_analysis_min_words' => (string)$rejected->number('Min. Wörter', $post['analysis_min_words'] ?? null, 100, PHP_INT_MAX, (int)$current['seo_analysis_min_words']),
			'seo_analysis_sentence_words' => (string)$rejected->number('Max. Wörter pro Satz', $post['analysis_sentence_words'] ?? null, 12, PHP_INT_MAX, (int)$current['seo_analysis_sentence_words']),
			'seo_analysis_paragraph_words' => (string)$rejected->number('Max. Wörter pro Absatz', $post['analysis_paragraph_words'] ?? null, 40, PHP_INT_MAX, (int)$current['seo_analysis_paragraph_words']),
		]);

		return $rejected->result('Meta-Vorlagen und Analyse-Schwellen gespeichert.');
	}

	public function saveMetaDefaults(array $post): array
	{
		$this->persistSettings([
			'seo_homepage_title' => trim((string)($post['homepage_title'] ?? '')),
			'seo_homepage_description' => trim((string)($post['homepage_description'] ?? '')),
			'seo_meta_description' => trim((string)($post['meta_description'] ?? '')),
			'seo_default_robots_index' => !empty($post['default_robots_index']) ? '1' : '0',
			'seo_default_robots_follow' => !empty($post['default_robots_follow']) ? '1' : '0',
			'seo_self_referencing_canonical' => !empty($post['self_referencing_canonical']) ? '1' : '0',
		]);

		return ['success' => true, 'message' => 'Globale Meta-Standards gespeichert.'];
	}

	public function saveSocialDefaults(array $post): array
	{
		$values = [
			'seo_social_default_og_type' => $this->normalizeAllowedValue((string)($post['default_og_type'] ?? 'website'), self::ALLOWED_OG_TYPES, 'website'),
			'seo_social_default_image' => $this->normalizeOptionalUrl((string)($post['default_image'] ?? ''), true),
			'seo_social_default_twitter_card' => $this->normalizeAllowedValue((string)($post['default_twitter_card'] ?? 'summary_large_image'), self::ALLOWED_TWITTER_CARDS, 'summary_large_image'),
			'seo_social_brand_name' => trim((string)($post['brand_name'] ?? '')),
			'seo_social_facebook_page' => $this->normalizeOptionalUrl((string)($post['facebook_page'] ?? ''), false),
			'seo_social_twitter_profile' => trim((string)($post['twitter_profile'] ?? '')),
		];
		$rejected = $this->dropInvalid($values, [
			'seo_social_default_image' => ['Standardbild', $post['default_image'] ?? ''],
			'seo_social_facebook_page' => ['Facebook-Seite', $post['facebook_page'] ?? ''],
		]);
		$this->persistSettings($values);

		return ['success' => true, 'message' => 'Social-Media-Defaults gespeichert.' . $rejected];
	}

	public function saveSchemaDefaults(array $post): array
	{
		$values = [
			'seo_schema_organization_enabled' => !empty($post['organization_enabled']) ? '1' : '0',
			'seo_schema_breadcrumb_enabled' => !empty($post['breadcrumb_enabled']) ? '1' : '0',
			'seo_schema_person_enabled' => !empty($post['person_enabled']) ? '1' : '0',
			'seo_schema_org_name' => trim((string)($post['org_name'] ?? '')),
			'seo_schema_org_logo' => $this->normalizeOptionalUrl((string)($post['org_logo'] ?? ''), true),
		];
		$rejected = $this->dropInvalid($values, [
			'seo_schema_org_logo' => ['Logo der Organisation', $post['org_logo'] ?? ''],
		]);
		$this->persistSettings($values);

		return ['success' => true, 'message' => 'Schema-Standards gespeichert.' . $rejected];
	}

	public function saveTechnicalSettings(array $post): array
	{
		$this->persistSettings([
			'seo_technical_auto_redirect_slug' => !empty($post['auto_redirect_slug']) ? '1' : '0',
			'seo_technical_hreflang_enabled' => !empty($post['hreflang_enabled']) ? '1' : '0',
			'seo_technical_noindex_archives' => !empty($post['noindex_archives']) ? '1' : '0',
			'seo_technical_noindex_tags' => !empty($post['noindex_tags']) ? '1' : '0',
			'seo_technical_pagination_rel' => !empty($post['pagination_rel']) ? '1' : '0',
			'seo_sponsored_add_nofollow' => !empty($post['sponsored_add_nofollow']) ? '1' : '0',
			'seo_sponsored_link_marker' => !empty($post['sponsored_link_marker']) ? '1' : '0',
		]);

		// Altlast: frei eingegebener Head-Code wird nur noch angezeigt und kann hier entfernt werden.
		// Neuer Head-Code gehört in den Theme-Customizer (Erweitert → eigener Head-Code).
		if (!empty($post['clear_legacy_header_code'])) {
			$this->persistSettings(['seo_custom_header_code' => '']);
		}

		return ['success' => true, 'message' => 'Technische SEO-Einstellungen gespeichert.'];
	}

	/**
	 * Speichert IndexNow-Key, Root-Keydatei, automatische Meldung, Search-Console-Property
	 * und die Verifizierungscodes der Webmaster-Tools.
	 */
	public function saveSearchEngineSettings(array $post): array
	{
		$rawIndexNowKey = trim((string)($post['indexnow_key'] ?? ''));
		$indexNowKey = $this->normalizeIndexNowKey($rawIndexNowKey);
		if ($rawIndexNowKey !== '' && $indexNowKey === '') {
			return ['success' => false, 'error' => 'Der IndexNow-API-Key ist ungültig. Erlaubt sind 8–128 Zeichen: Buchstaben (a-z, A-Z), Zahlen (0-9) und Bindestriche.'];
		}

		$availableRootTxtFiles = $this->indexingService->getIndexNowRootTxtFiles();
		$rawIndexNowKeyFile = trim((string)($post['indexnow_key_file'] ?? ''));
		$indexNowKeyFile = $this->normalizeIndexNowKeyFile($rawIndexNowKeyFile, $availableRootTxtFiles);
		if ($rawIndexNowKeyFile !== '' && $indexNowKeyFile === '') {
			return ['success' => false, 'error' => 'Die ausgewählte Root-TXT-Datei ist ungültig oder nicht mehr vorhanden.'];
		}

		$gscProperty = $this->normalizeSearchConsoleProperty((string)($post['gsc_property'] ?? ''));
		if ($gscProperty === null) {
			return ['success' => false, 'error' => 'Die Search-Console-Property ist ungültig. Erlaubt sind „sc-domain:example.de“ oder eine URL-Präfix-Property wie „https://www.example.de/“.'];
		}

		$verificationInput = is_array($post['verification'] ?? null) ? $post['verification'] : [];
		$verificationValues = [];
		$verificationErrors = [];
		foreach (SearchEngineVerification::ENGINES as $engine => $definition) {
			$normalized = SearchEngineVerification::normalizeCode($engine, (string)($verificationInput[$engine] ?? ''));
			if ($normalized['error'] !== '') {
				$verificationErrors[] = $normalized['error'];
				continue;
			}
			$verificationValues[$definition['option']] = $normalized['value'];
		}

		if ($verificationErrors !== []) {
			return ['success' => false, 'error' => implode(' ', $verificationErrors)];
		}

		$autoSubmit = !empty($post['indexnow_auto_submit']);

		$this->persistSettings(array_merge([
			'seo_indexnow_key' => $indexNowKey,
			'seo_indexnow_key_file' => $indexNowKeyFile,
			'seo_indexnow_auto_submit' => $autoSubmit ? '1' : '0',
			'seo_analytics_gsc_property' => $gscProperty,
		], $verificationValues));

		AuditLogger::instance()->log(
			AuditLogger::CAT_SETTING,
			'seo.search_engines.saved',
			'Suchmaschinen-Einstellungen gespeichert',
			'seo',
			null,
			[
				'indexnow_key_set' => $indexNowKey !== '',
				'indexnow_auto_submit' => $autoSubmit,
				'verifications' => array_keys(array_filter($verificationValues, static fn(string $value): bool => $value !== '')),
			],
			'info'
		);

		$indexNowStatus = $this->indexingService->getIndexNowConfigurationStatus();
		$message = 'Suchmaschinen-Einstellungen gespeichert.';

		if (!$indexNowStatus['key_available']) {
			$message .= ' IndexNow ist noch nicht aktiv, da kein API-Key hinterlegt ist.';
		} elseif ($indexNowStatus['key_source'] !== 'database') {
			$message .= ' Aktiver IndexNow-Key stammt aus: ' . $indexNowStatus['key_source_label'] . '.';
		} elseif ($indexNowStatus['selected_root_file'] !== '' && !$indexNowStatus['selected_root_file_valid']) {
			$message .= ' Die ausgewählte IndexNow-TXT-Datei wurde gespeichert, besteht die Prüfung aber noch nicht vollständig.';
		} elseif ($indexNowStatus['selected_root_file'] !== '') {
			$message .= ' Die ausgewählte IndexNow-TXT-Datei wurde erfolgreich geprüft.';
		} else {
			$message .= ' Die dynamische IndexNow-Keydatei ist aktiv; optional kann zusätzlich eine physische Root-TXT-Datei gewählt werden.';
		}

		if ($autoSubmit && !$indexNowStatus['key_protocol_valid']) {
			$message .= ' Die automatische Meldung startet erst, wenn ein gültiger IndexNow-Key gespeichert ist.';
		}

		return ['success' => true, 'message' => $message];
	}

	/**
	 * Erzeugt einen neuen IndexNow-Key (hexadezimal, kryptografisch zufällig), speichert ihn
	 * und legt optional die Keydatei `{key}.txt` im Web-Root ab.
	 */
	public function generateIndexNowKey(array $post): array
	{
		$length = (int)($post['indexnow_key_length'] ?? IndexingService::INDEXNOW_KEY_DEFAULT_LENGTH);
		if ($length < IndexingService::INDEXNOW_KEY_MIN_LENGTH || $length > IndexingService::INDEXNOW_KEY_MAX_LENGTH) {
			return ['success' => false, 'error' => 'Die Key-Länge muss zwischen 8 und 128 Zeichen liegen.'];
		}

		$previousKey = $this->indexingService->getIndexNowKey();

		try {
			$newKey = $this->indexingService->generateIndexNowKey($length);
		} catch (\Throwable) {
			return ['success' => false, 'error' => 'Es konnte kein sicherer Zufallswert für den IndexNow-Key erzeugt werden.'];
		}

		$writeFile = !empty($post['indexnow_write_root_file']);
		$removePrevious = !empty($post['indexnow_remove_previous_file']);
		$fileResult = null;
		$removedPreviousFile = false;
		if ($writeFile) {
			$fileResult = $this->indexingService->writeIndexNowKeyFile($newKey, $removePrevious ? $previousKey : '');
			$removedPreviousFile = (bool)($fileResult['removed_previous'] ?? false);
		} elseif ($removePrevious && $previousKey !== '' && $previousKey !== $newKey) {
			$removedPreviousFile = $this->indexingService->removeIndexNowKeyFile($previousKey);
		}

		$keyFile = ($fileResult['success'] ?? false) ? (string)$fileResult['file'] : '';

		$this->persistSettings([
			'seo_indexnow_key' => $newKey,
			'seo_indexnow_key_file' => $keyFile,
		]);

		AuditLogger::instance()->log(
			AuditLogger::CAT_SETTING,
			'seo.indexnow.key_generated',
			'IndexNow-API-Key neu erzeugt',
			'seo',
			null,
			[
				'length' => $length,
				'root_file_written' => (bool)($fileResult['success'] ?? false),
				'previous_file_removed' => $removedPreviousFile,
			],
			'info'
		);

		$message = 'Neuer IndexNow-Key mit ' . $length . ' Zeichen erzeugt und gespeichert.';
		if ($fileResult === null) {
			$keyLocation = $this->indexingService->getIndexNowKeyLocation($newKey);
			$message .= ' Die Keydatei wird dynamisch unter ' . ($keyLocation !== '' ? $keyLocation : '/' . $newKey . '.txt') . ' ausgeliefert.';
			if ($removedPreviousFile) {
				$message .= ' Die Keydatei des vorherigen Keys wurde entfernt.';
			}
		} elseif ($fileResult['success']) {
			$message .= ' Keydatei „' . $fileResult['file'] . '“ wurde im Root-Verzeichnis abgelegt.';
			if ($removedPreviousFile) {
				$message .= ' Die Keydatei des vorherigen Keys wurde entfernt.';
			}
		} else {
			return [
				'success' => false,
				'error' => $message . ' Die Keydatei konnte nicht abgelegt werden: ' . $fileResult['error'],
			];
		}

		return ['success' => true, 'message' => $message];
	}

	/**
	 * Legt für den aktuell gespeicherten Key die Keydatei `{key}.txt` im Web-Root ab und wählt sie aus.
	 */
	public function writeIndexNowKeyFile(): array
	{
		$key = $this->indexingService->getIndexNowKey();
		if ($key === '') {
			return ['success' => false, 'error' => 'Es ist noch kein IndexNow-API-Key gespeichert.'];
		}

		$fileResult = $this->indexingService->writeIndexNowKeyFile($key);
		if (!$fileResult['success']) {
			return ['success' => false, 'error' => $fileResult['error']];
		}

		$this->persistSettings(['seo_indexnow_key_file' => $fileResult['file']]);

		AuditLogger::instance()->log(
			AuditLogger::CAT_SETTING,
			'seo.indexnow.key_file_written',
			'IndexNow-Keydatei im Root-Verzeichnis abgelegt',
			'seo',
			null,
			['file' => $fileResult['file']],
			'info'
		);

		return ['success' => true, 'message' => 'Keydatei „' . $fileResult['file'] . '“ wurde im Root-Verzeichnis abgelegt und ausgewählt.'];
	}

	public function saveAnalyticsSettings(array $post): array
	{
		$numbers = new \CMS\Http\RejectedInput();
		$current = $this->loadSettings(['seo_analytics_matomo_site_id' => '1', 'seo_analytics_web_vitals_sample_rate' => '100']);
		$values = [
			'seo_analytics_ga4_id' => $this->normalizeTrackingId((string)($post['ga4_id'] ?? ''), '/^G-[A-Z0-9\-]+$/i'),
			'seo_analytics_matomo_url' => $this->normalizeOptionalUrl((string)($post['matomo_url'] ?? ''), false),
			'seo_analytics_matomo_site_id' => (string)$numbers->number('Matomo Site-ID', $post['matomo_site_id'] ?? null, 1, PHP_INT_MAX, (int)$current['seo_analytics_matomo_site_id']),
			'seo_analytics_gtm_id' => $this->normalizeTrackingId((string)($post['gtm_id'] ?? ''), '/^GTM-[A-Z0-9\-]+$/i'),
			'seo_analytics_fb_pixel_id' => $this->normalizeTrackingId((string)($post['fb_pixel_id'] ?? ''), '/^[0-9]{5,20}$/'),
			'seo_analytics_exclude_admins' => !empty($post['exclude_admins']) ? '1' : '0',
			'seo_analytics_respect_dnt' => !empty($post['respect_dnt']) ? '1' : '0',
			'seo_analytics_anonymize_ip' => !empty($post['anonymize_ip']) ? '1' : '0',
			'seo_analytics_consent_mode' => !empty($post['consent_mode']) ? '1' : '0',
			'seo_analytics_web_vitals_enabled' => !empty($post['web_vitals_enabled']) ? '1' : '0',
			'seo_analytics_web_vitals_sample_rate' => (string)$numbers->number('CWV Sample-Rate', $post['web_vitals_sample_rate'] ?? null, 1, 100, (int)$current['seo_analytics_web_vitals_sample_rate']),
		];
		$rejected = $this->dropInvalid($values, [
			'seo_analytics_ga4_id' => ['GA4-Mess-ID', $post['ga4_id'] ?? ''],
			'seo_analytics_matomo_url' => ['Matomo-Adresse', $post['matomo_url'] ?? ''],
			'seo_analytics_gtm_id' => ['Tag-Manager-ID', $post['gtm_id'] ?? ''],
			'seo_analytics_fb_pixel_id' => ['Pixel-ID', $post['fb_pixel_id'] ?? ''],
		]);
		$this->persistSettings($values);

		return ['success' => true, 'message' => 'Analytics- und Tracking-Einstellungen gespeichert.' . $rejected . $numbers->note()];
	}

	public function saveSitemapSettings(array $post): array
	{
		$rejected = new \CMS\Http\RejectedInput();
		// 4.4.6: leer oder keine Zahl behält den bisherigen Wert, vorher wurde daraus 0.0.
		$priority = function (string $field, string $label, string $default) use ($post, $rejected): string {
			$current = (string)\CMS\Services\OptionStore::getInstance()->get('seo_sitemap_' . $field, $default);
			if (!is_numeric(trim(str_replace(',', '.', (string)($post[$field] ?? $current))))) {
				$rejected->reject($label);

				return $current;
			}

			return $this->normalizeSitemapPriority((string)($post[$field] ?? $current), $default);
		};
		$this->persistSettings([
			'seo_sitemap_pages_priority' => $priority('pages_priority', 'Pages Priority', '0.8'),
			'seo_sitemap_pages_changefreq' => $this->normalizeSitemapChangefreq((string)($post['pages_changefreq'] ?? 'weekly'), 'weekly'),
			'seo_sitemap_posts_priority' => $priority('posts_priority', 'Posts Priority', '0.6'),
			'seo_sitemap_posts_changefreq' => $this->normalizeSitemapChangefreq((string)($post['posts_changefreq'] ?? 'monthly'), 'monthly'),
			// Sitemap-Ping wird von Google (2023) und Bing (2022) nicht mehr angeboten → dauerhaft aus.
			'seo_sitemap_image_enabled' => !empty($post['image_enabled']) ? '1' : '0',
			'seo_sitemap_news_enabled' => !empty($post['news_enabled']) ? '1' : '0',
			'seo_sitemap_news_publication_name' => trim((string)($post['news_publication_name'] ?? '365CMS')),
			'seo_sitemap_news_language' => $this->normalizeLanguageCode((string)($post['news_language'] ?? 'de')),
			'seo_sitemap_news_exclude_sponsored' => !empty($post['news_exclude_sponsored']) ? '1' : '0',
		]);

		// FUN-410-52: neue Einstellungen gelten sofort, nicht erst nach dem nächsten Neuaufbau.
		$this->seoService->invalidateSavedSitemaps();

		return ['success' => true, 'message' => 'Sitemap-Einstellungen gespeichert.' . $rejected->note()];
	}

	private function saveAiCrawlers(array $post): array
	{
		$rewrite = \CMS\Services\SEO\AiCrawlerService::isGeneratedRobotsFile();
		$this->persistSettings(\CMS\Services\SEO\AiCrawlerService::settingsFromPost($post));
		$message = 'Einstellungen für KI-Crawler gespeichert.';
		if ($rewrite && !$this->seoService->saveRobotsTxt()) {
			$message .= ' Die robots.txt im Webroot ließ sich nicht schreiben; sie hat Vorrang und gilt unverändert.';
		}

		return ['success' => true, 'message' => $message];
	}

	public function submitIndexingUrls(array $post): array
	{
		$rawInput = (string)($post['urls'] ?? '');
		$urls = $this->parseSubmittedUrls($rawInput);
		if ($urls === []) {
			return ['success' => false, 'error' => 'Bitte mindestens eine gültige URL dieser Website angeben.'];
		}

		$rawUrls = implode("\n", $urls);
		$inputLineCount = count(array_filter(
			array_map('trim', preg_split('/\r\n|\r|\n/', $rawInput) ?: []),
			static fn(string $line): bool => $line !== ''
		));
		$ignoredCount = max(0, $inputLineCount - count($urls));
		$ignoredNote = $ignoredCount > 0
			? sprintf(' %d Eintrag/Einträge ignoriert (ungültig, doppelt, fremde Domain oder über %d URLs).', $ignoredCount, self::MAX_INDEXING_URLS)
			: '';

		$targets = $post['submission_target'] ?? [];
		$targets = is_array($targets) ? $targets : [$targets];
		$targets = array_values(array_unique(array_filter(array_map(
			fn($target): string => $this->normalizeAllowedValue((string)$target, self::ALLOWED_SUBMISSION_TARGETS, ''),
			$targets
		))));

		if ($targets === []) {
			return ['success' => false, 'error' => 'Bitte mindestens ein Ziel für die URL-Submission wählen.'];
		}

		$messages = [];
		$errors = [];

		if (in_array('indexnow', $targets, true)) {
			if ($this->indexingService->submitIndexNow($rawUrls)) {
				$messages[] = 'IndexNow: ' . $this->indexingService->getLastIndexNowResult()['message'];
			} else {
				$errors[] = 'IndexNow konnte die URLs nicht übermitteln: ' . $this->indexingService->getLastIndexNowResult()['message'];
			}
		}

		if (in_array('google', $targets, true)) {
			$accessToken = trim((string)($post['google_access_token'] ?? ''));
			if ($accessToken === '' && !$this->indexingService->hasGoogleAccessToken()) {
				$errors[] = 'Für Google fehlt ein Access-Token (weder eingegeben noch dauerhaft gespeichert).';
			} elseif ($this->indexingService->submitGoogle($rawUrls, $accessToken)) {
				$messages[] = 'Google URL Notification wurde angestoßen.';
			} else {
				$errors[] = 'Google konnte die URLs nicht verarbeiten.';
			}
		}

		if ($messages !== [] && $errors === []) {
			return ['success' => true, 'message' => implode(' ', $messages) . $ignoredNote];
		}

		if ($messages !== [] && $errors !== []) {
			return ['success' => false, 'error' => implode(' ', $messages) . ' ' . implode(' ', $errors) . $ignoredNote];
		}

		return ['success' => false, 'error' => implode(' ', $errors) . $ignoredNote];
	}

	public function submitRecentContentIndexNow(array $post): array
	{
		$range = $this->normalizeAllowedValue(
			(string)($post['recent_content_range'] ?? ''),
			array_keys($this->indexingService->getRecentContentRangeOptions()),
			''
		);

		if ($range === '') {
			return ['success' => false, 'error' => 'Bitte einen gültigen Zeitraum auswählen.'];
		}

		$targets = $post['recent_content_target'] ?? [];
		$targets = is_array($targets) ? $targets : [$targets];
		$targets = array_values(array_unique(array_filter(array_map(
			fn($target): string => $this->normalizeAllowedValue((string)$target, $this->indexingService->getRecentContentTargetOptions(), ''),
			$targets
		))));

		if ($targets === []) {
			return ['success' => false, 'error' => 'Bitte mindestens ein Ziel für die Meldung auswählen.'];
		}

		$result = $this->indexingService->submitRecentContent($range, $targets);

		if (!empty($result['success'])) {
			AuditLogger::instance()->log(
				AuditLogger::CAT_SETTING,
				'seo.indexnow.recent_content_submitted',
				'Kürzlich veröffentlichte Inhalte gemeldet',
				'seo',
				null,
				['range' => $range, 'targets' => $targets, 'count' => (int)($result['count'] ?? 0)],
				'info'
			);

			return ['success' => true, 'message' => (string)($result['message'] ?? 'Meldung wurde übermittelt.')];
		}

		return ['success' => false, 'error' => (string)($result['error'] ?? 'Meldung konnte nicht übermittelt werden.')];
	}

	public function deleteGoogleUrl(array $post): array
	{
		$url = $this->normalizeIndexingUrl((string)($post['google_delete_url'] ?? ''));
		$accessToken = trim((string)($post['google_access_token'] ?? ''));

		if ($url === '' || ($accessToken === '' && !$this->indexingService->hasGoogleAccessToken())) {
			return ['success' => false, 'error' => 'Für das Entfernen aus Google werden eine URL sowie ein Access-Token (eingegeben oder dauerhaft gespeichert) benötigt.'];
		}

		return $this->indexingService->deleteGoogle($url, $accessToken)
			? ['success' => true, 'message' => 'Google wurde über die Entfernung der URL informiert.']
			: ['success' => false, 'error' => 'Google konnte die URL nicht aus dem Index entfernen.'];
	}

	public function saveGoogleAccessToken(array $post): array
	{
		$accessToken = trim((string)($post['google_access_token'] ?? ''));
		if ($accessToken === '') {
			return ['success' => false, 'error' => 'Bitte ein Google-Access-Token eingeben.'];
		}

		if (!$this->indexingService->saveGoogleAccessToken($accessToken)) {
			return ['success' => false, 'error' => 'Google-Access-Token konnte nicht gespeichert werden.'];
		}

		AuditLogger::instance()->log(
			AuditLogger::CAT_SETTING,
			'seo.indexing.google_token_saved',
			'Google-Access-Token dauerhaft gespeichert',
			'seo',
			null,
			[],
			'info'
		);

		return ['success' => true, 'message' => 'Google-Access-Token wurde verschlüsselt gespeichert und wird künftig automatisch verwendet.'];
	}

	public function clearGoogleAccessToken(): array
	{
		if (!$this->indexingService->clearGoogleAccessToken()) {
			return ['success' => false, 'error' => 'Google-Access-Token konnte nicht entfernt werden.'];
		}

		AuditLogger::instance()->log(
			AuditLogger::CAT_SETTING,
			'seo.indexing.google_token_cleared',
			'Google-Access-Token entfernt',
			'seo',
			null,
			[],
			'info'
		);

		return ['success' => true, 'message' => 'Gespeichertes Google-Access-Token wurde entfernt.'];
	}

	/**
	 * Übermittelt die für IndexNow vorgemerkten URLs sofort (statt nach dem Speichern bzw. per Cron).
	 */
	public function flushIndexNowQueue(): array
	{
		$queueCount = count($this->indexingService->getIndexNowQueue());
		if ($queueCount === 0) {
			return ['success' => false, 'error' => 'Die IndexNow-Warteschlange ist leer.'];
		}

		$result = $this->indexingService->flushIndexNowQueue('manual');

		AuditLogger::instance()->log(
			AuditLogger::CAT_SETTING,
			'seo.indexnow.queue_flushed',
			'IndexNow-Warteschlange manuell übermittelt',
			'seo',
			null,
			[
				'queued' => $queueCount,
				'url_count' => (int)$result['url_count'],
				'status' => (int)$result['status'],
				'success' => (bool)$result['success'],
			],
			$result['success'] ? 'info' : 'warning'
		);

		return $result['success']
			? ['success' => true, 'message' => (string)$result['message']]
			: ['success' => false, 'error' => (string)$result['message']];
	}

	public function clearIndexNowQueue(): array
	{
		$queueCount = count($this->indexingService->getIndexNowQueue());
		if ($queueCount === 0) {
			return ['success' => true, 'message' => 'Die IndexNow-Warteschlange ist bereits leer.'];
		}

		if (!$this->indexingService->clearIndexNowQueue()) {
			return ['success' => false, 'error' => 'Die IndexNow-Warteschlange konnte nicht geleert werden.'];
		}

		AuditLogger::instance()->log(
			AuditLogger::CAT_SETTING,
			'seo.indexnow.queue_cleared',
			'IndexNow-Warteschlange geleert',
			'seo',
			null,
			['url_count' => $queueCount],
			'info'
		);

		return ['success' => true, 'message' => $queueCount . ' vorgemerkte URL(s) wurden aus der IndexNow-Warteschlange entfernt.'];
	}

	public function saveAuditItem(array $post): array
	{
		$contentType = (string)($post['content_type'] ?? '');
		$id = (int)($post['content_id'] ?? 0);
		if (!in_array($contentType, ['page', 'post'], true) || $id <= 0) {
			return ['success' => false, 'error' => 'Ungültiger Inhalt für das SEO-Audit.'];
		}
		$siteWide = \CMS\Services\Content\Access\ContentRights::siteWideRefusal();
		if ($siteWide !== null) {
			return ['success' => false, 'error' => $siteWide];
		}
		// Freigabepflicht (4.5.0): Diese Seite schreibt sofort in die veröffentlichte Fassung.
		$refused = ContentDraftService::getInstance()->refusal(new DraftKey($contentType, $id), \CMS\Services\ContentEditPermission::currentUserId());
		if ($refused !== null) {
			return $refused;
		}

		foreach (['canonical_url' => ['Canonical-URL', false], 'og_image' => ['OG-Bild', true], 'twitter_image' => ['Twitter-Bild', true]] as $field => [$label, $allowRelative]) {
			$input = trim((string)($post[$field] ?? ''));
			if ($input !== '' && $this->normalizeOptionalUrl($input, $allowRelative) === '') {
				return ['success' => false, 'error' => $label . ' ist keine gültige Adresse. Es wurde nichts gespeichert.'];
			}
		}

		$metaTitle = trim((string)($post['meta_title'] ?? ''));
		$tooLong = mb_strlen($metaTitle) > 255 ? 'Der Meta-Titel ist länger als 255 Zeichen.' : \CMS\Services\SEO\SeoMetaRepository::lengthError($post);
		if ($tooLong !== null) {
			return ['success' => false, 'error' => $tooLong . ' Es wurde nichts gespeichert.'];
		}

		$table = $contentType === 'page' ? 'pages' : 'posts';
		$meta = [
			'focus_keyphrase' => (string)($post['focus_keyphrase'] ?? ''),
			'keywords' => (string)($post['keywords'] ?? ''),
			'canonical_url' => $this->normalizeOptionalUrl((string)($post['canonical_url'] ?? ''), false),
			'robots_index' => !empty($post['robots_index']),
			'robots_follow' => !empty($post['robots_follow']),
			'og_title' => (string)($post['og_title'] ?? ''),
			'og_description' => (string)($post['og_description'] ?? ''),
			'og_image' => $this->normalizeOptionalUrl((string)($post['og_image'] ?? ''), true),
			'twitter_title' => (string)($post['twitter_title'] ?? ''),
			'twitter_description' => (string)($post['twitter_description'] ?? ''),
			'twitter_image' => $this->normalizeOptionalUrl((string)($post['twitter_image'] ?? ''), true),
			'twitter_card' => $this->normalizeAllowedValue((string)($post['twitter_card'] ?? ''), self::ALLOWED_TWITTER_CARDS, 'summary_large_image'),
			'schema_type' => \CMS\Services\SEO\SeoSchemaRenderer::selectableTypeFor((string)($post['schema_type'] ?? ''), $contentType),
			'sitemap_priority' => $this->normalizeSitemapPriority((string)($post['sitemap_priority'] ?? ''), ''),
			'sitemap_changefreq' => $this->normalizeSitemapChangefreq((string)($post['sitemap_changefreq'] ?? ''), ''),
			'hreflang_group' => (string)($post['hreflang_group'] ?? ''),
		];
		try {
			\CMS\Services\Community\Support\Transaction::run($this->db, function () use ($table, $metaTitle, $post, $contentType, $id, $meta): void {
				$this->db->execute(
					"UPDATE {$this->prefix}{$table} SET meta_title = ?, meta_description = ? WHERE id = ?",
					[$metaTitle, trim((string)($post['meta_description'] ?? '')), $id]
				);
				$this->seoService->saveContentMeta($contentType, $id, $meta);
			});
		} catch (\Throwable $e) {
			\CMS\Logger::instance()->withChannel('seo')->error('SEO-Daten konnten nicht gespeichert werden.', ['content_type' => $contentType, 'content_id' => $id, 'exception' => $e->getMessage()]);

			return ['success' => false, 'error' => 'SEO-Daten konnten nicht gespeichert werden. Es wurde nichts geändert.'];
		}
		// FUN-410-52: noindex, Canonical und Priorität wirken auf die gespeicherten Sitemaps.
		$this->seoService->invalidateSavedSitemaps();

		return ['success' => true, 'message' => 'SEO-Daten wurden aktualisiert.'];
	}

	private function getDashboardData(array $auditRows, array $overview): array
	{
		$topIssues = [];
		foreach ($auditRows as $row) {
			foreach ((array)($row['analysis']['rules'] ?? []) as $rule) {
				if (!empty($rule['passed'])) {
					continue;
				}
				$key = (string)($rule['label'] ?? 'Hinweis');
				if (!isset($topIssues[$key])) {
					$topIssues[$key] = 0;
				}
				$topIssues[$key]++;
			}
		}
		arsort($topIssues);

		$contentBuckets = [
			'publish_ready' => 0,
			'needs_meta' => 0,
			'needs_links' => 0,
			'needs_readability' => 0,
		];

		foreach ($auditRows as $row) {
			$analysis = (array)($row['analysis'] ?? []);
			$required = (array)($analysis['required_fields'] ?? []);
			$stats = (array)($analysis['stats'] ?? []);
			$score = (int)($analysis['score'] ?? 0);

			if ($score >= 80 && !in_array(false, $required, true)) {
				$contentBuckets['publish_ready']++;
			}
			if (in_array(false, $required, true)) {
				$contentBuckets['needs_meta']++;
			}
			if ((int)($stats['internal_links'] ?? 0) < 1) {
				$contentBuckets['needs_links']++;
			}
			if ((int)($stats['long_sentences'] ?? 0) > 3 || (int)($stats['long_paragraphs'] ?? 0) > 2) {
				$contentBuckets['needs_readability']++;
			}
		}

		return [
			'top_issues' => array_slice($topIssues, 0, 6, true),
			'content_buckets' => $contentBuckets,
			'recent_critical' => array_slice(array_values(array_filter($auditRows, static fn(array $row): bool => (int)($row['analysis']['score'] ?? 0) < 55)), 0, 8),
			'status' => $overview['status'],
			'trends' => $this->trendService->buildDashboardTrendData($auditRows, $overview),
		];
	}

	private function getAnalyticsData(): array
	{
		$hasPageViews = $this->db->tableExists($this->prefix . 'page_views');
		$dailyTraffic = [];
		$topPages = [];
		$referrers = [];
		$backlinks = [];
		$knownSiteAuthorities = $this->getKnownSiteAuthorities();

		if ($hasPageViews) {
			$dailyTraffic = array_map(static fn(object $row): array => [
				'day' => (string)($row->day ?? ''),
				'views' => (int)($row->views ?? 0),
			], $this->db->get_results(
				"SELECT DATE(visited_at) AS day, COUNT(*) AS views
				 FROM {$this->prefix}page_views
				 WHERE visited_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
				 GROUP BY DATE(visited_at)
				 ORDER BY day ASC"
			) ?: []);

			$topPages = array_map(static fn(object $row): array => [
				'page_slug' => (string)($row->page_slug ?? ''),
				'views' => (int)($row->views ?? 0),
			], $this->db->get_results(
				"SELECT page_slug, COUNT(*) AS views
				 FROM {$this->prefix}page_views
				 WHERE visited_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
				 GROUP BY page_slug
				 ORDER BY views DESC
				 LIMIT 10"
			) ?: []);

			$referrers = array_map(static fn(object $row): array => [
				'referrer' => (string)($row->referrer ?? ''),
				'cnt' => (int)($row->cnt ?? 0),
			], $this->db->get_results(
				"SELECT referrer, COUNT(*) AS cnt
				 FROM {$this->prefix}page_views
				 WHERE referrer IS NOT NULL AND referrer != ''
				   AND visited_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
				 GROUP BY referrer
				 ORDER BY cnt DESC
				 LIMIT 20"
			) ?: []);

			$domains = [];
			foreach ($referrers as $row) {
				$referrer = trim((string)($row['referrer'] ?? ''));
				$authority = $this->normalizeComparableAuthority($referrer);
				if ($authority === '' || in_array($authority, $knownSiteAuthorities, true)) {
					continue;
				}

				$host = strtolower((string)parse_url($referrer, PHP_URL_HOST));
				if ($host === '') {
					continue;
				}
				$domains[$host] = ($domains[$host] ?? 0) + (int)$row['cnt'];
			}
			arsort($domains);
			foreach (array_slice($domains, 0, 10, true) as $domain => $hits) {
				$backlinks[] = ['domain' => $domain, 'hits' => $hits];
			}
		}

		return [
			'visitor_stats' => $this->analyticsService->getVisitorStats(30),
			'daily_traffic' => $dailyTraffic,
			'top_pages' => $topPages,
			'feature_usage' => $this->analyticsService->getFeatureUsageSummary(30),
			'referrers' => array_slice($referrers, 0, 10),
			'backlinks' => $backlinks,
			'core_web_vitals' => $this->analyticsService->getCoreWebVitals(30),
			'tracking_settings' => $this->loadSettings(self::ANALYTICS_DEFAULTS),
			'has_page_views' => $hasPageViews,
		];
	}

	/** Alle Inhalte sind bewertet, gezeigt wird eine Seite (4.4.5): mit Formular je Zeile waren es bei 7.000 Inhalten 14 MB. */
	private function getAuditData(array $auditRows, array $query = []): array
	{
		$rating = is_string($query['rating'] ?? null) && in_array($query['rating'], ['good', 'warning', 'bad'], true) ? $query['rating'] : '';
		$search = is_string($query['q'] ?? null) ? mb_substr(trim($query['q']), 0, 100) : '';
		$rows = $rating === '' && $search === '' ? $auditRows : array_values(array_filter(
			$auditRows,
			static fn(array $row): bool => ($rating === '' || ($row['seo_score'] ?? 'warning') === $rating)
				&& ($search === '' || mb_stripos(($row['title'] ?? '') . ' ' . ($row['slug'] ?? ''), $search) !== false)
		));
		$pagination = \CMS\Http\ListPagination::resolve(
			count($rows),
			\CMS\Http\ListPagination::page($query['page'] ?? 1),
			\CMS\Http\ListPagination::perPage($query['per_page'] ?? null)
		);

		return [
			'rows' => array_slice($rows, $pagination['offset'], $pagination['per_page']),
			'rating' => $rating,
			'search' => $search,
			'pagination' => $pagination,
			'warning_count' => count(array_filter($auditRows, static fn(array $row): bool => (int)($row['analysis']['score'] ?? 0) >= 55 && (int)($row['analysis']['score'] ?? 0) < 80)),
			'critical_count' => count(array_filter($auditRows, static fn(array $row): bool => (int)($row['analysis']['score'] ?? 0) < 55)),
		];
	}

	private function getMetaData(array $auditRows): array
	{
		$examples = array_slice($auditRows, 0, 4);
		$settings = $this->loadSettings(self::META_DEFAULTS);
		$socialSettings = $this->loadSettings(self::SOCIAL_DEFAULTS);

		return [
			'settings' => $settings,
			'variables' => [
				['token' => '%%title%%', 'description' => 'Titel des Inhalts'],
				['token' => '%%sitename%%', 'description' => 'Website-Name'],
				['token' => '%%sep%%', 'description' => 'Trennzeichen'],
				['token' => '%%excerpt%%', 'description' => 'Kurzfassung / erster Absatz'],
				['token' => '%%slug%%', 'description' => 'Slug/URL-Segment'],
			],
			'examples' => $examples,
			'site_name' => $this->resolveSiteName(),
			'default_social_image' => (string)($socialSettings['seo_social_default_image'] ?? ''),
			'preview_contexts' => $this->buildMetaPreviewContexts($settings, $socialSettings),
		];
	}

	/**
	 * @param array<string, string> $settings
	 * @param array<string, string> $socialSettings
	 * @return list<array<string, string>>
	 */
	private function buildMetaPreviewContexts(array $settings, array $socialSettings): array
	{
		$siteName = $this->resolveSiteName();
		$globalDescription = trim((string)($settings['seo_meta_description'] ?? ''));
		$homepageTitle = trim((string)($settings['seo_homepage_title'] ?? ''));
		$homepageDescription = trim((string)($settings['seo_homepage_description'] ?? ''));
		$socialImage = trim((string)($socialSettings['seo_social_default_image'] ?? ''));

		$categorySample = $this->loadFirstTaxonomySample('post_categories', 'Kategorie', 'news');
		$tagSample = $this->loadFirstTaxonomySample('post_tags', 'Tag', 'update');

		return [
			[
				'key' => 'homepage',
				'label' => 'Startseite',
				'title' => $homepageTitle !== '' ? $homepageTitle : $siteName,
				'description' => $homepageDescription !== '' ? $homepageDescription : ($globalDescription !== '' ? $globalDescription : 'Startseite mit den wichtigsten Inhalten und Einstiegen der Website.'),
				'url' => $this->buildPublicPreviewUrl('/'),
				'slug' => '',
				'excerpt' => $homepageDescription !== '' ? $homepageDescription : $globalDescription,
				'social_image' => $socialImage,
			],
			[
				'key' => 'blog',
				'label' => 'Blog-Archiv',
				'title' => 'Blog',
				'description' => $globalDescription !== '' ? $globalDescription : 'Aktuelle Beiträge, News und redaktionelle Inhalte der Website.',
				'url' => $this->buildPublicPreviewUrl('/blog'),
				'slug' => 'blog',
				'excerpt' => $globalDescription,
				'social_image' => $socialImage,
			],
			[
				'key' => 'category',
				'label' => 'Kategorie-Archiv',
				'title' => (string)($categorySample['name'] ?? 'Kategorie'),
				'description' => $globalDescription !== '' ? $globalDescription : 'Archivansicht für thematisch gebündelte Beiträge.',
				'url' => $this->buildArchivePreviewUrl('category', (string)($categorySample['slug'] ?? 'news')),
				'slug' => (string)($categorySample['slug'] ?? 'news'),
				'excerpt' => $globalDescription,
				'social_image' => $socialImage,
			],
			[
				'key' => 'tag',
				'label' => 'Tag-Archiv',
				'title' => (string)($tagSample['name'] ?? 'Tag'),
				'description' => $globalDescription !== '' ? $globalDescription : 'Archivansicht für Beiträge mit gemeinsamem Schlagwort.',
				'url' => $this->buildArchivePreviewUrl('tag', (string)($tagSample['slug'] ?? 'update')),
				'slug' => (string)($tagSample['slug'] ?? 'update'),
				'excerpt' => $globalDescription,
				'social_image' => $socialImage,
			],
		];
	}

	/**
	 * @return array{name: string, slug: string}
	 */
	private function loadFirstTaxonomySample(string $table, string $fallbackName, string $fallbackSlug): array
	{
		try {
			$row = $this->db->get_row(
				"SELECT name, slug FROM {$this->prefix}{$table} ORDER BY name ASC LIMIT 1"
			);

			$name = trim((string)($row->name ?? ''));
			$slug = trim((string)($row->slug ?? ''));
			if ($name !== '' && $slug !== '') {
				return ['name' => $name, 'slug' => $slug];
			}
		} catch (\Throwable) {
			// Fail-soft: Preview bleibt mit Fallback-Beispielen nutzbar.
		}

		return [
			'name' => $fallbackName,
			'slug' => $fallbackSlug,
		];
	}

	private function buildArchivePreviewUrl(string $type, string $slug): string
	{
		$normalizedType = strtolower(trim($type));
		$normalizedSlug = trim($slug, "/ \t\n\r\0\x0B");

		if (function_exists('cms_get_archive_url')) {
			try {
				$url = (string)cms_get_archive_url($normalizedType, $normalizedSlug);
				if ($url !== '') {
					return $url;
				}
			} catch (\Throwable) {
				// Fallback unten.
			}
		}

		$fallbackBase = $normalizedType === 'tag' ? 'tag' : 'category';
		$fallbackPath = '/' . $fallbackBase . ($normalizedSlug !== '' ? '/' . rawurlencode($normalizedSlug) : '');

		return $this->buildPublicPreviewUrl($fallbackPath);
	}

	private function buildPublicPreviewUrl(string $path): string
	{
		$normalizedPath = '/' . ltrim(trim($path), '/');
		$normalizedPath = $normalizedPath === '//' ? '/' : $normalizedPath;

		if (function_exists('cms_runtime_base_url')) {
			try {
				$url = (string)cms_runtime_base_url(ltrim($normalizedPath, '/'));
				if ($url !== '') {
					return $url;
				}
			} catch (\Throwable) {
				// Fallback unten.
			}
		}

		if (function_exists('home_url')) {
			try {
				$url = (string)home_url(ltrim($normalizedPath, '/'));
				if ($url !== '') {
					return $url;
				}
			} catch (\Throwable) {
				// Fallback unten.
			}
		}

		$siteUrl = defined('SITE_URL') ? rtrim((string)SITE_URL, '/') : '';

		return $siteUrl !== '' ? $siteUrl . ($normalizedPath === '/' ? '/' : $normalizedPath) : $normalizedPath;
	}

	private function resolveSiteName(): string
	{
		$fallback = defined('SITE_NAME') ? (string)SITE_NAME : '365CMS';
		$settings = $this->loadSettings(['site_name' => $fallback]);
		$siteName = trim((string)($settings['site_name'] ?? $fallback));

		return $siteName !== '' ? $siteName : $fallback;
	}

	private function getSocialData(array $auditRows): array
	{
		$settings = $this->loadSettings(self::SOCIAL_DEFAULTS);
		$examples = array_slice(array_values(array_filter($auditRows, static fn(array $row): bool => trim((string)($row['og_image'] ?? '')) !== '' || trim((string)($row['featured_image'] ?? '')) !== '')), 0, 4);

		return [
			'settings' => $settings,
			'examples' => $examples,
			'coverage' => [
				'og_images' => count(array_filter($auditRows, static fn(array $row): bool => trim((string)($row['og_image'] ?? '')) !== '' || trim((string)($row['featured_image'] ?? '')) !== '')),
				'twitter_titles' => count(array_filter($auditRows, static fn(array $row): bool => trim((string)($row['twitter_title'] ?? '')) !== '')),
				'twitter_descriptions' => count(array_filter($auditRows, static fn(array $row): bool => trim((string)($row['twitter_description'] ?? '')) !== '')),
			],
		];
	}

	private function getSchemaData(array $auditRows): array
	{
		$settings = $this->loadSettings(self::SCHEMA_DEFAULTS);
		$distribution = array_map(static fn(object $row): array => [
			'schema_type' => (string)($row->schema_label ?? 'WebPage'),
			'count' => (int)($row->cnt ?? 0),
		], $this->db->get_results(
			// Gruppierung über den Alias: MariaDB erkennt den NULLIF-Ausdruck unter ONLY_FULL_GROUP_BY nicht als gleich
			"SELECT COALESCE(NULLIF(schema_type, ''), 'WebPage') AS schema_label, COUNT(*) AS cnt
			 FROM {$this->prefix}seo_meta
			 GROUP BY schema_label
			 ORDER BY cnt DESC"
		) ?: []);

		return [
			'settings' => $settings,
			'distribution' => $distribution,
			'renderer' => [
				'name' => 'melbahja/seo',
				'status' => is_dir(ABSPATH . 'assets/melbahja-seo') ? 'aktiv' : 'fehlt',
				'schema_mode' => 'Melbahja\\Seo\\Schema + Thing',
				'breadcrumbs_enabled' => !empty($settings['seo_schema_breadcrumb_enabled']),
			],
			'supported_types' => array_merge(\CMS\Services\SEO\SeoSchemaRenderer::SUPPORTED_TYPES, ['Person']),
			'examples' => array_slice($auditRows, 0, self::EXAMPLE_ROWS),
		];
	}

	private function getSitemapData(array $auditRows): array
	{
		$settings = array_merge($this->seoService->getSitemapSettings(), $this->loadSettings(self::SITEMAP_EXTRA_DEFAULTS));

		$eligibleRows = array_values(array_filter($auditRows, static function (array $row): bool {
			$type = (string) ($row['type'] ?? '');
			$status = (string) ($row['status'] ?? '');

			if ($type === 'page') {
				return $status === 'published';
			}

			if ($type === 'post') {
				return \cms_post_is_publicly_visible($row);
			}

			return false;
		}));

		return [
			'settings' => $settings,
			'ai' => \CMS\Services\SEO\AiCrawlerService::adminData(),
			'files' => $this->getSitemapFilesStatus(),
			'counts' => [
				'pages' => count(array_filter($eligibleRows, static fn(array $row): bool => ($row['type'] ?? '') === 'page')),
				'posts' => count(array_filter($eligibleRows, static fn(array $row): bool => ($row['type'] ?? '') === 'post')),
				'images' => count(array_filter($eligibleRows, static fn(array $row): bool => trim((string)($row['og_image'] ?? '')) !== '' || trim((string)($row['featured_image'] ?? '')) !== '')),
				'news_candidates' => count(array_filter($eligibleRows, static fn(array $row): bool => ($row['type'] ?? '') === 'post')),
			],
		];
	}

	/** @param array<mixed> $post */
	private function saveLinkCheckSettings(array $post): array
	{
		$this->persistSettings([
			LinkCheckService::OPTION_ENABLED => !empty($post['enabled']) ? '1' : '0',
			LinkCheckService::OPTION_EXTERNAL => !empty($post['external']) ? '1' : '0',
		]);
		\CMS\Services\OptionStore::getInstance()->flush();

		$message = 'Einstellungen der Link-Prüfung gespeichert.';

		// Fremde Adressen ruft nur der tägliche Lauf ab; ohne ihn bliebe der zweite Haken wirkungslos (4.5.1).
		return !empty($post['external']) && empty($post['enabled'])
			? ['success' => true, 'type' => 'warning', 'message' => $message . ' Fremde Adressen werden erst abgerufen, wenn auch „Links täglich im Hintergrund prüfen“ eingeschaltet ist.']
			: ['success' => true, 'message' => $message];
	}

	/** 4.5.1: Mehrfachauswahl im Broken Link Checker. */
	private function bulkLinkAction(): BulkAction
	{
		return new BulkAction('linksBulk', [
			'recheck' => ['label' => 'Erneut prüfen', 'done' => ['Ein Ziel geprüft.', '%d Ziele geprüft.'], 'seconds' => 25.0],
			'ignore' => ['label' => 'Ignorieren', 'done' => ['Ein Ziel wird nicht mehr gemeldet.', '%d Ziele werden nicht mehr gemeldet.']],
			'unignore' => ['label' => 'Wieder melden', 'done' => ['Ein Ziel wird wieder geprüft und gemeldet.', '%d Ziele werden wieder geprüft und gemeldet.']],
			'replace' => [
				'label' => 'Vorschlag übernehmen', 'done' => ['Bei einem Ziel den Vorschlag übernommen.', 'Bei %d Zielen den Vorschlag übernommen.'],
				'max' => 20, 'seconds' => 25.0, 'report' => true, 'submit' => 'Links ersetzen',
				'question' => ['Vorschlag für ein Ziel übernehmen?', 'Vorschläge für %d Ziele übernehmen?'],
				'warning' => 'Die bisherige Adresse wird in allen genannten Fundstellen durch die neue ersetzt. Jeder geänderte Inhalt bekommt eine Revision.',
			],
		]);
	}

	/** Jedes Ziel läuft durch dieselbe Methode wie beim einzelnen Knopf. */
	private function bulkLinks(array $post): array
	{
		$links = LinkCheckService::getInstance();
		$visited = [];
		$checked = [];
		$result = $this->bulkLinkAction()->handle($post, function (string $id, string $action) use ($links, $post, &$visited, &$checked): array {
			if ($action === 'ignore' || $action === 'unignore') {
				return $links->setIgnored((int)$id, $action === 'ignore');
			}
			$target = $links->find((int)$id);
			if ($action === 'recheck') {
				if ($target !== null && $target['kind'] === LinkTarget::EXTERNAL && LinkCheckService::isExternalEnabled()) {
					// Derselbe Abstand je Server wie beim stündlichen Lauf.
					$wait = ($visited[$target['host']] ?? 0) + LinkCheckService::HOST_GAP_SECONDS - microtime(true);
					usleep((int)max(0, $wait * 1_000_000));
				}
				$result = $links->recheck((int)$id);
				if (!empty($result['success']) && $target !== null) {
					$visited[$target['host']] = microtime(true);
					$status = (string)($links->find((int)$id)['status'] ?? '');
					$checked[$status] = ($checked[$status] ?? 0) + 1;
				}

				return $result;
			}
			// Ersetzt wird nur, was die Zwischenseite gezeigt hat.
			$shown = is_array($post['new_url'] ?? null) ? ($post['new_url'][$id] ?? '') : '';
			if ($target !== null && ($shown === '' || $shown !== LinkCheckService::suggestion($target))) {
				return ['success' => false, 'error' => 'Der Vorschlag hat sich inzwischen geändert. Bitte noch einmal auswählen.'];
			}

			return $this->handleAction('broken_links', 'replace_link', ['target_id' => $id, 'new_url' => $shown]);
		}, [
			'name' => static fn (string $id): string => (string)($links->find((int)$id)['url'] ?? 'Ziel ' . $id),
			'preview' => fn (array $ids): array => $this->previewSuggestions($ids),
		]);
		if ($checked !== []) {
			$labels = [LinkCheckService::BROKEN => 'defekt', LinkCheckService::SUSPECT => 'auffällig', LinkCheckService::REDIRECT => 'umgezogen', LinkCheckService::MISMATCH => 'abweichend', LinkCheckService::UNVERIFIABLE => 'nicht prüfbar', LinkCheckService::OK => 'in Ordnung'];
			$parts = array_map(static fn (string $status): string => $checked[$status] . ' ' . $labels[$status], array_keys(array_intersect_key($labels, $checked)));
			$result['message'] .= ' Ergebnis: ' . implode(', ', $parts) . '.';
		}

		return $result;
	}

	/**
	 * @param list<string> $ids
	 * @return array{columns: list<string>, rows: list<array<string, mixed>>}
	 */
	private function previewSuggestions(array $ids): array
	{
		$links = LinkCheckService::getInstance();
		$replacer = new LinkReplacer($links);
		$resolver = new \CMS\Services\Links\InternalLinkResolver();
		$rows = [];
		foreach ($ids as $id) {
			$target = $links->find((int)$id);
			$newUrl = $target !== null ? LinkCheckService::suggestion($target) : '';
			$row = ['id' => $id, 'cells' => [(string)($target['url'] ?? 'Ziel ' . $id), $newUrl !== '' ? $newUrl : '–', '–'], 'notes' => []];
			if ($target === null || $newUrl === '') {
				$rows[] = $row + ['skip' => $target === null ? 'Diesen Link gibt es nicht mehr.' : 'kein eindeutiger Vorschlag.'];
				continue;
			}
			$preview = $replacer->preview((int)$id, $newUrl);
			$row['cells'][2] = (string)$preview['total'];
			if ($preview['total'] === 0) {
				$rows[] = $row + ['skip' => 'Kein Vorkommen lässt sich automatisch ersetzen. Bitte im Editor ändern.'];
				continue;
			}
			$newTarget = LinkCheckService::target($newUrl);
			$problem = $newTarget !== null && $newTarget->kind !== LinkTarget::EXTERNAL ? $resolver->problem($newTarget) : '';
			$row['notes'] = array_values(array_filter([
				$problem !== '' ? 'Auch die neue Adresse ist nicht erreichbar: ' . $problem . '.' : '',
				match (count($preview['manual'])) {
					0 => '',
					1 => 'Ein Inhalt lässt sich nur im Editor ändern.',
					default => count($preview['manual']) . ' Inhalte lassen sich nur im Editor ändern.',
				},
			]));
			$rows[] = $row + ['fields' => ['new_url[' . $id . ']' => $newUrl]];
		}

		return ['columns' => ['Bisherige Adresse', 'Neue Adresse', 'Fundstellen'], 'rows' => $rows];
	}

	/** Weiterleitung von einem defekten eigenen Pfad auf die neue Adresse. */
	private function redirectLink(array $post): array
	{
		$links = LinkCheckService::getInstance();
		$target = $links->find((int)($post['target_id'] ?? 0));
		$newUrl = LinkReplacer::cleanUrl($post['new_url'] ?? '');
		if ($target === null || $target['kind'] !== LinkTarget::INTERNAL) {
			return ['success' => false, 'error' => 'Eine Weiterleitung geht nur von einer Seite dieser Website aus.'];
		}
		// Regeln vergleichen nur den Pfad: Aus `/blog?page=99` würde eine Weiterleitung für das ganze Archiv (4.5.1).
		if (str_contains((string)$target['url'], '?')) {
			return ['success' => false, 'error' => 'Eine einzelne Archivseite lässt sich nicht weiterleiten, die Regel träfe das ganze Archiv. Bitte ändere den Link.'];
		}
		if ($newUrl === '') {
			return ['success' => false, 'error' => 'Bitte eine vollständige Adresse mit https:// oder einen Pfad dieser Website angeben.'];
		}
		$result = $this->redirectService->saveRedirect([
			'source_path' => (string)$target['url'],
			'target_url' => $newUrl,
			'redirect_type' => 301,
			'is_active' => 1,
			'notes' => 'Angelegt im Broken Link Checker',
		]);
		if (!empty($result['success'])) {
			$links->recheck((int)$target['id']);
		}

		return $result;
	}

	/**
	 * @param array<mixed> $query
	 * @return array<string, mixed>
	 */
	private function getBrokenLinksData(array $query): array
	{
		$filters = [LinkCheckService::BROKEN, LinkCheckService::SUSPECT, LinkCheckService::REDIRECT, LinkCheckService::MISMATCH, LinkCheckService::UNVERIFIABLE, LinkCheckService::OK, LinkCheckService::NEW, 'ignored'];
		$filter = is_string($query['status'] ?? null) && in_array($query['status'], $filters, true) ? $query['status'] : LinkCheckService::BROKEN;
		$data = ['available' => false, 'enabled' => LinkCheckService::isEnabled(), 'external' => LinkCheckService::isExternalEnabled(), 'filter' => $filter];
		try {
			$links = LinkCheckService::getInstance();
			$counts = $links->counts();
			$pagination = \CMS\Http\ListPagination::resolve($counts[$filter] ?? 0, \CMS\Http\ListPagination::page($query['page'] ?? 1), 50);
			$data = [
				'available' => true,
				'counts' => $counts,
				'state' => $links->state(),
				'open' => $links->openCounts(),
				'not_found' => $this->openNotFoundCount(),
				'pagination' => $pagination,
				'bulk' => $this->bulkLinkAction(),
				'findings' => $links->findings($filter, $pagination['offset'], $pagination['per_page']),
			] + $data;
			$target = is_scalar($query['link'] ?? null) ? $links->find((int)$query['link']) : null;
			if ($target !== null) {
				$input = is_string($query['new_url'] ?? null) ? trim($query['new_url']) : '';
				$newUrl = LinkReplacer::cleanUrl($input);
				$newTarget = $newUrl !== '' ? LinkCheckService::target($newUrl) : null;
				$data['detail'] = [
					'target' => $target,
					'usages' => $links->usages((int)$target['id']),
					'input' => $input,
					'new_url' => $newUrl,
					'new_problem' => $newTarget !== null && $newTarget->kind !== LinkTarget::EXTERNAL ? (new \CMS\Services\Links\InternalLinkResolver())->problem($newTarget) : '',
					'preview' => $newUrl !== '' ? (new LinkReplacer($links))->preview((int)$target['id'], $newUrl) : null,
				];
			}
		} catch (\Throwable $e) {
			\CMS\Logger::instance()->withChannel('seo')->warning('Broken Link Checker konnte nicht geladen werden.', ['exception' => $e->getMessage()]);
		}

		return $data;
	}

	/** Adressen aus dem 404-Monitor ohne aktive Weiterleitung (4.5.1); 0, wenn der Monitor aus ist oder die Tabelle fehlt. */
	private function openNotFoundCount(): int
	{
		try {
			if (!\CMS\Services\CoreModuleService::getInstance()->isAdminPageEnabled('not-found-monitor')) {
				return 0;
			}
			$db = \CMS\Database::instance();
			$prefix = $db->getPrefix();

			return (int)$db->get_var(
				"SELECT COUNT(*) FROM {$prefix}not_found_logs l WHERE NOT EXISTS (
					SELECT 1 FROM {$prefix}redirect_rules r WHERE r.source_path = l.request_path AND r.is_active = 1 AND r.site_scope IN ('', CONCAT('host:', l.request_host))
				)"
			);
		} catch (\Throwable) {
			return 0;
		}
	}

	/** 4.4.2 (V50-39): Inhalte ohne eingehenden Link; `find=art:id` sucht passende Stellen in anderen Texten. */
	private function getInternalLinksData(array $query): array
	{
		$locales = [];
		foreach (InternalLinkAdvisor::locales() as $code) {
			$locales[$code] = LocaleRegistry::label($code);
		}
		$locale = is_string($query['locale'] ?? null) && isset($locales[$query['locale']]) ? $query['locale'] : 'de';
		$data = ['available' => false, 'enabled' => LinkCheckService::isEnabled(), 'locale' => $locale, 'locales' => $locales];
		try {
			$finishedAt = LinkCheckService::getInstance()->state()['finished_at'];
			if ($finishedAt === '') {
				return $data;
			}
			$advisor = new InternalLinkAdvisor();
			$orphans = $advisor->orphans($locale);
			$pagination = \CMS\Http\ListPagination::resolve(count($orphans), \CMS\Http\ListPagination::page($query['page'] ?? 1), 50);
			$data = [
				'available' => true,
				'finished_at' => $finishedAt,
				'total' => count($advisor->contents($locale)),
				'orphans' => count($orphans),
				'pagination' => $pagination,
				'rows' => array_slice($orphans, $pagination['offset'], $pagination['per_page']),
			] + $data;
			if (is_string($query['find'] ?? null) && preg_match('/^(post|page|content_entry):([1-9]\d{0,9})$/', $query['find'], $find) === 1) {
				$data['detail'] = $advisor->places($find[1], (int)$find[2], $locale);
			}
		} catch (\Throwable $e) {
			\CMS\Logger::instance()->withChannel('seo')->warning('Interne Links konnten nicht ausgewertet werden.', ['exception' => $e->getMessage()]);
		}

		return $data;
	}

	private function getTechnicalData(array $auditRows): array
	{
		$settings = $this->loadSettings(self::TECHNICAL_DEFAULTS);
		$redirectData = $this->redirectService->getAdminData();

		$missingAltRows = array_values(array_filter($auditRows, static function (array $row): bool {
			return (int)($row['analysis']['stats']['missing_alt_texts'] ?? 0) > 0;
		}));

		$noindexCandidates = array_values(array_filter($auditRows, static function (array $row): bool {
			return empty($row['robots_index']);
		}));

		$hreflangGroups = [];
		foreach ($auditRows as $row) {
			$group = trim((string)($row['hreflang_group'] ?? ''));
			if ($group === '') {
				continue;
			}
			$hreflangGroups[$group][] = [
				'type' => (string)($row['type'] ?? ''),
				'title' => (string)($row['title'] ?? ''),
				'slug' => (string)($row['slug'] ?? ''),
			];
		}

		return [
			'settings' => $settings,
			'missing_alt_rows' => array_slice($missingAltRows, 0, 10),
			'noindex_candidates' => array_slice($noindexCandidates, 0, 10),
			'hreflang_groups' => $hreflangGroups,
			'redirect_stats' => $redirectData['stats'] ?? [],
		];
	}

	private function buildOverview(array $auditRows): array
	{
		$scores = ['good' => 0, 'warning' => 0, 'bad' => 0];
		$totalScore = 0;

		foreach ($auditRows as &$row) {
			$analysis = (array)($row['analysis'] ?? []);
			$status = (string)($analysis['status'] ?? 'warning');
			if (!isset($scores[$status])) {
				$status = 'warning';
			}

			$row['seo_score'] = $status;
			$row['seo_score_value'] = (int)($analysis['score'] ?? 0);
			$row['seo_issues'] = array_values(array_map(static function (array $rule): array {
				return [
					'type' => !empty($rule['passed']) ? 'good' : 'warning',
					'msg' => (string)($rule['label'] ?? ''),
					'detail' => (string)($rule['message'] ?? ''),
				];
			}, array_filter((array)($analysis['rules'] ?? []), static fn(array $rule): bool => empty($rule['passed']))));
			$scores[$status]++;
			$totalScore += (int)($analysis['score'] ?? 0);
		}
		unset($row);

		$files = $this->getSitemapFilesStatus();
		$robotsStatus = $files['robots.txt'] ?? ['exists' => false, 'updated_at' => null];

		return [
			'content' => $auditRows,
			'scores' => $scores,
			'total' => count($auditRows),
			'average_score' => count($auditRows) > 0 ? (int)round($totalScore / count($auditRows)) : 0,
			'status' => [
				'sitemap_exists' => !empty($files['sitemap.xml']['exists']),
				'sitemap_delivery' => (string)($files['sitemap.xml']['delivery'] ?? 'on_demand'),
				'sitemap_date' => $files['sitemap.xml']['updated_at'] ?? null,
				'robots_exists' => !empty($robotsStatus['exists']),
				'robots_delivery' => (string)($robotsStatus['delivery'] ?? 'dynamic'),
				'robots_date' => $robotsStatus['updated_at'] ?? null,
				'files' => $files,
			],
		];
	}

	/**
	 * @return array{overview: array<string, mixed>, audit_rows: array<int, array<string, mixed>>}
	 */
	private function buildSectionContext(?int $rowsPerType = null): array
	{
		// FIX: Audit-Zeilen immer zentral normalisieren, damit Views niemals auf rohe Datenstrukturen angewiesen sind.
		$auditRows = $this->normalizeAuditRows($this->analysisService->enrichAuditRows(
			$rowsPerType === null ? $this->seoService->getAuditRows() : $this->seoService->getAuditRows($rowsPerType)
		));
		$overview = $this->buildOverview($auditRows);

		return [
			'overview' => $overview,
			'audit_rows' => (array)($overview['content'] ?? $auditRows),
		];
	}

	/**
	 * Status der öffentlichen SEO-Dateien. Fehlende Dateien sind nicht automatisch ein Fehler:
	 * robots.txt liefert das CMS dynamisch aus (ThemeRouter::serveRobotsTxt()), das Sitemap-Bundle
	 * wird beim ersten Abruf von /sitemap.xml erzeugt und nach Inhaltsänderungen verworfen
	 * (SeoSitemapService::getSitemapFile()), Teil-Sitemaps ohne Einträge werden nicht geschrieben.
	 *
	 * delivery: file | dynamic | on_demand | empty
	 */
	private function getSitemapFilesStatus(): array
	{
		$result = [];
		// Audit 4.3.6 PERF-01: Ist der Web-Root nicht beschreibbar, liegt das Bundle unter cache/sitemap-bundle.
		$bundleDir = \CMS\Services\SEO\SeoSitemapService::savedBundleDirectory();
		$bundleSaved = $bundleDir !== null;
		// Audit 4.3.6 PERF-01: Abschnitte über 25.000 URLs liegen als posts-1.xml, posts-2.xml … vor.
		$savedFiles = $bundleDir !== null ? \CMS\Services\SEO\SeoSitemapService::bundleFiles($bundleDir) : [];
		$fileNames = [];
		foreach (\CMS\Services\SEO\SeoSitemapService::sitemapFiles() as $baseFile) {
			$stem = preg_quote(substr($baseFile, 0, -4), '/');
			$parts = array_values(array_filter($savedFiles, static fn (string $saved): bool => preg_match('/^' . $stem . '-[0-9]+\.xml$/', $saved) === 1));
			if ($parts !== [] && !in_array($baseFile, $savedFiles, true)) {
				array_push($fileNames, ...$parts);
				continue;
			}
			$fileNames[] = $baseFile;
		}
		$fileNames[] = 'robots.txt';
		foreach ($fileNames as $file) {
			$path = ($file !== 'robots.txt' && $bundleDir !== null ? $bundleDir . DIRECTORY_SEPARATOR : ABSPATH) . $file;
			$exists = is_file($path);
			$result[$file] = [
				'exists' => $exists,
				'delivery' => match (true) {
					$exists => 'file',
					$file === 'robots.txt' => 'dynamic',
					$file === 'sitemap.xml', !$bundleSaved => 'on_demand',
					default => 'empty',
				},
				'path' => '/' . $file,
				'updated_at' => $exists ? date('d.m.Y H:i', (int)filemtime($path)) : null,
				'size' => $exists ? (int)filesize($path) : 0,
			];
		}

		return $result;
	}

	private function loadSettings(array $defaults): array
	{
		$settings = $defaults;
		if ($defaults === []) {
			return $settings;
		}

		$placeholders = implode(',', array_fill(0, count($defaults), '?'));
		$rows = $this->db->get_results(
			"SELECT option_name, option_value FROM {$this->prefix}settings WHERE option_name IN ({$placeholders})",
			array_keys($defaults)
		) ?: [];

		foreach ($rows as $row) {
			$name = (string)($row->option_name ?? '');
			if ($name === '' || !array_key_exists($name, $settings)) {
				continue;
			}
			$settings[$name] = (string)($row->option_value ?? $settings[$name]);
		}

		return $settings;
	}

	private function persistSettings(array $values): void
	{
		if ($values === []) {
			return;
		}
		if (isset($values['seo_social_default_image']) || isset($values['seo_schema_org_logo'])) {
			\CMS\Services\Media\Usage\SiteReferenceExtractor::refreshLater(\CMS\Services\Media\Usage\SiteReferenceExtractor::SETTINGS);
		}

		$keys = array_map('strval', array_keys($values));
		$placeholders = implode(',', array_fill(0, count($keys), '?'));
		$existingRows = $this->db->get_results(
			"SELECT option_name FROM {$this->prefix}settings WHERE option_name IN ({$placeholders})",
			$keys
		) ?: [];
		$existing = [];
		foreach ($existingRows as $row) {
			$name = (string)($row->option_name ?? '');
			if ($name !== '') {
				$existing[$name] = true;
			}
		}

		foreach ($values as $key => $value) {
			$exists = isset($existing[(string)$key]);

			if ($exists) {
				$this->db->execute(
					"UPDATE {$this->prefix}settings SET option_value = ? WHERE option_name = ?",
					[(string)$value, (string)$key]
				);
				continue;
			}

			$this->db->execute(
				"INSERT INTO {$this->prefix}settings (option_name, option_value) VALUES (?, ?)",
				[(string)$key, (string)$value]
			);
		}
	}


	/**
	 * Ungültige Eingaben nicht still verwerfen: Das Feld behält seinen bisherigen Wert, der Rückgabetext nennt es (4.4.0, V44-06).
	 *
	 * @param array<string, string> $values Option => geprüfter Wert ('' = leer oder ungültig)
	 * @param array<string, array{0: string, 1: mixed}> $inputs Option => [Bezeichnung, Eingabe]
	 */
	private function dropInvalid(array &$values, array $inputs): string
	{
		$labels = [];
		foreach ($inputs as $option => [$label, $input]) {
			if (is_scalar($input) && trim((string)$input) !== '' && ($values[$option] ?? '') === '') {
				unset($values[$option]);
				$labels[] = $label;
			}
		}

		return $labels === [] ? '' : ' Nicht übernommen, weil ungültig: ' . implode(', ', $labels) . '. Dort gilt weiter der bisherige Wert.';
	}

	private function normalizeOptionalUrl(string $value, bool $allowRelative): string
	{
		$value = trim($value);
		if ($value === '') {
			return '';
		}

		if ($allowRelative && str_starts_with($value, '/')) {
			return '/' . ltrim($value, '/');
		}

		$sanitized = trim((string)filter_var(\CMS\Http\Client::asciiUrl($value), FILTER_SANITIZE_URL));
		if ($sanitized === '' || filter_var($sanitized, FILTER_VALIDATE_URL) === false) {
			return '';
		}

		$scheme = strtolower((string)parse_url($sanitized, PHP_URL_SCHEME));
		if (!in_array($scheme, ['http', 'https'], true)) {
			return '';
		}

		return $sanitized;
	}

	private function normalizeAllowedValue(string $value, array $allowed, string $fallback): string
	{
		$value = strtolower(trim($value));

		return in_array($value, $allowed, true) ? $value : $fallback;
	}

	private function normalizeTrackingId(string $value, string $pattern): string
	{
		$value = trim($value);
		if ($value === '') {
			return '';
		}

		return preg_match($pattern, $value) === 1 ? $value : '';
	}

	private function normalizeSitemapPriority(string $value, string $fallback): string
	{
		$value = trim(str_replace(',', '.', $value));
		if ($value === '') {
			return $fallback;
		}

		$priority = (float)$value;
		$priority = max(0.0, min(1.0, $priority));

		return number_format($priority, 1, '.', '');
	}

	private function normalizeSitemapChangefreq(string $value, string $fallback): string
	{
		$value = strtolower(trim($value));
		if ($value === '') {
			return $fallback;
		}

		return in_array($value, self::ALLOWED_CHANGEFREQ, true) ? $value : $fallback;
	}

	private function normalizeLanguageCode(string $value): string
	{
		$value = strtolower(trim($value));
		return preg_match('/^[a-z]{2}(?:-[a-z]{2})?$/', $value) === 1 ? $value : 'de';
	}

	/**
	 * @return list<string>
	 */
	private function parseSubmittedUrls(string $rawUrls): array
	{
		$lines = preg_split('/\r\n|\r|\n/', $rawUrls) ?: [];
		$urls = [];

		foreach ($lines as $line) {
			$url = $this->normalizeIndexingUrl($line);
			if ($url === '') {
				continue;
			}

			$urls[$url] = $url;
			if (count($urls) >= self::MAX_INDEXING_URLS) {
				break;
			}
		}

		return array_values($urls);
	}

	private function normalizeIndexingUrl(string $value): string
	{
		$url = $this->normalizeOptionalUrl($value, false);
		if ($url === '') {
			return '';
		}

		$urlAuthority = $this->normalizeComparableAuthority($url);
		if ($urlAuthority === '' || !in_array($urlAuthority, $this->getKnownSiteAuthorities(), true)) {
			return '';
		}

		return $url;
	}

	/**
	 * @return list<string>
	 */
	private function getKnownSiteAuthorities(): array
	{
		if ($this->knownSiteAuthorities !== null) {
			return $this->knownSiteAuthorities;
		}

		$authorities = [];
		$candidates = [];

		if (defined('SITE_URL')) {
			$candidates[] = (string)SITE_URL;
		}

		if (function_exists('cms_runtime_base_url')) {
			try {
				$candidates[] = (string)cms_runtime_base_url();
			} catch (\Throwable) {
				// Runtime-Basis-URL ist optional; SITE_URL bleibt Fallback.
			}
		}

		foreach ($candidates as $candidate) {
			$authority = $this->normalizeComparableAuthority($candidate);
			if ($authority === '') {
				continue;
			}

			$authorities[$authority] = true;
		}

		$this->knownSiteAuthorities = array_keys($authorities);

		return $this->knownSiteAuthorities;
	}

	private function normalizeComparableAuthority(string $url): string
	{
		$parts = parse_url(trim($url));
		if (!is_array($parts) || empty($parts['host'])) {
			return '';
		}

		$authority = strtolower((string)$parts['host']);
		$port = isset($parts['port']) ? (int)$parts['port'] : 0;
		if ($port > 0) {
			$authority .= ':' . $port;
		}

		return $authority;
	}

	private function normalizeAuditRows(array $auditRows): array
	{
		return array_map(static function (array $row): array {
			$analysis = (array)($row['analysis'] ?? []);
			$status = (string)($analysis['status'] ?? ($row['seo_score'] ?? 'warning'));
			if (!in_array($status, ['good', 'warning', 'bad'], true)) {
				$status = 'warning';
			}

			$row['seo_score'] = $status;
			$row['seo_score_value'] = (int)($analysis['score'] ?? ($row['seo_score_value'] ?? 0));
			$row['seo_issues'] = array_values($row['seo_issues'] ?? array_map(static function (array $rule): array {
				return [
					'type' => !empty($rule['passed']) ? 'good' : 'warning',
					'msg' => (string)($rule['label'] ?? ''),
					'detail' => (string)($rule['message'] ?? ''),
				];
			}, array_filter((array)($analysis['rules'] ?? []), static fn(array $rule): bool => empty($rule['passed']))));

			return $row;
		}, $auditRows);
	}

	private function sanitizeLogValue(string $value, int $maxLength = 240): string
	{
		$value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', trim($value)) ?? '';

		return function_exists('mb_substr') ? mb_substr($value, 0, $maxLength) : substr($value, 0, $maxLength);
	}

	private function normalizeIndexNowKey(string $value): string
	{
		$value = trim($value);
		if ($value === '') {
			return '';
		}

		return preg_match(IndexingService::INDEXNOW_KEY_PATTERN, $value) === 1 ? $value : '';
	}

	/**
	 * Search-Console-Property: Domain-Property („sc-domain:example.de“) oder URL-Präfix („https://www.example.de/“).
	 * Liefert '' für leere Eingaben und null für ungültige Werte.
	 */
	private function normalizeSearchConsoleProperty(string $value): ?string
	{
		$value = trim($value);
		if ($value === '') {
			return '';
		}

		$domain = null;
		if (stripos($value, 'sc-domain:') === 0) {
			$domain = strtolower(trim(substr($value, strlen('sc-domain:'))));
		} elseif (!str_contains($value, '/') && !str_contains($value, ':')) {
			// Reiner Domainname (z. B. aus der früheren Freitext-Eingabe) → Domain-Property.
			$domain = strtolower($value);
		}

		if ($domain !== null) {
			$isDomain = strlen($domain) <= 253
				&& preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/', $domain) === 1;

			return $isDomain ? 'sc-domain:' . $domain : null;
		}

		$url = $this->normalizeOptionalUrl($value, false);
		if ($url === '' || (string)parse_url($url, PHP_URL_HOST) === '') {
			return null;
		}

		return (string)parse_url($url, PHP_URL_PATH) === '' ? $url . '/' : $url;
	}

	/**
	 * Daten für den Bereich „Suchmaschinen“ (IndexNow, Google, Webmaster-Verifizierung).
	 */
	private function getSearchEnginesData(): array
	{
		$settings = $this->loadSettings(self::SEARCH_ENGINE_DEFAULTS);
		$gscProperty = (string)($settings['seo_analytics_gsc_property'] ?? '');

		return [
			'settings' => $settings,
			'indexnow' => $this->indexingService->getIndexNowConfigurationStatus(),
			'queue' => $this->indexingService->getIndexNowQueueStatus(),
			'verification' => [
				'engines' => SearchEngineVerification::ENGINES,
				'codes' => SearchEngineVerification::getCodes(),
			],
			'google_access_token_available' => $this->indexingService->hasGoogleAccessToken(),
			'search_console_url' => 'https://search.google.com/search-console'
				. ($gscProperty !== '' ? '?resource_id=' . rawurlencode($gscProperty) : ''),
			'recent_content_ranges' => $this->indexingService->getRecentContentRangeOptions(),
			'recent_content_targets' => $this->indexingService->getRecentContentTargetOptions(),
			'key_length' => [
				'min' => IndexingService::INDEXNOW_KEY_MIN_LENGTH,
				'max' => IndexingService::INDEXNOW_KEY_MAX_LENGTH,
				'default' => IndexingService::INDEXNOW_KEY_DEFAULT_LENGTH,
			],
			'response_codes' => IndexingService::INDEXNOW_RESPONSE_CODES,
			'max_urls_per_request' => IndexingService::INDEXNOW_MAX_URLS_PER_REQUEST,
			'max_manual_urls' => self::MAX_INDEXING_URLS,
		];
	}

	/**
	 * @param list<string> $availableFiles
	 */
	private function normalizeIndexNowKeyFile(string $value, array $availableFiles): string
	{
		$value = trim($value);
		if ($value === '') {
			return '';
		}

		if (preg_match('/^[A-Za-z0-9._-]+\.txt$/', $value) !== 1) {
			return '';
		}

		return in_array($value, $availableFiles, true) ? $value : '';
	}
}
