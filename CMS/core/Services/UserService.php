<?php
declare(strict_types=1);

namespace CMS\Services;

if (!defined('ABSPATH')) {
    exit;
}

use CMS\Database;
use CMS\Auth;
use CMS\Logger;
use CMS\Security;
use CMS\Services\Security\PasswordPolicyService;
use CMS\SubscriptionManager;
use CMS\WP_Error;

/**
 * User Service - Business Logic für Benutzerverwaltung
 * 
 * Alle Business-Logik für User-Operationen.
 * Wird von AJAX-Endpoints UND Admin-Views verwendet.
 * 
 * @package CMS\Services
 */
class UserService {
    /** Sortierbare Spalten von getUsers(). */
    private const LIST_ORDER_COLUMNS = ['id', 'username', 'email', 'role', 'status', 'created_at'];


    private const DEFAULT_ROLES = [
        'admin' => 'Administrator',
        'editor' => 'Redakteur',
        'author' => 'Autor',
        'member' => 'Mitglied',
        'moderator' => 'Moderator',
    ];

    private const DEFAULT_ROLE_CAPABILITIES = [
        'admin' => [
            'manage_users',
            'manage_settings',
            'manage_pages',
            'edit_all_posts',
            'delete_all_posts',
            'manage_media',
            'view_analytics',
        ],
        'editor' => [
            'manage_pages',
            'edit_all_posts',
            'delete_all_posts',
            'manage_media',
        ],
        'author' => [
            'edit_own_posts',
            'delete_own_posts',
            'upload_files',
        ],
        'member' => [
            'read',
            'edit_profile',
        ],
        'moderator' => [
            'read',
            'edit_profile',
            'community.view',
            'community.participate',
            'community.moderate',
        ],
    ];

    private const REGISTRATION_BLOCKED_CAPABILITIES = [
        'manage_users',
        'manage_settings',
        // 4.3.0: Alarme ändern und bestätigen (Schema v28).
        'manage_alerts',
        'manage_pages',
        'edit_all_posts',
        'delete_all_posts',
        'view_analytics',
        'comments.moderate',
        'comments.delete',
        // 4.5.1: Freigaben, Release-Pakete und Notfallfreigabe.
        'content.review',
        'content.releases',
        'content.approve_emergency',
        // 4.5.2: Eingang, Einladungen und Einstellungen der Upload-Seite.
        'uploads.inbox',
        'uploads.invite',
        'uploads.settings',
        // 4.5.4: Listenansichten teilen (`users.view_as` sperrt schon der Anfang `users.`).
        'lists.share',
        // 4.6.1: Beiträge und Seiten in der Verwaltung öffnen.
        'content.editors',
        // 4.6.1: Zugriffsregeln für Inhalte.
        'content_access.manage',
        // 4.2.0: Community-Moderation darf nie über die Registrierung vergeben werden (CommunityCapabilities::ELEVATED).
        'community.moderate',
        'community.ban',
        'community.manage',
        'community.view_private_data',
    ];

    private const REGISTRATION_BLOCKED_PREFIXES = [
        'users.',
        'settings.',
        'themes.',
        'plugins.',
    ];

    /**
     * Quellen des Hooks `user_role_changed` (HOOKS-REFERENCE.md). `ROLE_SOURCE_SSO` meldet `EntraSsoService` (Rollen-Mapping,
     * seit 4.3.4 ebenfalls über `announceRoleChange()`).
     */
    public const ROLE_SOURCE_ADMIN_UPDATE = 'admin_update';
    public const ROLE_SOURCE_ADMIN_BULK = 'admin_bulk';
    public const ROLE_SOURCE_ROLE_RENAMED = 'role_renamed';
    public const ROLE_SOURCE_ROLE_DELETED = 'role_deleted';
    public const ROLE_SOURCE_SSO = 'sso';
    
    private Database $db;
    private string $prefix;
    
    public function __construct() {
        $this->db = Database::instance();
        $this->prefix = $this->db->getPrefix();
    }
    
    /**
     * Singleton Instance
     */
    private static ?UserService $instance = null;
    
