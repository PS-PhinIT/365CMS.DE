<?php
/**
 * Audit 4.2.0 (AP-17, Punkt 17.6): Im Wartungsmodus bleiben die zugeordneten und veröffentlichten Seiten für Impressum,
 * Datenschutzerklärung und Barrierefreiheitserklärung erreichbar, und die Wartungsseite verlinkt sie. Vorher lieferten
 * auch diese Seiten 503, und die Wartungsseite enthielt nur den Link zur Startseite.
 * Ohne Datenbank: Optionen, Seiten und Anmeldung im Speicher. Wird von TESTS/security/run.php eingebunden.
 */

declare(strict_types=1);

T::run('AP-17 / 17.6: Pflichtseiten im Wartungsmodus erreichbar und verlinkt', static function (): void {
    $optionRef = new ReflectionProperty(\CMS\Services\OptionStore::class, 'instance');
    $pageRef = new ReflectionProperty(\CMS\PageManager::class, 'instance');
    $authRef = new ReflectionProperty(\CMS\Auth::class, 'instance');
    $saved = [$optionRef->getValue(), $pageRef->getValue(), $authRef->getValue()];

    $options = (new ReflectionClass(\CMS\Services\OptionStore::class))->newInstanceWithoutConstructor();
    $setOptions = static function (array $values) use ($options): void {
        \Closure::bind(function () use ($values): void {
            $this->values = $values;
            $this->autoloaded = true;
            $this->complete = true;
            $this->lazy = [];
        }, $options, \CMS\Services\OptionStore::class)();
    };
    $pages = new class () extends \CMS\PageManager {
        /** @var array<int, array<string, mixed>> */
        public array $rows = [];

        public function __construct()
        {
        }

        public function storedPage(int $id): ?array
        {
            return $this->rows[$id] ?? null;
        }
    };
    $pages->rows = [
        1 => ['id' => 1, 'slug' => 'impressum', 'title' => 'Impressum', 'status' => 'published', 'trashed_at' => null],
        2 => ['id' => 2, 'slug' => 'datenschutz', 'title' => 'Datenschutzerklärung', 'status' => 'published', 'trashed_at' => null],
        3 => ['id' => 3, 'slug' => 'agb', 'title' => 'AGB', 'status' => 'published', 'trashed_at' => null],
        5 => ['id' => 5, 'slug' => 'barrierefreiheit', 'title' => 'Erklärung zur Barrierefreiheit', 'status' => 'published', 'trashed_at' => null],
        6 => ['id' => 6, 'slug' => 'impressum-entwurf', 'title' => 'Entwurf', 'status' => 'draft', 'trashed_at' => null],
        7 => ['id' => 7, 'slug' => 'impressum-alt', 'title' => 'Alt', 'status' => 'published', 'trashed_at' => '2026-12-01 10:00:00'],
    ];
    $auth = (new ReflectionClass(\CMS\Auth::class))->newInstanceWithoutConstructor();

    $routerClass = new ReflectionClass(\CMS\Router::class);
    $newRouter = static fn (): object => $routerClass->newInstanceWithoutConstructor();
    $serves = static function (object $router, string $uri) use ($routerClass): bool {
        return (bool) $routerClass->getMethod('shouldServeMaintenancePage')->invoke($router, $uri);
    };

    try {
        $optionRef->setValue(null, $options);
        $pageRef->setValue(null, $pages);
        $authRef->setValue(null, $auth);

        $setOptions(['maintenance_mode' => '1', 'imprint_page_id' => '1', 'privacy_page_id' => '2', 'terms_page_id' => '3', 'accessibility_page_id' => '5']);
        $router = $newRouter();
        T::check($serves($router, '/'), 'Startseite: Wartungsseite');
        T::check($serves($router, '/agb'), 'AGB: Wartungsseite (keine Pflichtseite nach § 5 DDG)');
        T::check($serves($router, '/forum'), 'Forum: Wartungsseite');
        T::check(!$serves($router, '/impressum'), 'Impressum erreichbar');
        T::check(!$serves($router, '/impressum/'), 'Impressum mit Schrägstrich erreichbar');
        T::check(!$serves($router, '/datenschutz'), 'Datenschutzerklärung erreichbar');
        T::check(!$serves($router, '/barrierefreiheit'), 'Barrierefreiheitserklärung erreichbar');

        $nav = (string) $routerClass->getMethod('maintenanceLegalNav')->invoke($router);
        foreach (['/impressum' => 'Impressum', '/datenschutz' => 'Datenschutzerklärung', '/barrierefreiheit' => 'Erklärung zur Barrierefreiheit'] as $href => $title) {
            T::check(str_contains($nav, '<a href="' . $href . '">' . $title . '</a>'), 'Wartungsseite verlinkt ' . $title);
        }
        T::check(!str_contains($nav, '/agb'), 'Wartungsseite verlinkt keine weiteren Seiten');

        // Nur zugeordnete, veröffentlichte und nicht gelöschte Seiten; keine Zuordnung bedeutet keine Ausnahme.
        $setOptions(['maintenance_mode' => '1', 'imprint_page_id' => '6', 'privacy_page_id' => '7']);
        $router = $newRouter();
        T::check($serves($router, '/impressum-entwurf'), 'Entwurf bleibt gesperrt');
        T::check($serves($router, '/impressum-alt'), 'Seite im Papierkorb bleibt gesperrt');
        T::check($serves($router, '/impressum'), 'ohne Zuordnung keine Ausnahme für /impressum');
        T::same('', (string) $routerClass->getMethod('maintenanceLegalNav')->invoke($router), 'ohne veröffentlichte Pflichtseite keine Linkleiste');

        $setOptions(['maintenance_mode' => '0', 'imprint_page_id' => '1']);
        T::check(!$serves($newRouter(), '/forum'), 'ohne Wartungsmodus keine Wartungsseite');

        $source = (string) file_get_contents(ABSPATH . 'core/Router.php');
        $render = substr($source, (int) strpos($source, 'private function renderMaintenancePage'), 4000);
        T::check(substr_count($render, '$legalNav') >= 3, 'Linkleiste in Theme-Wartungsseite und Rückfallseite');
    } finally {
        $optionRef->setValue(null, $saved[0]);
        $pageRef->setValue(null, $saved[1]);
        $authRef->setValue(null, $saved[2]);
    }
});

