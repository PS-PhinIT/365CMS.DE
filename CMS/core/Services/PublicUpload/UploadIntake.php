<?php
/**
 * Annahme von Dateien auf der Upload-Seite (4.5.2), ohne eigene Oberfläche und ohne eigene Adresse.
 *
 * Mit JavaScript: handle() nimmt `action` = `begin`, `start`, `append`, `complete` oder `abort` und antwortet mit einem Feld für JSON. `begin` prüft
 * Angaben, Einwilligung, Zeitmarke und Captcha und legt einen Vorgang in der Sitzung an, `start` meldet je Datei einen Upload an, `append` hängt
 * ein Teilstück an, `complete` schließt ab. Ohne JavaScript: submit() mit allen Dateien in einer Anfrage.
 *
 * Jeder Schritt fragt UploadAccess neu. Gezählt werden Einsendungen je Stunde beim Beginn, eine Einladung beim Abschluss unter Zeilensperre.
 *
 * @package CMSv2\Core\Services\PublicUpload
 */

declare(strict_types=1);

namespace CMS\Services\PublicUpload;

use CMS\Database;
use CMS\Hooks;
use CMS\Security;
use CMS\Services\Community\Support\Transaction;
use CMS\Services\Content\ContentLock;
use CMS\Services\Forms\FormSpamGuard;
use CMS\Services\Media\ChunkedUploadService;
use CMS\Services\Media\LocalUploadSource;
use CMS\Services\PrivateStorageService;
use CMS\WP_Error;

if (!defined('ABSPATH')) {
    exit;
}

final class UploadIntake
{
    public const CSRF_ACTION = 'public_upload';
    /** Schlüssel der Zeitmarke und des Captchas (FormSpamGuard). */
    public const FORM_KEY = 'public_upload';
    public const PURPOSE = 'public-upload';
    public const RECEIVED_ACTION = 'cms_public_upload_received';
    public const ACTIONS = ['begin', 'start', 'append', 'complete', 'abort'];

    /** Bleibt auf dem Datenträger frei, damit Website und Datenbank weiterlaufen. */
    private const DISK_RESERVE = 104857600;
    private const MAX_DRAFTS = 10;
    /** So viele volle Einsendungen kann jemand zugleich hochladen, etwa in zwei Fenstern. */
    private const OPEN_DRAFTS = 2;
    private const REFERENCE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    private const INBOX_LOCK = 'upload:inbox';

    /** HTTP-Status je Fehler; alles andere 422. */
    private const STATUS = ['disabled' => 404, 'access' => 403, 'invitation' => 403, 'csrf' => 403, 'rate_limit' => 429, 'unknown' => 404, 'offset' => 409, 'incomplete' => 409, 'busy' => 503, 'write' => 500, 'inbox_full' => 507, 'disk_full' => 507, 'too_large' => 413];

    private static ?self $instance = null;

    public static function getInstance(): self
    {
        return self::$instance ??= new self(
            Database::instance(),
            PublicUploadSettings::getInstance(),
            UploadAccess::getInstance(),
            UploadRepository::getInstance(),
            ChunkedUploadService::getInstance()
        );
    }

    /** @param (\Closure(): (float|false))|null $freeBytes freier Platz im privaten Speicher, austauschbar für Prüfungen */
    public function __construct(
        private readonly Database $db,
        private readonly PublicUploadSettings $settings,
        private readonly UploadAccess $access,
        private readonly UploadRepository $repository,
        private readonly ChunkedUploadService $chunks,
        private readonly ?\Closure $freeBytes = null,
    ) {
    }

    // ── Für die Seite ──────────────────────────────────────────────────────

    /** Prüfwert für das Formular (`csrf_token`), einmal gültig. */
    public static function csrfToken(): string
    {
        return Security::instance()->generateToken(self::CSRF_ACTION);
    }

    /** Zeitmarke für das Feld `FormSpamGuard::TIME_FIELD`. */
    public static function timeToken(): string
    {
        return FormSpamGuard::timestampToken(self::FORM_KEY);
    }

    /** Captcha als HTML, '' wenn dieser Zugang keines braucht. */
    public static function captchaHtml(UploadGrant $grant): string
    {
        return $grant->captchaRequired ? FormSpamGuard::captchaHtml(self::FORM_KEY) : '';
    }

    /** Hat PHP den Inhalt der Anfrage verworfen, weil er über `post_max_size` lag? Dann fehlt auch der Prüfwert. */
    public static function postTooLarge(): bool
    {
        $limit = ChunkedUploadService::iniBytes((string) ini_get('post_max_size'));

        return $limit > 0 && $_POST === [] && $_FILES === [] && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $limit;
    }