    public static function getInstance(): UserService {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    /**
     * Benutzer erstellen
     * 
     * @param array $data User-Daten [username, email, password, role, status]
     * @return int|WP_Error User-ID oder Fehler
     */
    public function createUser(array $data): int|WP_Error {
        // Validierung
        $validation = $this->validateUserData($data, 'create');
        if ($validation instanceof WP_Error) {
            return $validation;
        }
        
        // Prüfe ob Username bereits existiert
        $existing = $this->db->get_row(
            "SELECT id FROM {$this->prefix}users WHERE username = ?",
            [$data['username']]
        );
        
        if ($existing) {
            return new WP_Error('username_exists', 'Benutzername bereits vergeben', ['status' => 409]);
        }
        
        // Prüfe ob E-Mail bereits existiert
        $existing_email = $this->db->get_row(
            "SELECT id FROM {$this->prefix}users WHERE email = ?",
            [$data['email']]
        );
        
        if ($existing_email) {
            return new WP_Error('email_exists', 'E-Mail-Adresse bereits vergeben', ['status' => 409]);
        }
        
        // Sanitize & Hash
        $username = Security::sanitize($data['username'], 'username');
        $passwordHash = Security::hashPassword($data['password']);
        $clean_data = [
            'username' => $username,
            'email' => Security::sanitize($data['email'], 'email'),
            'password' => $passwordHash,
            // users.display_name ist NOT NULL ohne Default – ohne Wert scheitert das INSERT im SQL-Strict-Mode.
            'display_name' => $this->resolveDisplayName($data, $username),
            'role' => $this->normalizeRole($data['role'] ?? 'member'),
            'status' => $this->normalizeStatus($data['status'] ?? null)
        ];
        
        // Insert
        $result = $this->db->insert('users', $clean_data);
        
        if (!$result) {
            return new WP_Error('db_error', 'Datenbankfehler beim Erstellen', ['status' => 500]);
        }
        
        $user_id = $this->db->insert_id();
        PasswordPolicyService::getInstance()->recordChange((int) $user_id, $passwordHash, 'admin_create');
        
        // Meta-Daten speichern (Vorname, Nachname, etc.)
        if (!empty($data['first_name'])) {
            $this->updateUserMeta($user_id, 'first_name', Security::sanitize($data['first_name'], 'text'));
        }
        if (!empty($data['last_name'])) {
            $this->updateUserMeta($user_id, 'last_name', Security::sanitize($data['last_name'], 'text'));
        }

        if ($clean_data['role'] === 'member') {
            try {
                SubscriptionManager::instance()->assignConfiguredDefaultPlan($user_id);
            } catch (\Throwable $e) {
                Logger::instance()->withChannel('user.service')->warning(
                    'Standardpaket konnte nach dem Erstellen eines Mitglieds nicht automatisch zugewiesen werden.',
                    [
                        'user_id' => $user_id,
                        'role' => $clean_data['role'],
                        'exception' => $e::class,
                    ]
                );
            }
        }
        
        // Log-Eintrag
        $this->logAction('user_created', $user_id, [
            'username' => $clean_data['username'],
            'role' => $clean_data['role']
        ]);
        
        return $user_id;
    }
    
    /**
     * Benutzer aktualisieren
     * 
     * @param int $user_id User-ID
     * @param array $data Zu aktualisierende Daten
     * @return bool|WP_Error Success oder Fehler
     */
    public function updateUser(int $user_id, array $data): bool|WP_Error {
        // Prüfe ob User existiert
        $user = $this->getUserById($user_id);
        if (!$user) {
            return new WP_Error('user_not_found', 'Benutzer nicht gefunden', ['status' => 404]);
        }
        
        // Validierung (mit Konto-ID: Passwort-Historie)
        $validation = $this->validateUserData($data, 'update', (int) $user_id);
        if ($validation instanceof WP_Error) {
            return $validation;
        }
        
        $update_data = [];
        
        // Username (nur wenn geändert)
        if (isset($data['username']) && $data['username'] !== $user->username) {
            // Prüfe Eindeutigkeit
            $existing = $this->db->get_row(
                "SELECT id FROM {$this->prefix}users WHERE username = ? AND id != ?",
                [$data['username'], $user_id]
            );
            if ($existing) {
                return new WP_Error('username_exists', 'Benutzername bereits vergeben', ['status' => 409]);
            }
            $update_data['username'] = Security::sanitize($data['username'], 'username');
        }
        
        // E-Mail (nur wenn geändert). Folgeaudit OFFEN-22: Eine neue Adresse gilt erst nach Bestätigung
        // des Links an diese Adresse – außer sie wird ausdrücklich ohne Bestätigung übernommen.
        $pendingEmail = null;
        if (isset($data['email']) && $data['email'] !== $user->email) {
            $existing = $this->db->get_row(
                "SELECT id FROM {$this->prefix}users WHERE email = ? AND id != ?",
                [$data['email'], $user_id]
            );
            if ($existing) {
                return new WP_Error('email_exists', 'E-Mail bereits vergeben', ['status' => 409]);
            }
            $email = Security::sanitize($data['email'], 'email');
            if (strcasecmp($email, (string) $user->email) === 0) {
                $update_data['email'] = $email;
            } else {
                $pendingEmail = $email;
            }
        }
        
        // Passwort (nur wenn angegeben)
        if (!empty($data['password'])) {
            $update_data['password'] = Security::hashPassword($data['password']);
        }
        
        // Rolle
        if (isset($data['role'])) {
            $role = $this->normalizeRole($data['role']);
            if ($role !== '') {
                $update_data['role'] = $role;
            }
        }
        
        // Status
        if (isset($data['status'])) {
            if (is_string($data['status']) && array_key_exists($data['status'], $this->getAvailableStatuses())) {
                $update_data['status'] = $data['status'];
            }
        }
        
        // E-Mail-Änderung vor allen übrigen Feldern: Scheitert sie (z. B. Anfragelimit), bleibt das Konto unverändert.
        $emailLogData = [];
        if ($pendingEmail !== null) {
            $emailChange = EmailChangeService::getInstance();
            if (!empty($data['email_skip_confirmation'])) {
                $changed = $emailChange->changeWithoutConfirmation($user_id, $pendingEmail, EmailChangeService::INITIATOR_ADMIN);
                if ($changed !== true) {
                    return new WP_Error('email_change_failed', $changed, ['status' => 400]);
                }
                $emailLogData['email'] = $pendingEmail;
            } else {
                $requested = $emailChange->request($user_id, $pendingEmail, EmailChangeService::INITIATOR_ADMIN, true);
                if (!$requested['success']) {
                    return new WP_Error('email_change_failed', $requested['message'], ['status' => 400]);
                }
                $emailLogData['pending_email'] = $pendingEmail;
            }
        }

        // Update nur wenn Daten vorhanden
        if (!empty($update_data)) {
            $result = $this->db->update('users', $update_data, ['id' => $user_id]);
            if (!$result && $this->db->last_error) {
                return new WP_Error('db_error', 'Datenbankfehler beim Aktualisieren', ['status' => 500]);
            }
        }
        
        // Meta-Daten aktualisieren
        if (isset($data['first_name'])) {
            $this->updateUserMeta($user_id, 'first_name', Security::sanitize($data['first_name'], 'text'));
        }
        if (isset($data['last_name'])) {
            $this->updateUserMeta($user_id, 'last_name', Security::sanitize($data['last_name'], 'text'));
        }
        
        // Log
        if (isset($update_data['password'])) {
            PasswordPolicyService::getInstance()->recordChange((int) $user_id, (string) $update_data['password'], 'admin_update');
            // Eigene Sitzung behalten; andere Sitzungen des Kontos enden mit dem neuen Passwort.
            \CMS\Auth::instance()->refreshPasswordFingerprint($user_id);
        }
        $this->logAction('user_updated', $user_id, $update_data + $emailLogData);

        // 4.2.0: Rollenwechsel melden – erst nach dem erfolgreichen Schreiben; unveränderte Rolle → keine Meldung.
        if (isset($update_data['role'])) {
            self::announceRoleChange($user_id, (string) ($user->role ?? ''), (string) $update_data['role'], self::ROLE_SOURCE_ADMIN_UPDATE);
        }
        FeatureHooks\SaveHooks::fire('cms_after_profile_save', $user_id);

        return true;
    }

    /**
     * Meldet einen tatsächlich geänderten Konto-Rollenwechsel über den Hook `user_role_changed($userId, $from, $to, $source)`.
     *
     * Keine Meldung bei unveränderter Rolle (Groß-/Kleinschreibung zählt nicht) oder ungültiger Konto-ID. Die Rolle ist
     * zu diesem Zeitpunkt bereits geschrieben: Jeder Verbraucher läuft einzeln abgesichert (`Hooks::doActionIsolated()`,
     * seit 4.3.4). Wirft einer, wird das auf `user.service` protokolliert, spätere Verbraucher laufen trotzdem, und die
     * Änderung gilt weiter als gelungen (kein falscher Fehler in der Oberfläche, keine abgebrochene SSO-Anmeldung). Die
     * Methode wirft nie, auch dann nicht, wenn der Logger selbst wirft.
     *
     * @param string $source eine der Konstanten `ROLE_SOURCE_*`
     * @return bool true, wenn der Hook ausgelöst wurde
     */
    public static function announceRoleChange(int $userId, string $fromRole, string $toRole, string $source): bool {
        if ($userId <= 0 || $toRole === '' || strcasecmp($fromRole, $toRole) === 0) {
            return false;
        }

        // 4.3.4 (42X-09): jeder Verbraucher einzeln abgesichert; ein früher werfender hält spätere nicht auf.
        \CMS\Hooks::doActionIsolated('user_role_changed', static function (\Throwable $e) use ($userId, $source): void {
            Logger::instance()->withChannel('user.service')->warning('Ein Verbraucher von user_role_changed ist fehlgeschlagen.', [
                'user_id' => $userId,
                'source' => $source,
                'exception' => $e,
            ]);
        }, $userId, $fromRole, $toRole, $source);

        return true;
    }
    
    /**
     * Benutzer löschen
     * 
     * Audit 4.3.6 (PRIV-02): Das endgültige Löschen löst vor dem Entfernen des Kontos `dsgvo_delete_data` aus (Formulare,
     * Newsletter, Feeds, Community, Rechnungs-Sperrvermerk, Datenschutz-Exportdateien), wie ein ausgeführter Löschantrag.
     * Die Adresse geht nur mit, wenn sie bestätigt ist (EmailVerificationService::matchableEmail). Der Löschantrag selbst
     * hat den Hook schon ausgelöst und übergibt `$fireErasureHooks = false`.
     *
     * @param int $user_id User-ID
     * @param bool $hard_delete Permanent löschen oder nur deaktivieren
     * @param bool $fireErasureHooks Beim endgültigen Löschen `dsgvo_delete_data` auslösen (Standard)
     * @return bool|WP_Error Success oder Fehler
     */
    public function deleteUser(int $user_id, bool $hard_delete = false, bool $fireErasureHooks = true): bool|WP_Error {
        $user = $this->getUserById($user_id);
        if (!$user) {
            return new WP_Error('user_not_found', 'Benutzer nicht gefunden', ['status' => 404]);
        }
        
        // Verhindere Löschen des eigenen Accounts
        if ($user_id === (int)($_SESSION['user_id'] ?? 0)) {
            return new WP_Error('cannot_delete_self', 'Sie können Ihren eigenen Account nicht löschen', ['status' => 403]);
        }
        
        if ($hard_delete) {
            // 4.4.6: zuerst die Abos bei Stripe/Mollie beenden, danach fehlen Konto und Abo-ID; ein Löschantrag hat das
            // schon getan. Scheitert es, wird trotzdem gelöscht und ein Alarm nennt das Abo.
            Payments\PaymentService::getInstance()->endRecurringForUser($user_id);
            if ($fireErasureHooks) {
                $matchEmail = '';
                try {
                    $matchEmail = EmailVerificationService::getInstance()->matchableEmail($user_id);
                } catch (\Throwable) {
                    // Ohne bestätigte Adresse ordnen die Bereiche nur über die Konto-ID zu.
                }
                \CMS\Hooks::doAction('dsgvo_delete_data', $user_id, $matchEmail);
            }

            // Permanent löschen
            $result = $this->db->delete('users', ['id' => $user_id]);
            if (!$result) {
                return new WP_Error('db_error', 'Fehler beim Löschen', ['status' => 500]);
            }

            try {
                // 4.4.4: Anträge bleiben ohne Angaben zur Person als Nachweis; vorher verschwand der ausgeführte Löschantrag.
                \CMS\Services\Retention\PrivacyRequestRetention::anonymizeForUser($user_id);
            } catch (\Throwable) {
                // Altinstallationen können die Tabelle noch nicht haben.
            }
            
            // Meta-Daten, Favoriten und Benachrichtigungen werden durch CASCADE gelöscht; alles Übrige mit Personenbezug
            // und ohne Fremdschlüssel (Passkeys, SSO-Verknüpfungen, Passwort-Verlauf, Abos, Sitzungsregister …) hier.
            try {
                // Audit 4.3.6 (PRIV-05): auch die kontobezogenen Schlüssel der Anmeldeversuche (uid:, user:, login: …).
                UserDataEraser::erase(
                    $this->db->getPdo(),
                    $this->prefix,
                    $user_id,
                    UserDataEraser::accountIdentifiers($user_id, (string) ($user->email ?? ''), (string) ($user->username ?? '')),
                    fn (array $release): int => Content\CollaborationData::notifyUnscheduled($this->db, $release)
                );
                UserDataEraser::anonymizeComments($this->db->getPdo(), $this->prefix, $user_id);
            } catch (\Throwable) {
                // Die Konto-Löschung selbst ist erfolgt; Reste bereinigt der nächste Aufruf bzw. die Datenaufbewahrung.
            }
            // 4.6.2: Die genutzte Testphase verliert ihr Konto; der Prüfwert des Postfachs bleibt bis zum Ende der Löschfrist.
            try {
                Retention\PersonKeyRetention::releaseUser($user_id);
            } catch (\Throwable) {
                // Der Tageslauf holt es nach.
            }
            // 4.4.6: Wartende Forenbenachrichtigungen an das gelöschte Konto (Newsletter und Feeds verwerfen ihre Mails selbst).
            // 4.5.1: ebenso Mails mit dem Text interner Notizen. 4.6.2: Erinnerung an das Ende der Testphase, neu freie Inhalte.
            try {
                if ((string) ($user->email ?? '') !== '') {
                    MailQueueService::getInstance()->discardPending(['community', 'content_notes', Access\TrialService::MAIL_SOURCE, Access\MemberDigest::MAIL_SOURCE], (string) $user->email);
                }
            } catch (\Throwable) {
                // Ohne Warteschlange gibt es nichts zu verwerfen.
            }
            // Audit 4.3.6 (PRIV-05, F8-11): Upload-Ordner des Mitglieds samt Medienzeilen; zuerst über die Mediathek
            // (Bildfassungen, Metadaten), den Rest räumt der Eraser selbst.
            try {
                $uploads = UserDataEraser::eraseMemberUploads(
                    $this->db->getPdo(),
                    $this->prefix,
                    $user_id,
                    defined('UPLOAD_PATH') ? (string) UPLOAD_PATH : '',
                    static fn (string $relative): bool => MediaService::getInstance()->deleteItem($relative) === true
                );
                if ($uploads['folders'] > 0 || $uploads['media'] > 0) {
                    $this->logAction('user_uploads_deleted', $user_id, $uploads);
                }
            } catch (\Throwable $e) {
                \CMS\Logger::instance()->withChannel('privacy')->warning('Uploads des gelöschten Kontos konnten nicht vollständig entfernt werden.', [
                    'user_id' => $user_id,
                    'exception' => $e::class,
                ]);
            }
            $this->logAction('user_deleted', $user_id, ['hard_delete' => true]);
            // 4.1.0: z. B. Rechnungen erhalten einen Sperrvermerk statt gelöscht zu werden (Aufbewahrungspflicht).
            \CMS\Hooks::doAction('cms_user_deleted', $user_id);
        } else {
            // Soft-Delete (auf inaktiv setzen)
            $result = $this->db->update('users', ['status' => 'inactive'], ['id' => $user_id]);
            if (!$result) {
                return new WP_Error('db_error', 'Fehler beim Deaktivieren', ['status' => 500]);
            }
            
            $this->logAction('user_deactivated', $user_id);
            FeatureHooks\SaveHooks::fire('cms_after_profile_save', $user_id);
        }
        
        return true;
    }
    
    /**
     * Benutzer abrufen
     * 
     * @param int $user_id User-ID
     * @return object|null User-Objekt oder null
     */
    public function getUserById(int $user_id): ?object {
        $user = $this->db->get_row(
            "SELECT id, username, email, display_name, role, status, created_at, updated_at, last_login FROM {$this->prefix}users WHERE id = ?",
            [$user_id]
        );
        
        if ($user) {
            // Meta-Daten hinzufügen
            $user->meta = $this->getUserMeta($user_id);
        }
        
        return $user;
    }
    
    /**
     * Audit 4.3.6 (CORE-13): LIMIT/OFFSET ohne Gleitkomma-Überlauf. Ein Offset aus einer riesigen Seitenzahl kommt als float
     * an; `(int)` darauf warnt unter PHP 8.5 („not representable as an int“). Werte außerhalb des Bereichs werden begrenzt.
     * Das LIMIT hat bewusst keine kleine Obergrenze: getAllUsers() fragt bis zu 9.999 Benutzer ab (öffentliche API für Plugins).
     */
    private static function listBound(mixed $value, int $min, int $max, int $default): int
    {
        if (is_int($value)) {
            return max($min, min($max, $value));
        }
        if (is_float($value) || (is_string($value) && is_numeric($value))) {
            $float = (float) $value;
            if (is_nan($float)) {
                return $default;
            }
            if ($float >= (float) $max) {
                return $max;
            }

            return $float <= (float) $min ? $min : (int) $float;
        }

        return $default;
    }

    /**
     * Benutzer-Liste abrufen mit Filtern
     * 
     * @param array $args Filter-Argumente [role, status, search, limit, offset, orderby, order]; `sort` (Schlüssel aus ListRegistry, 4.5.4)
     *        geht vor `orderby` und `order`
     * @return array ['users' => array, 'total' => int]
     */
    public function getUsers(array $args = []): array {
        $defaults = [
            'role' => '',
            'status' => '',
            'search' => '',
            'limit' => 20,
            'offset' => 0,
            'orderby' => 'created_at',
            'order' => 'DESC'
        ];
        
        $args = array_merge($defaults, $args);
        
        // WHERE-Bedingungen aufbauen
        $where = [];
        $params = [];
        
        if (!empty($args['role'])) {
            $where[] = "role = ?";
            $params[] = $args['role'];
        }
        
        if (!empty($args['status'])) {
            $where[] = "status = ?";
            $params[] = $args['status'];
        }
        
        if (!empty($args['search'])) {
            $where[] = "(username LIKE ? OR email LIKE ?)";
            $search_term = '%' . \cms_escape_like((string) $args['search']) . '%';
            $params[] = $search_term;
            $params[] = $search_term;
        }
        
        $where_sql = !empty($where) ? "WHERE " . implode(" AND ", $where) : "";
        
        // Total Count
        $total = $this->db->get_var(
            "SELECT COUNT(*) FROM {$this->prefix}users {$where_sql}",
            $params
        );
        
        // Allowed orderby columns
        $orderby = in_array($args['orderby'], self::LIST_ORDER_COLUMNS) ? $args['orderby'] : 'created_at';
        $order = strtoupper($args['order']) === 'ASC' ? 'ASC' : 'DESC';
        // Die Nummer hält Seiten bei gleichen Werten stabil (4.5.0).
        $order_sql = "u.{$orderby} {$order}" . ($orderby === 'id' ? '' : ", u.id {$order}");
        if (is_string($args['sort'] ?? null)) {
            $order_sql = AdminLists\ListRegistry::orderSql('users', $args['sort']);
        }
        
        // Users abrufen
        $users = $this->db->get_results(
            "SELECT u.*, (
                    SELECT COUNT(*)
                    FROM {$this->prefix}user_group_members ugm
                    WHERE ugm.user_id = u.id
                ) AS group_count
             FROM {$this->prefix}users u
             {$where_sql}
             ORDER BY {$order_sql} LIMIT ? OFFSET ?",
            array_merge($params, [self::listBound($args['limit'], 0, PHP_INT_MAX, 20), self::listBound($args['offset'], 0, PHP_INT_MAX, 0)])
        );
        
        // Audit 4.2.0 (AP-12.1): Meta-Daten der ganzen Seite in einer Abfrage statt je Benutzer (vorher 25 Abfragen je Listenseite).
        $metaByUser = $this->getUserMetaForUsers(array_map(static fn (object $user): int => (int) $user->id, $users));
        foreach ($users as $user) {
            $user->meta = $metaByUser[(int) $user->id] ?? [];
        }
        
        return [
            'users' => $users,
            'total' => (int)$total
        ];
    }
    