T::run('AP-17 / 17.6: Mitgliederbereich und Anmeldeseiten verlinken die Pflichtseiten', static function (): void {
    $optionRef = new ReflectionProperty(\CMS\Services\OptionStore::class, 'instance');
    $pageRef = new ReflectionProperty(\CMS\PageManager::class, 'instance');
    $saved = [$optionRef->getValue(), $pageRef->getValue()];

    $options = (new ReflectionClass(\CMS\Services\OptionStore::class))->newInstanceWithoutConstructor();
    \Closure::bind(function (): void {
        $this->values = ['imprint_page_id' => '1', 'privacy_page_id' => '2', 'accessibility_page_id' => '5'];
        $this->autoloaded = true;
        $this->complete = true;
        $this->lazy = [];
    }, $options, \CMS\Services\OptionStore::class)();
    $rows = [
        1 => ['id' => 1, 'slug' => 'impressum', 'title' => 'Impressum', 'status' => 'published', 'trashed_at' => null],
        2 => ['id' => 2, 'slug' => 'datenschutz', 'title' => 'Datenschutzerklärung', 'status' => 'published', 'trashed_at' => null],
        5 => ['id' => 5, 'slug' => 'barrierefreiheit', 'title' => 'Erklärung zur Barrierefreiheit', 'status' => 'published', 'trashed_at' => null],
    ];
    $pages = new class ($rows) extends \CMS\PageManager {
        public function __construct(private array $rows)
        {
        }

        public function storedPage(int $id): ?array
        {
            return $this->rows[$id] ?? null;
        }
    };
    $db = new class ($rows) extends \CMS\Database {
        public function __construct(private array $rows)
        {
        }

        public function get_row(string $query, array $params = []): ?object
        {
            $row = $this->rows[(int) ($params[0] ?? 0)] ?? null;

            return $row !== null && $row['status'] === 'published' ? (object) $row : null;
        }
    };

    try {
        $optionRef->setValue(null, $options);
        $pageRef->setValue(null, $pages);

        T::same(
            '<nav class="member-footer-legal" aria-label="Rechtliche Hinweise"><a href="/impressum">Impressum</a> · <a href="/datenschutz">Datenschutzerklärung</a> · <a href="/barrierefreiheit">Erklärung zur Barrierefreiheit</a></nav>',
            \CMS\Services\Legal\LegalPageLinks::navHtml('member-footer-legal'),
            'Linkleiste nennt Impressum, Datenschutz und Barrierefreiheit'
        );
        $footer = (string) file_get_contents(ABSPATH . 'member/partials/footer.php');
        T::check(str_contains($footer, "LegalPageLinks::navHtml('member-footer-legal')") && str_contains($footer, '<?= $footerLegal ?>'), 'Fuß des Mitgliederbereichs gibt die Linkleiste aus');

        $authClass = new ReflectionClass(\CMS\Services\CmsAuthPageService::class);
        $authPages = $authClass->newInstanceWithoutConstructor();
        \Closure::bind(function () use ($db): void {
            $this->db = $db;
            $this->prefix = 'cms_';
        }, $authPages, \CMS\Services\CmsAuthPageService::class)();
        $links = $authClass->getMethod('resolveLegalLinks')->invoke($authPages, ['imprint_page_id' => 1, 'privacy_page_id' => 2]);
        T::same(['url' => '/barrierefreiheit', 'title' => 'Erklärung zur Barrierefreiheit'], $links['accessibility'] ?? null, 'Anmeldeseiten: Barrierefreiheitserklärung aufgelöst');
        T::same('/impressum', $links['imprint']['url'] ?? null, 'Anmeldeseiten: Impressum unverändert');
        $view = (string) file_get_contents(ABSPATH . 'views/auth/cms-auth.php');
        T::check(str_contains($view, "\$legalLinks['accessibility']['url']"), 'Anmeldeseiten-Vorlage gibt den Link aus');
    } finally {
        $optionRef->setValue(null, $saved[0]);
        $pageRef->setValue(null, $saved[1]);
    }
});
