<?php
declare(strict_types=1);

/**
 * Freigaben und Aufgaben (4.5.1): Listen, Ansicht eines Inhalts und Entscheidungen.
 *
 * Entschieden wird über dieselben Methoden wie in den Editoren; Recht am Inhalt, gesehener Stand, Checkliste und Protokoll gelten damit
 * genauso.
 *
 * @package CMSv2\Admin\Modules
 */

if (!defined('ABSPATH')) {
    exit;
}

use CMS\Services\Content\Approval\ApprovalInbox;
use CMS\Services\Content\Approval\ApprovalSubject;
use CMS\Services\Content\Approval\ContentReviews;
use CMS\Services\Content\ContentWorkflow;
use CMS\Services\Content\Drafts\DraftEditor;
use CMS\Services\Content\EditLockService;
use CMS\Services\Content\Notes\ContentNoteService;
use CMS\Services\Content\Types\ContentTypeRepository;
use CMS\Services\ContentEditPermission;

class ContentReviewsModule
{
    public const TABS = ['review', 'submitted', 'tasks', 'mentions'];
    private const PER_PAGE = 25;
    private const STEPS = ['approve', 'return', 'publish', 'emergency'];

    private int $userId;

    public function __construct()
    {
        $this->userId = ContentEditPermission::currentUserId();
    }