    /**
     * Bulk-Aktionen ausführen
     * 
     * @param string $action Aktion (activate, deactivate, delete, change_role)
     * @param array $user_ids User-IDs
     * @param array $data Zusätzliche Daten (z.B. neue Rolle)
     * @return array ['success' => int, 'failed' => int, 'errors' => array]
     */
    public function bulkAction(string $action, array $user_ids, array $data = []): array {
        $results = [
            'success' => 0,
            'failed' => 0,
            'errors' => []
        ];
        
        foreach ($user_ids as $user_id) {
            $user_id = (int)$user_id;
            
            // Verhindere Aktion auf eigenem Account
            if ($user_id === (int)($_SESSION['user_id'] ?? 0)) {
                $results['failed']++;
                $results['errors'][] = "User ID {$user_id}: Aktion auf eigenem Account nicht erlaubt";
                continue;
            }
            
            $result = match($action) {
                'activate' => $this->db->update('users', ['status' => 'active'], ['id' => $user_id]),
                'deactivate' => $this->db->update('users', ['status' => 'inactive'], ['id' => $user_id]),
                'delete' => $this->deleteUser($user_id, false),
                'hard_delete' => $this->deleteUser($user_id, true),
                'change_role' => !empty($data['role'])
                    ? $this->changeRole($user_id, (string)$data['role'], self::ROLE_SOURCE_ADMIN_BULK)
                    : false,
                default => false
            };
            
            if ($result && !($result instanceof WP_Error)) {
                $results['success']++;
            } else {
                $results['failed']++;
                $error_msg = $result instanceof WP_Error ? $result->get_error_message() : 'Unbekannter Fehler';
                $results['errors'][] = "User ID {$user_id}: {$error_msg}";
            }
        }
        
        // Log
        $this->logAction('bulk_action', 0, [
            'action' => $action,
            'total' => count($user_ids),
            'success' => $results['success'],
            'failed' => $results['failed'],
            'ids' => array_slice(array_map('intval', $user_ids), 0, 200),
        ]);
        
        return $results;
    }
    
