<?php
declare(strict_types=1);

namespace CMS\Services\Content\Access;

use CMS\Auth;
use CMS\Database;
use CMS\Services\Content\Approval\ApprovalStages;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Wer handelt (4.6.1): Konto, Rolle und Rechteabfrage. Die Rolle eines fremden Kontos wird erst gelesen, wenn es Bereichsregeln gibt.
 */
final class RightsActor
{
    public const ROLE_ADMIN = 'admin';

    /** @param (\Closure(string): bool)|null $can */
    private function __construct(
        public readonly int $userId,
        private ?string $role,
        private readonly ?\Closure $can,
        public readonly bool $isSystem = false,
    ) {
    }

    /** Das angemeldete Konto; ohne Anmeldung eines ohne Rolle und Rechte. */
    public static function current(): self
    {
        $user = Auth::instance()->currentUser();

        return new self((int) ($user->id ?? 0), (string) ($user->role ?? ''), static fn (string $right): bool => Auth::instance()->hasCapability($right));
    }

    /**
     * Ein bestimmtes Konto. `$can` entscheidet über die Rechte, die Rolle für die Regeln kommt immer aus dem Konto.
     *
     * @param (\Closure(string): bool)|null $can ohne Angabe die Rechte der Rolle
     */
    public static function forUser(int $id, ?\Closure $can = null): self
    {
        return new self(max(0, $id), $id > 0 ? null : '', $can);
    }

    /**
     * Jemand mit dieser Rolle. Mit `$userId` zählen auch eigene Inhalte dieses Kontos; spart das Nachlesen, wenn die Rolle bekannt ist.
     *
     * @param (\Closure(string): bool)|null $can ohne Angabe die Rechte der Rolle
     */
    public static function forRole(string $role, int $userId = 0, ?\Closure $can = null): self
    {
        return new self(max(0, $userId), $role, $can);
    }

    /** Der Kern selbst (Cron, Migration). Darf alles; nur aus dem Kern aufrufen. */
    public static function system(): self
    {
        return new self(0, '', null, true);
    }

    public function role(): string
    {
        return $this->role ??= $this->loadRole();
    }

    public function isAdmin(): bool
    {
        return $this->role() === self::ROLE_ADMIN;
    }

    public function can(string $capability): bool
    {
        if ($this->isSystem) {
            return true;
        }

        return $capability !== '' && ($this->can !== null ? ($this->can)($capability) : ApprovalStages::roleCan($this->role(), $capability));
    }

    public function owns(int $authorId): bool
    {
        return $this->userId > 0 && $authorId === $this->userId;
    }

    private function loadRole(): string
    {
        $current = Auth::instance()->currentUser();
        if ($current !== null && (int) ($current->id ?? 0) === $this->userId) {
            return (string) ($current->role ?? '');
        }
        $db = Database::instance();

        return (string) $db->get_var("SELECT role FROM {$db->getPrefix()}users WHERE id = ?", [$this->userId]);
    }
}