    /** @return array<string, mixed> */
    public function requestContext(): array
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            return ['data' => []];
        }
        if (!isset($_GET['id'])) {
            return ['data' => $this->listData($_GET)];
        }
        $content = $this->content($_GET);
        if ($content === null) {
            $_SESSION['admin_alert'] = ['type' => 'danger', 'message' => ContentReviews::text('not_found')];
            header('Location: ' . ContentReviews::ROUTE, true, 303);
            exit;
        }

        return $this->detailContext($content);
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    private function listData(array $query): array
    {
        $tab = in_array($query['tab'] ?? null, self::TABS, true) ? (string) $query['tab'] : self::TABS[0];
        $page = is_string($query['page'] ?? null) && ctype_digit($query['page']) ? max(1, min(100000, (int) $query['page'])) : 1;
        $withDone = ($query['done'] ?? '') === '1' && in_array($tab, ['tasks', 'mentions'], true);
        $inbox = ApprovalInbox::getInstance();
        $notes = ContentReviews::usesNotes() ? ContentNoteService::getInstance() : null;
        $none = ['items' => [], 'total' => 0, 'page' => 1, 'pages' => 1];
        $list = match ($tab) {
            'submitted' => $inbox->submittedBy($this->userId, $page, self::PER_PAGE),
            'tasks' => $notes?->tasksFor($this->userId, $page, self::PER_PAGE, $withDone) ?? $none,
            'mentions' => $notes?->mentionsFor($this->userId, $page, self::PER_PAGE, $withDone) ?? $none,
            default => $inbox->toReview($this->userId, $page, self::PER_PAGE),
        };
        if ($list['items'] === [] && $page > 1 && $list['total'] > 0 && $notes !== null) {
            // Die Liste ist inzwischen kürzer: letzte vorhandene Seite statt einer leeren.
            return $this->listData(['page' => (string) $list['pages']] + $query);
        }
        $counts = $inbox->counts($this->userId);

        return [
            'view' => 'list',
            'tab' => $tab,
            'items' => $list['items'],
            'with_done' => $withDone,
            'pagination' => ['page' => $list['page'], 'pages' => $list['pages'], 'per_page' => self::PER_PAGE, 'total' => $list['total']],
            'counts' => [
                'review' => $counts['to_review'],
                'submitted' => $counts['submitted'],
                'tasks' => $notes?->tasksFor($this->userId, 1, 1)['total'] ?? 0,
                'mentions' => $notes?->mentionsFor($this->userId, 1, 1)['total'] ?? 0,
            ],
        ];
    }

    /** @param array<string, mixed> $source @return array<string, mixed>|null */
    private function content(array $source): ?array
    {
        $text = static fn (string $name): string => is_string($source[$name] ?? null) ? $source[$name] : '';

        return ctype_digit($text('id')) && strlen($text('id')) < 11 ? ContentReviews::find($text('type'), (int) $text('id'), $text('locale'), $this->userId) : null;
    }

    /**
     * @param array<string, mixed> $content
     * @param string $comment abgelehnter Kommentar: Er steht wieder im Feld
     * @return array<string, mixed>
     */
    private function detailContext(array $content, string $comment = ''): array
    {
        $data = ContentReviews::describe($content, $this->userId);

        return [
            'section' => 'detail',
            'view_file' => dirname(__DIR__, 2) . '/views/content/review.php',
            'page_title' => $data['title'],
            'page_assets' => [
                'css' => [cms_asset_url('css/admin-editor-tools.css'), cms_asset_url('css/admin-content-notes.css'), cms_asset_url('css/admin-content-reviews.css')],
                'js' => [cms_asset_url('js/admin-content-notes.js')],
            ],
            'data' => $data + ['comment' => $comment],
        ];
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public function handlePost(array $post): array
    {
        $content = $this->content($post);
        if ($content === null) {
            return ['success' => false, 'error' => ContentReviews::text('not_found')];
        }
        $step = is_string($post['decision'] ?? null) ? $post['decision'] : '';
        $comment = ContentWorkflow::cleanComment(is_string($post['comment'] ?? null) ? $post['comment'] : '');
        $result = in_array($step, self::STEPS, true) ? $this->decide($content, $step, $comment, $post) : ['success' => false, 'error' => ContentReviews::text('unknown_step')];
        if ($result['success']) {
            return ['success' => true, 'message' => (string) ($result['message'] ?? ContentReviews::text('done')), 'details' => $result['details'] ?? [], '__redirect' => ContentReviews::ROUTE]
                + (isset($result['type']) ? ['type' => $result['type']] : []);
        }
        // Abgelehnt: derselbe Inhalt mit dem Stand von jetzt, der Kommentar bleibt stehen.
        $current = $this->content($post);

        return array_intersect_key($result, array_flip(['success', 'error', 'message', 'type', 'details'])) + ($current === null ? [] : ['render_inline' => true, 'runtime_context' => $this->detailContext($current, $comment)]);
    }

    /**
     * @param array<string, mixed> $content
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function decide(array $content, string $step, string $comment, array $post): array
    {
        $text = static fn (string $name): string => is_string($post[$name] ?? null) ? $post[$name] : '';
        ['type' => $type, 'id' => $id, 'locale' => $locale] = $content;
        $seen = $text('approval_version');
        switch ($text('subject')) {
            case ApprovalSubject::DRAFT:
                return (new DraftEditor())->decide($content['key'], $step, [DraftEditor::FIELD_COMMENT => $comment] + $post, $this->userId);
            case ApprovalSubject::TRANSLATION:
                require_once dirname(__DIR__) . '/translations/TranslationsModule.php';

                return (new TranslationsModule())->approval($content['entity'], $id, $locale, ['approval_step' => $step, 'approval_comment' => $comment, 'approval_version' => $seen]);
            case ApprovalSubject::CONTENT:
                break;
            default:
                return ['success' => false, 'error' => ContentReviews::text('unknown_step')];
        }
        $base = $text(EditLockService::FIELD_VERSION);
        // Anders als eine Liste zeigt diese Seite den Inhalt: Ohne Angabe, welchen Stand sie gezeigt hat, entscheidet hier niemand.
        if ($locale !== '' || ($base === '' && $step !== 'return')) {
            return ['success' => false, 'type' => 'warning', 'error' => ContentReviews::text('reload')];
        }
        if ($type === ContentWorkflow::TYPE_POST) {
            require_once dirname(__DIR__) . '/posts/PostsModule.php';

            return (new PostsModule())->workflowAction($step, $id, $comment, $base, $seen);
        }
        if ($type === ContentWorkflow::TYPE_PAGE) {
            require_once dirname(__DIR__) . '/pages/PagesModule.php';

            return (new PagesModule())->workflowAction($step, $id, $comment, $base, $seen);
        }
        require_once dirname(__DIR__) . '/content-types/ContentEntriesModule.php';
        $definition = ContentTypeRepository::getInstance()->byKey($type);

        return $definition === null ? ['success' => false, 'error' => ContentReviews::text('not_found')] : (new ContentEntriesModule($definition))->handlePost([
            '_action' => 'workflow', 'id' => $id, 'workflow_action' => $step, 'workflow_comment' => $comment, EditLockService::FIELD_VERSION => $base, 'approval_version' => $seen,
        ]);
    }
}