    /** Was der einfache Upload ohne JavaScript auf diesem Server höchstens annimmt. PHP verwirft weitere Dateien ohne Meldung. */
    public static function simpleLimits(UploadGrant $grant): UploadLimits
    {
        $upload = ChunkedUploadService::iniBytes((string) ini_get('upload_max_filesize')) ?: PHP_INT_MAX;
        $post = ChunkedUploadService::iniBytes((string) ini_get('post_max_size')) ?: PHP_INT_MAX;
        $files = (int) ini_get('max_file_uploads');

        return new UploadLimits(
            min($grant->limits->fileBytes, $upload),
            $files > 1 ? min($grant->limits->files, $files - 1) : $grant->limits->files,
            min($grant->limits->submissionBytes, $post),
            $grant->limits->perHour
        );
    }

    /**
     * Einwilligungstext, der zur Anfrage gehört; leer = keiner eingestellt oder nicht verlangt.
     */
    public function consentText(string $locale): string
    {
        if (!$this->settings->bool('consent_required')) {
            return '';
        }
        $own = $this->settings->text('consent', $locale);

        return $own !== '' ? $own : UploadText::t('public_upload.default.consent', $locale);
    }

    // ── Annahme ────────────────────────────────────────────────────────────

    /**
     * Anfrage des Skripts.
     *
     * @param array<string, mixed> $post `action`, `csrf_token` und je Aktion:
     *        `begin`: `name`, `email`, `message`, `consent`, Zeitmarke, Honeypot, Captcha; `draft` setzt einen offenen Vorgang fort;
     *        `start`: `draft`, `name`, `size`, `fingerprint`; `append`: `draft`, `id`, `offset`, `sha256`; `complete`: `draft`; `abort`: `draft` und `id` (leer = ganzer Vorgang)
     * @param array<string, mixed> $files `$_FILES`, bei `append` mit `chunk`
     * @return array<string, mixed> `success`, `status` (HTTP), `new_token`; bei Erfolg je Aktion `draft` und `files`, `id`/`offset`/`size`/`chunk_size`, `complete` oder
     *         `reference`/`message`; bei Fehlern `code`, `error` und, wenn bekannt, `field` oder `offset`
     */
    public function handle(array $post, array $files, string $locale = 'de'): array
    {
        if (!$this->settings->isEnabled()) {
            return $this->failure('disabled', $locale);
        }
        $action = self::string($post, 'action');
        if (!Security::instance()->verifyToken($post['csrf_token'] ?? null, self::CSRF_ACTION)) {
            $answer = $this->failure('csrf', $locale);
        } else {
            try {
                $answer = match ($action) {
                    'begin' => $this->begin($post, $locale),
                    'start' => $this->start($post, $locale),
                    'append' => $this->append($post, $files, $locale),
                    'complete' => $this->complete($post, $locale),
                    'abort' => $this->abort($post),
                    default => $this->failure('invalid', $locale),
                };
            } catch (\Throwable $e) {
                error_log('Upload-Seite: ' . $action . ' gescheitert (' . $e::class . ')');
                $answer = $this->failure('write', $locale);
            }
        }

        return $answer + ['new_token' => self::csrfToken()];
    }

    /**
     * Einfacher Upload ohne JavaScript: Angaben und alle Dateien (`files[]`) in einer Anfrage.
     *
     * @param array<string, mixed> $post wie `begin`
     * @param array<string, mixed> $files `$_FILES`
     * @return array<string, mixed> wie handle() nach `complete`, ohne `new_token`
     */
    public function submit(array $post, array $files, string $locale = 'de'): array
    {
        if (!$this->settings->isEnabled()) {
            return $this->failure('disabled', $locale);
        }
        if (self::postTooLarge()) {
            return $this->failure('too_large', $locale, ['{limit}' => UploadText::bytes(ChunkedUploadService::iniBytes((string) ini_get('post_max_size')), $locale)]);
        }
        $token = hash('sha256', self::string($post, 'csrf_token'));
        $session = &$_SESSION[UploadAccess::SESSION_KEY];
        if (is_string($session['sent'][$token] ?? null)) {
            // Doppelklick auf „Absenden“: Der Prüfwert ist verbraucht, die Einsendung aber schon da.
            return $this->received($session['sent'][$token], $locale);
        }
        if (!Security::instance()->verifyToken($post['csrf_token'] ?? null, self::CSRF_ACTION)) {
            return $this->failure('csrf', $locale);
        }
        $grant = $this->access->grant();
        if ($grant === null) {
            return $this->failure($this->access->invitationLapsed() ? 'invitation' : 'access', $locale);
        }
        try {
            // Dateien vor den Angaben: Ein Captcha gilt nur einmal und soll nicht an einer falschen Endung verloren gehen.
            $sources = $this->simpleFiles($files, self::simpleLimits($grant), $locale);
            if (isset($sources['code'])) {
                return $sources;
            }
            $data = $this->validate($post, $grant, $locale);
            if (isset($data['code'])) {
                return $data;
            }
            $answer = $this->store($grant, $data, $sources, $locale);
        } catch (\Throwable $e) {
            error_log('Upload-Seite: einfacher Upload gescheitert (' . $e::class . ')');

            return $this->failure('write', $locale);
        }
        if ($answer['success']) {
            $session['sent'] = array_slice((array) ($session['sent'] ?? []) + [$token => $answer['reference']], -self::MAX_DRAFTS, null, true);
        }

        return $answer;
    }