    /**
     * Rolle eines Kontos setzen (Sammelaktion `change_role`) und den Wechsel melden.
     *
     * @return bool false bei leerer Rolle, unbekanntem Konto oder Schreibfehler (dann keine Meldung)
     */
    private function changeRole(int $userId, string $role, string $source): bool {
        $role = $this->normalizeRole($role);
        if ($role === '') {
            return false;
        }

        $from = $this->db->get_var("SELECT role FROM {$this->prefix}users WHERE id = ?", [$userId]);
        if ($from === null || !$this->db->update('users', ['role' => $role], ['id' => $userId])) {
            return false;
        }

        self::announceRoleChange($userId, (string) $from, $role, $source);

        return true;
    }

    /**
     * User-Statistiken abrufen
     * 
     * @return array Statistiken
     */
    public function getStatistics(): array {
        return [
            'total_users' => (int)$this->db->get_var("SELECT COUNT(*) FROM {$this->prefix}users"),
            'active_users' => (int)$this->db->get_var("SELECT COUNT(*) FROM {$this->prefix}users WHERE status = 'active'"),
            'inactive_users' => (int)$this->db->get_var("SELECT COUNT(*) FROM {$this->prefix}users WHERE status = 'inactive'"),
            'banned_users' => (int)$this->db->get_var("SELECT COUNT(*) FROM {$this->prefix}users WHERE status = 'banned'"),
            'unverified_users' => (int)$this->db->get_var("SELECT COUNT(*) FROM {$this->prefix}users WHERE status = 'unverified'"),
            'admins' => (int)$this->db->get_var("SELECT COUNT(*) FROM {$this->prefix}users WHERE role = 'admin'"),
            'editors' => (int)$this->db->get_var("SELECT COUNT(*) FROM {$this->prefix}users WHERE role = 'editor'"),
            'authors' => (int)$this->db->get_var("SELECT COUNT(*) FROM {$this->prefix}users WHERE role = 'author'"),
            'members' => (int)$this->db->get_var("SELECT COUNT(*) FROM {$this->prefix}users WHERE role = 'member'"),
            'new_last_30_days' => (int)$this->db->get_var(
                "SELECT COUNT(*) FROM {$this->prefix}users WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)"
            )
        ];
    }
    
    /**
     * User-Daten validieren
     * 
     * @param array $data Zu validierende Daten
     * @param string $context 'create' oder 'update'
     * @return bool|WP_Error true bei Erfolg, WP_Error bei Fehler
     */
    private function validateUserData(array $data, string $context = 'create', ?int $userId = null): bool|WP_Error {
        if ($context === 'create') {
            // Username erforderlich
            if (empty($data['username'])) {
                return new WP_Error('missing_username', 'Benutzername ist erforderlich', ['status' => 400]);
            }

            $usernameValidation = $this->validateUsername((string)$data['username']);
            if ($usernameValidation instanceof WP_Error) {
                return $usernameValidation;
            }
            
            // E-Mail erforderlich
            if (empty($data['email'])) {
                return new WP_Error('missing_email', 'E-Mail ist erforderlich', ['status' => 400]);
            }
            
            if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
                return new WP_Error('invalid_email', 'Ungültige E-Mail-Adresse', ['status' => 400]);
            }

            if (strlen((string) $data['email']) > EmailChangeService::EMAIL_MAX_LENGTH) {
                return new WP_Error('invalid_email', 'Die E-Mail-Adresse darf höchstens ' . EmailChangeService::EMAIL_MAX_LENGTH . ' Zeichen lang sein', ['status' => 400]);
            }
            
            // Passwort erforderlich
            if (empty($data['password'])) {
                return new WP_Error('missing_password', 'Passwort ist erforderlich', ['status' => 400]);
            }

            $passwordValidation = $this->validatePassword((string)$data['password']);
            if ($passwordValidation instanceof WP_Error) {
                return $passwordValidation;
            }
        }
        