    // ── Schritte mit JavaScript ────────────────────────────────────────────

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function begin(array $post, string $locale): array
    {
        $known = self::string($post, 'draft');
        $draft = $known !== '' ? $this->draft($known) : null;
        if (isset($draft['done'])) {
            $draft = null;
        }
        $grant = $draft !== null ? $this->grantOf($draft) : $this->access->grant();
        if ($grant === null) {
            return $this->failure($this->access->invitationLapsed() ? 'invitation' : 'access', $locale);
        }
        if ($draft !== null) {
            // Fortsetzen nach einem Neuladen: Angaben neu, Zeitmarke, Captcha und Stundengrenze galten schon.
            $data = $this->fields($post, $locale);
            if (isset($data['code'])) {
                return $data;
            }
            $this->saveDraft($known, ['data' => $data] + $draft);

            return $this->success(['draft' => $known, 'files' => $this->draftFiles($draft, $grant)]);
        }
        $data = $this->validate($post, $grant, $locale);
        if (isset($data['code'])) {
            return $data;
        }
        $id = bin2hex(random_bytes(16));
        $this->saveDraft($id, ['key' => $grant->key(), 'owner' => $grant->owner, 'data' => $data, 'files' => []]);

        return $this->success(['draft' => $id, 'files' => []]);
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function start(array $post, string $locale): array
    {
        [$draftId, $draft, $grant, $error] = $this->resume($post, $locale);
        if ($error !== null) {
            return $error;
        }
        $name = UploadText::fileName(self::string($post, 'name'));
        $size = (int) self::string($post, 'size');
        $allowed = $this->settings->allowedExtensions();
        $problem = $name === '' ? 'no_extension' : UploadTypePolicy::checkName($name, $allowed);
        if ($problem === '' && $size < 1) {
            $problem = 'empty';
        }
        if ($problem !== '') {
            return $this->fileFailure($problem, $name, $locale);
        }
        $open = $this->draftFiles($draft, $grant);
        // Schreibweise wie in ChunkedUploadService: Sonst gälte eine Datei hier als fortgesetzt, dort aber als neu, und umginge die Grenzen.
        $fingerprint = ChunkedUploadService::fingerprint(self::string($post, 'fingerprint'));
        // Dieselbe Datei noch einmal gemeldet heißt fortsetzen; sie zählt nicht doppelt.
        $others = array_filter($open, static fn (array $file): bool => $fingerprint === '' || $file['fingerprint'] !== $fingerprint || $file['name'] !== $name || $file['size'] !== $size);
        $problem = self::exceeds($grant->limits, [...array_column($others, 'size'), $size]);
        if ($problem !== '') {
            return $this->limitFailure($problem, $grant->limits, $name, $locale);
        }

        $entry = ['name' => $name, 'size' => $size, 'target' => $grant->key() . '#' . $draftId, 'purpose' => self::PURPOSE, 'fingerprint' => $fingerprint];
        $continues = count($others) < count($open);
        $result = ContentLock::run(self::INBOX_LOCK, function () use ($grant, $entry, $size, $continues): array|WP_Error {
            if (!$continues) {
                $problem = $this->spaceProblem($size);
                if ($problem !== '') {
                    return new WP_Error('chunk_' . $problem);
                }
            }

            return $this->chunks->start(0, $entry, self::OPEN_DRAFTS * $grant->limits->files, -1, $grant->owner);
        }, static fn (): WP_Error => new WP_Error('chunk_busy'));
        if ($result instanceof WP_Error) {
            return $this->chunkFailure($result, $locale);
        }
        $draft['files'][$result['id']] = $fingerprint;
        $this->saveDraft($draftId, $draft);

        return $this->success($result);
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $files
     * @return array<string, mixed>
     */
    private function append(array $post, array $files, string $locale): array
    {
        [$draftId, $draft, $grant, $error] = $this->resume($post, $locale);
        if ($error !== null) {
            return $error;
        }
        $id = self::string($post, 'id');
        if (!array_key_exists($id, $draft['files'])) {
            return $this->failure('unknown', $locale);
        }
        $chunk = is_array($files['chunk'] ?? null) ? $files['chunk'] : [];
        $path = is_string($chunk['tmp_name'] ?? null) ? $chunk['tmp_name'] : '';
        if (($chunk['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !(is_uploaded_file($path) || LocalUploadSource::isTrusted($path))) {
            return $this->failure('chunk', $locale);
        }
        $problem = $this->reclaim($id, $grant);
        if ($problem !== '') {
            return $this->failure($problem, $locale);
        }
        $sha256 = self::string($post, 'sha256');
        $result = $this->chunks->append(0, $id, (int) self::string($post, 'offset'), $path, preg_match('/^[0-9a-f]{64}$/Di', $sha256) === 1 ? $sha256 : '', $grant->owner);
        if ($result instanceof WP_Error) {
            return $this->chunkFailure($result, $locale);
        }
        if ($result['complete']) {
            $file = $this->chunks->inspect(0, $id, $grant->owner);
            $check = $file === null ? ['error' => 'empty'] : UploadTypePolicy::check($file['path'], $file['name'], $this->settings->allowedExtensions());
            if ($check['error'] !== '') {
                $this->chunks->abort(0, $id, $grant->owner);
                unset($draft['files'][$id]);
                $this->saveDraft($draftId, $draft);

                return $this->fileFailure($check['error'], (string) ($file['name'] ?? ''), $locale);
            }
        }

        return $this->success($result);
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function complete(array $post, string $locale): array
    {
        $done = $this->draft(self::string($post, 'draft'))['done'] ?? null;
        if (is_string($done)) {
            return $this->received($done, $locale);
        }
        [$draftId, $draft, $grant, $error] = $this->resume($post, $locale);
        if ($error !== null) {
            return $error;
        }
        $sources = [];
        foreach (array_keys($draft['files']) as $id) {
            $id = (string) $id;
            $file = $this->chunks->inspect(0, $id, $grant->owner);
            if ($file === null) {
                // Nach 24 Stunden weggeräumt: lieber nachfragen als eine Datei still weglassen.
                unset($draft['files'][$id]);
                $this->saveDraft($draftId, $draft);

                return $this->failure('unknown', $locale);
            }
            if ($file['received'] !== $file['size']) {
                return $this->failure('incomplete', $locale) + ['id' => $id, 'offset' => $file['received']];
            }
            $sources[] = ['name' => $file['name'], 'size' => $file['size'], 'path' => $file['path'], 'take' => function (string $target) use ($id, $grant): bool {
                $result = $this->chunks->finish(0, $id, self::PURPOSE, $grant->owner);

                return is_array($result) && LocalUploadSource::move($result['file']['tmp_name'], $target);
            }];
        }
        try {
            $answer = $this->store($grant, $draft['data'], $sources, $locale);
        } catch (\Throwable $e) {
            // Ein Teil der Dateien kann schon verschoben gewesen sein; ein zweiter Versuch fände sie nicht mehr.
            $this->discard($draftId, $draft, $grant->owner);

            throw $e;
        }
        if ($answer['success']) {
            $this->saveDraft($draftId, ['done' => $answer['reference'], 'files' => []]);
        } elseif (in_array($answer['code'], ['invitation', 'inbox_full'], true)) {
            $this->discard($draftId, $draft, $grant->owner);
        }

        return $answer;
    }

    /**
     * Abbrechen geht auch ohne gültigen Zugang: Es gibt nur Speicher frei.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function abort(array $post): array
    {
        $draftId = self::string($post, 'draft');
        $draft = $this->draft($draftId);
        if ($draft !== null && !isset($draft['done'])) {
            $owner = $draft['owner'];
            $id = self::string($post, 'id');
            if ($id === '') {
                $this->discard($draftId, $draft, $owner);
            } elseif (array_key_exists($id, $draft['files'])) {
                $this->chunks->abort(0, $id, $owner);
                unset($draft['files'][$id]);
                $this->saveDraft($draftId, $draft);
            }
        }

        return $this->success([]);
    }

    // ── Prüfen ─────────────────────────────────────────────────────────────

    /**
     * Vorgang und Zugang jedes Schritts.
     *
     * @param array<string, mixed> $post
     * @return array{string, array<string, mixed>, UploadGrant|null, array<string, mixed>|null} Kennung, Vorgang, Erlaubnis, Fehler
     */
    private function resume(array $post, string $locale): array
    {
        $id = self::string($post, 'draft');
        $draft = $this->draft($id);
        if ($draft === null || isset($draft['done'])) {
            return [$id, [], null, $this->failure('unknown', $locale)];
        }
        $grant = $this->grantOf($draft);
        if ($grant === null) {
            // Der Zugang ist weg, also auch, was schon hochgeladen war.
            $this->discard($id, $draft, $draft['owner']);

            return [$id, [], null, $this->failure(str_starts_with($draft['key'], 'invitation') ? 'invitation' : 'access', $locale)];
        }

        return [$id, $draft, $grant, null];
    }

    /**
     * Erlaubnis, unter der ein Vorgang begonnen hat; null nach dem Entzug oder nach einem Wechsel des Kontos.
     *
     * @param array<string, mixed> $draft
     */
    private function grantOf(array $draft): ?UploadGrant
    {
        $grant = $this->access->grantFor($draft['key']);

        return $grant !== null && $grant->owner === $draft['owner'] ? $grant : null;
    }

    /**
     * Angaben, Zeitmarke, Stundengrenze und Captcha einer neuen Einsendung. Das Captcha zuletzt vor dem Zählen, weil es nur einmal gilt.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed> Angaben für store() oder ein Fehler mit `code`
     */
    private function validate(array $post, UploadGrant $grant, string $locale): array
    {
        if (trim(self::string($post, FormSpamGuard::HONEYPOT_FIELD)) !== '') {
            return $this->failure('spam', $locale);
        }
        $started = FormSpamGuard::verifyTimestamp(self::string($post, FormSpamGuard::TIME_FIELD), self::FORM_KEY);
        if ($started === null) {
            return $this->failure('expired', $locale);
        }
        if (time() - $started < FormSpamGuard::MIN_SECONDS) {
            return $this->failure('too_fast', $locale);
        }
        $data = $this->fields($post, $locale);
        if (isset($data['code'])) {
            return $data;
        }
        if ($grant->captchaRequired && !FormSpamGuard::verifyCaptcha(self::FORM_KEY, $post)) {
            return $this->failure('captcha', $locale, [], ['field' => 'captcha']);
        }
        $action = 'public_upload_' . $grant->mode;
        $free = $grant->mode === 'login'
            ? Security::consumeDbIdentifierRateLimit('uid:' . $grant->userId, $action, $grant->limits->perHour, 3600)
            : Security::consumeDbRateLimit(Security::getClientIp(), $action, $grant->limits->perHour, 3600);

        return $free ? $data : $this->failure('rate_limit', $locale);
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function fields(array $post, string $locale): array
    {
        $data = [];
        foreach (['name' => 190, 'email' => 191, 'message' => 5000] as $field => $length) {
            $state = $this->settings->get('field_' . $field);
            $value = $state === 'off' ? '' : UploadText::clean(self::string($post, $field), $length, $field === 'message');
            if ($state === 'required' && $value === '') {
                return $this->failure($field . '_required', $locale, [], ['field' => $field]);
            }
            if ($field === 'email' && $value !== '' && (strlen($value) > 190 || filter_var($value, FILTER_VALIDATE_EMAIL) === false)) {
                return $this->failure('email', $locale, [], ['field' => $field]);
            }
            $data[$field] = $value !== '' ? $value : null;
        }
        $consent = $this->consentText($locale);
        if ($consent !== '' && !in_array(self::string($post, 'consent'), ['1', 'on', 'yes'], true)) {
            return $this->failure('consent', $locale, [], ['field' => 'consent']);
        }
        $data['consent'] = $consent !== '' ? hash('sha256', $consent) : null;

        return $data;
    }

    /**
     * @param array<string, mixed> $files
     * @return array<int|string, mixed> Quellen für store() oder ein Fehler mit `code`
     */
    private function simpleFiles(array $files, UploadLimits $limits, string $locale): array
    {
        $input = is_array($files['files'] ?? null) ? $files['files'] : [];
        $sources = [];
        foreach ((array) ($input['tmp_name'] ?? []) as $index => $path) {
            $error = (int) (((array) ($input['error'] ?? []))[$index] ?? UPLOAD_ERR_NO_FILE);
            $name = UploadText::fileName((string) (((array) ($input['name'] ?? []))[$index] ?? ''));
            if ($error === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
                return $this->limitFailure('file_too_large', $limits, $name, $locale);
            }
            if ($error !== UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path)) {
                return $this->failure('write', $locale);
            }
            $sources[] = ['name' => $name, 'size' => (int) filesize($path), 'path' => $path, 'take' => static fn (string $target): bool => move_uploaded_file($path, $target)];
        }
        $problem = self::exceeds($limits, array_column($sources, 'size'));
        if ($problem !== '') {
            return $this->limitFailure($problem, $limits, '', $locale);
        }
        foreach ($sources as $source) {
            $check = UploadTypePolicy::check($source['path'], $source['name'], $this->settings->allowedExtensions());
            if ($check['error'] !== '') {
                return $this->fileFailure($check['error'], $source['name'], $locale);
            }
        }

        return $sources !== [] ? $sources : $this->failure('no_files', $locale, [], ['field' => 'files']);
    }

    /**
     * Welche Grenze die Dateien überschreiten; '' = keine.
     *
     * @param list<int> $sizes
     */
    private static function exceeds(UploadLimits $limits, array $sizes): string
    {
        return match (true) {
            count($sizes) > $limits->files => 'too_many_files',
            $sizes !== [] && max($sizes) > $limits->fileBytes => 'file_too_large',
            array_sum($sizes) > $limits->submissionBytes => 'submission_too_large',
            default => '',
        };
    }

    /** Passt so viel noch in den Eingang und auf den Datenträger? Laufende Uploads sind angerechnet. Nur unter INBOX_LOCK. */
    private function spaceProblem(int $bytes): string
    {
        if ($this->repository->inboxBytes() + $this->chunks->reservedBytes(self::PURPOSE) + $bytes > $this->settings->int('inbox_max_mb') * 1048576) {
            return 'inbox_full';
        }
        $free = $this->freeBytes !== null ? ($this->freeBytes)() : @disk_free_space(PrivateStorageService::getInstance()->root());

        return is_numeric($free) && $free < $bytes + self::DISK_RESERVE ? 'disk_full' : '';
    }

    /** Ein unterbrochener Upload hat den Platz für seinen Rest abgegeben. Geht er weiter, muss der Rest noch passen; '' = er passt. */
    private function reclaim(string $id, UploadGrant $grant): string
    {
        if (empty($this->chunks->inspect(0, $id, $grant->owner)['idle'])) {
            return '';
        }

        return ContentLock::run(self::INBOX_LOCK, function () use ($id, $grant): string {
            $file = $this->chunks->inspect(0, $id, $grant->owner);
            $problem = $file !== null && $file['idle'] ? $this->spaceProblem($file['size'] - $file['received']) : '';
            if ($file !== null && $problem === '') {
                // Ab jetzt zählt er wieder mit der ganzen Größe.
                @touch($file['path']);
            }

            return $problem;
        }, static fn (): string => 'busy');
    }

    // ── Ablegen ────────────────────────────────────────────────────────────

    /**
     * Geprüfte Dateien ablegen und eintragen. Scheitert etwas, bleibt weder ein Eintrag noch ein Ordner zurück.
     *
     * @param array<string, mixed> $data
     * @param list<array{name: string, size: int, path: string, take: \Closure(string): bool}> $sources
     * @return array<string, mixed>
     */
    private function store(UploadGrant $grant, array $data, array $sources, string $locale): array
    {
        if ($sources === []) {
            return $this->failure('no_files', $locale, [], ['field' => 'files']);
        }
        $problem = self::exceeds($grant->limits, array_column($sources, 'size'));
        if ($problem !== '') {
            return $this->limitFailure($problem, $grant->limits, '', $locale);
        }
        $rows = [];
        foreach ($sources as $source) {
            // Auch hier: Die erlaubten Arten können sich seit dem Hochladen geändert haben.
            $check = UploadTypePolicy::check($source['path'], $source['name'], $this->settings->allowedExtensions());
            if ($check['error'] !== '') {
                return $this->fileFailure($check['error'], $source['name'], $locale);
            }
            $rows[] = ['name' => $source['name'], 'stored' => PrivateStorageService::getInstance()->randomFilename(), 'extension' => UploadTypePolicy::extension($source['name']),
                'mime' => substr($check['mime'], 0, 127), 'size' => $source['size'], 'sha256' => (string) hash_file('sha256', $source['path']), 'take' => $source['take']];
        }

        $result = ContentLock::run(self::INBOX_LOCK, function () use ($grant, $data, $rows, $sources): array|string {
            // Dateien aus Teilstücken stehen schon in reservedBytes(), die des einfachen Uploads noch nicht.
            $parts = realpath($this->chunks->directory());
            $new = array_sum(array_map(static fn (array $source): int => $parts !== false && str_starts_with((string) realpath($source['path']), $parts . DIRECTORY_SEPARATOR) ? 0 : $source['size'], $sources));
            $space = $this->spaceProblem($new);

            return $space !== '' ? $space : $this->insert($grant, $data, $rows);
        }, static fn (): string => 'busy');
        if (is_string($result)) {
            return $this->failure($result, $locale);
        }

        $this->repository->scan($result['id']);
        Hooks::doActionIsolated(self::RECEIVED_ACTION, static function (\Throwable $e): void {
            error_log('Upload-Seite: Folgeaktion gescheitert (' . $e::class . ')');
        }, $result['id'], ['reference' => $result['reference'], 'access_mode' => $grant->mode, 'files' => count($rows), 'bytes' => array_sum(array_column($rows, 'size'))]);

        return $this->received($result['reference'], $locale);
    }

    /**
     * @param array<string, mixed> $data
     * @param list<array<string, mixed>> $rows
     * @return array{id: int, reference: string}|string Fehlercode
     */
    private function insert(UploadGrant $grant, array $data, array $rows): array|string
    {
        $prefix = $this->db->getPrefix();
        $reference = $this->newReference();
        $folder = PrivateStorageService::getInstance()->path(UploadRepository::AREA . '/' . UploadRepository::folder($reference));
        @touch($folder . UploadRepository::PENDING_MARK);
        try {
            $id = Transaction::run($this->db, function () use ($grant, $data, $rows, $prefix, $reference, $folder): int {
                $now = date('Y-m-d H:i:s');
                if ($grant->invitationId > 0) {
                    // Die Sperre hält einen zweiten Abschluss derselben Einladung auf, bis dieser gezählt ist.
                    $invitation = $this->db->get_row("SELECT * FROM {$prefix}upload_invitations WHERE id = ? FOR UPDATE", [$grant->invitationId]);
                    if (!is_object($invitation) || UploadInvitationService::state((array) $invitation) !== 'active') {
                        return 0;
                    }
                    $this->db->execute("UPDATE {$prefix}upload_invitations SET used_submissions = used_submissions + 1, updated_at = ? WHERE id = ?", [$now, $grant->invitationId]);
                }
                $this->db->execute(
                    "INSERT INTO {$prefix}upload_submissions (reference, access_mode, invitation_id, user_id, sender_name, sender_email, message, consent_text_hash, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    [$reference, $grant->mode, $grant->invitationId ?: null, $grant->userId ?: null, $data['name'], $data['email'], $data['message'], $data['consent'], UploadRepository::NEW, $now, $now]
                );
                $id = (int) $this->db->getPdo()->lastInsertId();
                foreach ($rows as $row) {
                    $this->db->execute(
                        "INSERT INTO {$prefix}upload_files (submission_id, original_name, stored_name, extension, mime, size_bytes, sha256) VALUES (?, ?, ?, ?, ?, ?, ?)",
                        [$id, $row['name'], $row['stored'], $row['extension'], $row['mime'], $row['size'], $row['sha256']]
                    );
                }
                // Zuletzt: Nach einem Deadlock läuft die Transaktion noch einmal, die Dateien lassen sich aber nur einmal verschieben.
                foreach ($rows as $row) {
                    if (!$row['take']($folder . $row['stored'])) {
                        throw new \RuntimeException('Datei konnte nicht abgelegt werden.');
                    }
                    @chmod($folder . $row['stored'], 0600);
                }

                return $id;
            });
        } catch (\Throwable $e) {
            UploadRepository::removeFolder($reference);

            throw $e;
        }
        if ($id === 0) {
            UploadRepository::removeFolder($reference);

            return 'invitation';
        }
        @unlink($folder . UploadRepository::PENDING_MARK);

        return ['id' => $id, 'reference' => $reference];
    }

    private function newReference(): string
    {
        do {
            $reference = '';
            for ($i = 0; $i < 12; $i++) {
                $reference .= self::REFERENCE_ALPHABET[random_int(0, strlen(self::REFERENCE_ALPHABET) - 1)];
            }
        } while ((int) $this->db->get_var("SELECT COUNT(*) FROM {$this->db->getPrefix()}upload_submissions WHERE reference = ?", [$reference]) > 0);

        return $reference;
    }

    // ── Vorgänge in der Sitzung ────────────────────────────────────────────

    /** @return array<string, mixed>|null */
    private function draft(string $id): ?array
    {
        $draft = $id !== '' ? ($_SESSION[UploadAccess::SESSION_KEY]['drafts'][$id] ?? null) : null;

        return is_array($draft) ? $draft : null;
    }

    /** @param array<string, mixed> $draft */
    private function saveDraft(string $id, array $draft): void
    {
        $drafts = (array) ($_SESSION[UploadAccess::SESSION_KEY]['drafts'] ?? []);
        unset($drafts[$id]);
        $drafts[$id] = $draft;
        while (count($drafts) > self::MAX_DRAFTS) {
            $oldest = (string) array_key_first($drafts);
            foreach (array_keys((array) $drafts[$oldest]['files']) as $file) {
                $this->chunks->abort(0, (string) $file, (string) ($drafts[$oldest]['owner'] ?? ''));
            }
            unset($drafts[$oldest]);
        }
        $_SESSION[UploadAccess::SESSION_KEY]['drafts'] = $drafts;
    }

    /** @param array<string, mixed> $draft */
    private function discard(string $id, array $draft, string $owner): void
    {
        foreach (array_keys($draft['files']) as $file) {
            $this->chunks->abort(0, (string) $file, $owner);
        }
        unset($_SESSION[UploadAccess::SESSION_KEY]['drafts'][$id]);
    }

    /**
     * Noch vorhandene Dateien eines Vorgangs, zum Fortsetzen.
     *
     * @param array<string, mixed> $draft
     * @return list<array{id: string, name: string, size: int, offset: int, fingerprint: string}>
     */
    private function draftFiles(array $draft, UploadGrant $grant): array
    {
        $files = [];
        foreach ($draft['files'] as $id => $fingerprint) {
            $file = $this->chunks->inspect(0, (string) $id, $grant->owner);
            if ($file !== null) {
                $files[] = ['id' => (string) $id, 'name' => $file['name'], 'size' => $file['size'], 'offset' => $file['received'], 'fingerprint' => (string) $fingerprint];
            }
        }

        return $files;
    }

    // ── Antworten ──────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function success(array $data): array
    {
        return ['success' => true, 'status' => 200] + $data;
    }

    /** @return array<string, mixed> */
    private function received(string $reference, string $locale): array
    {
        return $this->success(['reference' => $reference, 'message' => UploadText::t('public_upload.received', $locale, ['{reference}' => $reference]), 'thanks' => $this->settings->text('thanks', $locale)]);
    }

    /**
     * @param array<string, string> $replace
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function failure(string $code, string $locale, array $replace = [], array $extra = []): array
    {
        return ['success' => false, 'status' => self::STATUS[$code] ?? 422, 'code' => $code, 'error' => UploadText::t('public_upload.error.' . $code, $locale, $replace)] + $extra;
    }

    /** @return array<string, mixed> */
    private function fileFailure(string $code, string $name, string $locale): array
    {
        $extension = UploadTypePolicy::extension($name);
        $allowed = implode(', ', $this->settings->allowedExtensions());
        $answer = $this->failure($code, $locale, ['{extensions}' => $allowed, '{file}' => $name], ['field' => 'files', 'file' => $name]);
        if ($code === 'blocked') {
            $reason = UploadTypePolicy::blockReason($extension) ?: 'server';
            $answer['error'] = UploadText::t('public_upload.blocked.' . $reason, $locale, ['{extension}' => $extension]) . ' ' . UploadText::t('public_upload.allowed', $locale, ['{extensions}' => $allowed]);
        }

        return $answer;
    }

    /** @return array<string, mixed> */
    private function limitFailure(string $code, UploadLimits $limits, string $name, string $locale): array
    {
        return $this->failure($code, $locale, [
            '{file}' => $name,
            '{files}' => (string) $limits->files,
            '{limit}' => UploadText::bytes($code === 'submission_too_large' ? $limits->submissionBytes : $limits->fileBytes, $locale),
        ], ['field' => 'files', 'file' => $name]);
    }

    /** Die Meldungen von ChunkedUploadService gibt es nur auf Deutsch. @return array<string, mixed> */
    private function chunkFailure(WP_Error $error, string $locale): array
    {
        $code = match ($error->get_error_code()) {
            'chunk_unknown' => 'unknown',
            'chunk_offset' => 'offset',
            'chunk_inbox_full' => 'inbox_full',
            'chunk_disk_full' => 'disk_full',
            'chunk_busy', 'chunk_too_many' => 'busy',
            'chunk_write' => 'write',
            default => 'chunk',
        };

        return $this->failure($code, $locale, [], array_intersect_key($error->get_error_data(), ['offset' => 0]));
    }

    /** @param array<string, mixed> $values */
    private static function string(array $values, string $key): string
    {
        return is_scalar($values[$key] ?? null) ? (string) $values[$key] : '';
    }
}