        // Update-spezifische Validierung
        if ($context === 'update') {
            if (array_key_exists('username', $data) && trim((string)$data['username']) === '') {
                return new WP_Error('missing_username', 'Benutzername ist erforderlich', ['status' => 400]);
            }

            if (isset($data['username'])) {
                $usernameValidation = $this->validateUsername((string)$data['username']);
                if ($usernameValidation instanceof WP_Error) {
                    return $usernameValidation;
                }
            }

            if (isset($data['email']) && !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
                return new WP_Error('invalid_email', 'Ungültige E-Mail-Adresse', ['status' => 400]);
            }

            if (isset($data['email']) && strlen((string) $data['email']) > EmailChangeService::EMAIL_MAX_LENGTH) {
                return new WP_Error('invalid_email', 'Die E-Mail-Adresse darf höchstens ' . EmailChangeService::EMAIL_MAX_LENGTH . ' Zeichen lang sein', ['status' => 400]);
            }

            // SEC-410-16: kein trim() – ein Passwort nur aus Leerzeichen würde sonst ungeprüft gesetzt (updateUser
            // setzt jedes nicht leere Passwort).
            if (isset($data['password']) && (string)$data['password'] !== '') {
                $passwordValidation = $this->validatePassword((string)$data['password'], $userId);
                if ($passwordValidation instanceof WP_Error) {
                    return $passwordValidation;
                }
            }
        }
        
        return true;
    }

    private function validateUsername(string $username): bool|WP_Error {
        $length = function_exists('mb_strlen') ? mb_strlen($username) : strlen($username);

        if ($length < 3 || $length > 50) {
            return new WP_Error('invalid_username', 'Benutzername muss 3-50 Zeichen lang sein', ['status' => 400]);
        }

        if (!preg_match('/^[a-zA-Z0-9_]+$/', $username)) {
            return new WP_Error('invalid_username', 'Benutzername darf nur Buchstaben, Zahlen und Unterstrich enthalten', ['status' => 400]);
        }

        return true;
    }

    private function validatePassword(string $password, ?int $userId = null): bool|WP_Error {
        $policyResult = Auth::validatePasswordPolicy($password, $userId);
        if ($policyResult !== true) {
            return new WP_Error('weak_password', $policyResult, ['status' => 400]);
        }

        return true;
    }
    
    /**
     * User-Meta abrufen
     * 
     * @param int $user_id User-ID
     * @param string|null $key Meta-Key (null = alle)
     * @return mixed
     */
    private function getUserMeta(int $user_id, ?string $key = null): mixed {
        if ($key) {
            return $this->db->get_var(
                "SELECT meta_value FROM {$this->prefix}user_meta WHERE user_id = ? AND meta_key = ?",
                [$user_id, $key]
            );
        }
        
        $meta_rows = $this->db->get_results(
            "SELECT meta_key, meta_value FROM {$this->prefix}user_meta WHERE user_id = ?",
            [$user_id]
        );
        
        $meta = [];
        foreach ($meta_rows as $row) {
            $meta[$row->meta_key] = $row->meta_value;
        }
        
        return $meta;
    }
    
    /**
     * Alle Meta-Daten mehrerer Benutzer in einer Abfrage.
     *
     * @param list<int> $userIds
     * @return array<int, array<string, mixed>> Benutzer-ID => [meta_key => meta_value]
     */
    private function getUserMetaForUsers(array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter($userIds, static fn (int $id): bool => $id > 0)));
        if ($userIds === []) {
            return [];
        }

        $rows = $this->db->get_results(
            "SELECT user_id, meta_key, meta_value FROM {$this->prefix}user_meta WHERE user_id IN ("
                . implode(',', array_fill(0, count($userIds), '?')) . ')',
            $userIds
        ) ?: [];

        $meta = [];
        foreach ($rows as $row) {
            $meta[(int) $row->user_id][(string) $row->meta_key] = $row->meta_value;
        }

        return $meta;
    }

    /**
     * User-Meta aktualisieren
     * 
     * @param int $user_id User-ID
     * @param string $key Meta-Key
     * @param mixed $value Meta-Value
     * @return bool
     */
    private function updateUserMeta(int $user_id, string $key, mixed $value): bool {
        // Prüfe ob bereits existiert
        $existing = $this->db->get_var(
            "SELECT meta_value FROM {$this->prefix}user_meta WHERE user_id = ? AND meta_key = ?",
            [$user_id, $key]
        );
        
        if ($existing !== null) {
            // Update
            $result = $this->db->update(
                'user_meta',
                ['meta_value' => $value],
                ['user_id' => $user_id, 'meta_key' => $key]
            );

            return $result !== false;
        }

        // Insert
        $result = $this->db->insert('user_meta', [
            'user_id' => $user_id,
            'meta_key' => $key,
            'meta_value' => $value
        ]);

        return $result !== false;
    }
    
    /**
     * Aktion loggen
     * 
     * @param string $action Aktionsname
     * @param int $user_id Betroffene User-ID
     * @param array $details Zusätzliche Details
     * @return bool
     */
    private function logAction(string $action, int $user_id, array $details = []): bool {
        try {
            $actorId = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : 0;
            $normalizedDetails = is_array($details) ? $details : [];
            // Passwort-Hashes und Geheimnisse gehören nicht ins Aktivitätsprotokoll.
            foreach (['password', 'pass', 'user_pass', 'password_hash', 'mfa_secret', 'token'] as $sensitiveKey) {
                if (array_key_exists($sensitiveKey, $normalizedDetails)) {
                    $normalizedDetails[$sensitiveKey] = '[geändert]';
                }
            }
            $description = 'Benutzeraktion: ' . $action;

            if (isset($normalizedDetails['username']) && is_scalar($normalizedDetails['username'])) {
                $description .= ' · ' . (string) $normalizedDetails['username'];
            } elseif ($user_id > 0) {
                $description .= ' · Benutzer-ID ' . $user_id;
            }

            $result = $this->db->insert('activity_log', [
                'user_id' => $actorId > 0 ? $actorId : null,
                'action' => $action,
                'entity_type' => 'user',
                'entity_id' => $user_id > 0 ? $user_id : null,
                'description' => $description,
                'ip_address' => Security::getClientIp(),
                'user_agent' => (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
                'metadata' => !empty($normalizedDetails)
                    ? json_encode($normalizedDetails, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                    : null,
            ]);

            return $result !== false;
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('user.service')->warning('Aktivitätslog für Benutzeraktion konnte nicht gespeichert werden.', [
                'action' => $action,
                'user_id' => $user_id,
                'exception' => $e,
            ]);

            return false;
        }
    }
    
    /**
     * Alle Benutzer abrufen (ohne Paginierung)
     * 
     * @return array Array mit User-Objekten
     */
    public function getAllUsers(): array {
        $result = $this->getUsers(['limit' => 9999]);
        $users = $result['users'] ?? [];
        
        // Convert stdClass objects to arrays recursively
        return json_decode(json_encode($users), true);
    }
    
    /**
     * Verfügbare Benutzer-Rollen
     * 
     * @return array [slug => label]
     */
    public function getAvailableRoles(): array {
        $roles = self::DEFAULT_ROLES;

        try {
            $dbRoles = $this->db->get_results("SELECT DISTINCT role FROM {$this->prefix}role_permissions ORDER BY role ASC") ?: [];
            foreach ($dbRoles as $row) {
                $role = (string)($row->role ?? '');
                if ($role !== '' && !isset($roles[$role])) {
                    $roles[$role] = $this->humanizeRole($role);
                }
            }
        } catch (\Throwable $e) {
        }

        try {
            $userRoles = $this->db->get_results("SELECT DISTINCT role FROM {$this->prefix}users ORDER BY role ASC") ?: [];
            foreach ($userRoles as $row) {
                $role = (string)($row->role ?? '');
                if ($role !== '' && !isset($roles[$role])) {
                    $roles[$role] = $this->humanizeRole($role);
                }
            }
        } catch (\Throwable $e) {
        }

        return $roles;
    }

    /**
     * Öffentlich zuweisbare Registrierungsrollen.
     *
     * Verhindert, dass Registrierungen direkt mit administrativen Rechten starten.
     *
     * @return array<string, string>
     */
    public function getRegistrationRoleOptions(): array {
        $availableRoles = $this->getAvailableRoles();
        $roles = [];

        foreach ($availableRoles as $role => $label) {
            if ($this->isRegistrationRoleAllowed($role)) {
                $roles[$role] = $label;
            }
        }

        if ($roles === []) {
            $roles['member'] = $availableRoles['member'] ?? 'Mitglied';
        }

        return $roles;
    }

    public function resolveRegistrationRole(?string $role): string {
        $role = strtolower(trim((string)$role));
        if ($role === '') {
            return 'member';
        }

        $roles = $this->getRegistrationRoleOptions();

        return array_key_exists($role, $roles) ? $role : 'member';
    }
    
    /**
     * Role-Beschreibungen
     * 
     * @return array [slug => description]
     */
    public function getRoleDescriptions(): array {
        $descriptions = [];

        foreach ($this->getAvailableRoles() as $role => $label) {
            $descriptions[$role] = [
                'name' => $label,
                'icon' => match ($role) {
                    'admin' => '👑',
                    'editor' => '✏️',
                    'author' => '📝',
                    'member' => '👤',
                    'moderator' => '🛡️',
                    default => '🧩',
                },
                'description' => match ($role) {
                    'admin' => 'Voller Zugriff auf alle Funktionen und Einstellungen',
                    'editor' => 'Kann alle Inhalte erstellen, bearbeiten und veröffentlichen',
                    'author' => 'Kann eigene Beiträge erstellen und veröffentlichen',
                    'member' => 'Kann sich einloggen und eigenes Profil bearbeiten',
                    'moderator' => 'Moderiert die Community (Meldungen, Verwarnungen, befristete Sperren), ohne Zugang zu /admin',
                    default => 'Individuelle Rolle mit frei konfigurierbaren Berechtigungen',
                },
                'capabilities' => $this->getRoleCapabilities($role),
            ];
        }

        return $descriptions;
    }
    
    /**
     * Rolle-Capabilities abrufen
     * 
     * @param string $role Rolle
     * @return array Capabilities
     */
    public function getRoleCapabilities(string $role): array {
        if (function_exists('cms_load_role_capabilities')) {
            $capabilityMap = cms_load_role_capabilities($role);
            if ($capabilityMap !== []) {
                $capabilities = array_keys(array_filter(
                    $capabilityMap,
                    static fn ($granted): bool => !empty($granted)
                ));

                sort($capabilities, SORT_NATURAL | SORT_FLAG_CASE);

                return array_values($capabilities);
            }
        }

        try {
            $rows = $this->db->get_results(
                "SELECT capability FROM {$this->prefix}role_permissions WHERE role = ? AND granted = 1 ORDER BY capability ASC",
                [$role]
            );

            if (!empty($rows)) {
                return array_values(array_map(static fn ($row): string => (string)$row->capability, $rows));
            }
        } catch (\Throwable $e) {
        }

        return self::DEFAULT_ROLE_CAPABILITIES[$role] ?? [];
    }
    
    /**
     * Verfügbare User-Status
     * 
     * @return array [slug => label]
     */
    public function getAvailableStatuses(): array {
        return [
            'active' => 'Aktiv',
            'inactive' => 'Inaktiv',
            'banned' => 'Gesperrt',
            EmailVerificationService::STATUS_UNVERIFIED => 'E-Mail unbestätigt',
        ];
    }

    private function normalizeStatus(mixed $status): string {
        return is_string($status) && array_key_exists($status, $this->getAvailableStatuses()) ? $status : 'active';
    }

    /**
     * Anzeigename für neue Konten: explizit übergeben → Vor- und Nachname → Benutzername (max. 100 Zeichen).
     */
    private function resolveDisplayName(array $data, string $username): string {
        $text = static function (mixed $value): string {
            if (!is_scalar($value)) {
                return '';
            }

            return trim(preg_replace('/[\x00-\x1F\x7F]+/u', '', \CMS\PlainText::stripTags((string) $value)) ?? '');
        };

        $candidates = [
            $text($data['display_name'] ?? ''),
            trim($text($data['first_name'] ?? '') . ' ' . $text($data['last_name'] ?? '')),
            $username,
        ];

        foreach ($candidates as $candidate) {
            if ($candidate !== '') {
                return function_exists('mb_substr') ? mb_substr($candidate, 0, 100, 'UTF-8') : substr($candidate, 0, 100);
            }
        }

        return 'Benutzer';
    }

    private function normalizeRole(string $role): string {
        $role = strtolower(trim($role));
        if ($role === '') {
            return '';
        }

        return array_key_exists($role, $this->getAvailableRoles()) ? $role : 'member';
    }

    private function humanizeRole(string $role): string {
        return ucwords(str_replace(['_', '-'], ' ', strtolower($role)));
    }

    private function isRegistrationRoleAllowed(string $role): bool {
        $role = strtolower(trim($role));
        // 4.2.0: „moderator“ ist wie „admin“ eine Funktionsrolle und nie über die Registrierung zuweisbar, auch wenn ihr
        // einzelne Capabilities entzogen wurden.
        if ($role === '' || $role === 'admin' || $role === 'moderator') {
            return false;
        }

        foreach ($this->getRoleCapabilities($role) as $capability) {
            $capability = strtolower(trim((string)$capability));
            if ($capability === '') {
                continue;
            }

            if (in_array($capability, self::REGISTRATION_BLOCKED_CAPABILITIES, true)) {
                return false;
            }

            foreach (self::REGISTRATION_BLOCKED_PREFIXES as $prefix) {
                if (str_starts_with($capability, $prefix)) {
                    return false;
                }
            }
        }

        return true;
    }
}
