<?php
declare(strict_types=1);

namespace CMS\Cli;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Audit 4.3 F7-3 (4.3.3): fängt Ausgaben ab, die am Ausgaberahmen vorbei entstehen (`echo`, `print`, angezeigte
 * PHP-Warnungen, `php://output`), etwa aus Plugins beim Laden des CMS oder in einem Plugin-Befehl.
 *
 * Ein eigener Ausgabepuffer, dessen Handler immer '' liefert: Was ihn erreicht, zählt er und behält einen Auszug
 * ({@see MAX_BYTES}); auf STDOUT gelangt nichts, auch nicht über `ob_flush()`/`ob_end_flush()` eines Plugins.
 * {@see Output}, Rückfragen und Passworteingabe schreiben mit `fwrite()` und sind nicht betroffen.
 *
 * Grenzen: Schließt ein Plugin den Puffer (`ob_end_*`), kann Ausgabe bis zur nächsten Prüfstelle ({@see ensure()})
 * durchkommen; der Bericht nennt das. `fwrite(STDOUT)` und `php://stdout` gehen am Puffer vorbei. Endet der Prozess mit
 * `exit`, meldet eine Shutdown-Funktion den Auszug. Der Puffer ist absichtlich entfernbar: Schleifen wie
 * `while (ob_get_level() > 0) ob_end_clean();` liefen sonst endlos.
 */
final class OutputCapture
{
    /** Länge des aufbewahrten Auszugs in Bytes. */
    public const MAX_BYTES = 2048;
    /** Puffergröße, ab der der Handler die Ausgabe übernimmt (hält den Speicher klein). */
    public const CHUNK = 8192;

    /** Pufferebene vor dem ersten Start; tiefer wird nie geschlossen. */
    private int $base = 0;
    /** Ebene des eigenen Puffers. */
    private int $level = 0;
    /** Eigener Puffer offen. */
    private bool $open = false;
    /** Zwischen {@see start()} und {@see stop()}. */
    private bool $active = false;
    private bool $stopping = false;
    private string $excerpt = '';
    private int $bytes = 0;
    private int $closedByOthers = 0;
    private bool $shutdownRegistered = false;

    /** @param \Closure(array{bytes: int, excerpt: string, truncated: bool, closed: int}): void $onShutdown */
    public function __construct(private readonly \Closure $onShutdown)
    {
    }

    public function start(): void
    {
        if ($this->open) {
            return;
        }
        if (!$this->active) {
            $this->base = ob_get_level();
        }
        $this->stopping = false;
        if (!ob_start($this->handle(...), self::CHUNK)) {
            return;
        }
        $this->level = ob_get_level();
        $this->open = true;
        $this->active = true;
        if (!$this->shutdownRegistered) {
            $this->shutdownRegistered = true;
            // Läuft vor dem Schließen der Puffer durch PHP: auch nach exit/die im abgefangenen Abschnitt.
            register_shutdown_function(function (): void {
                $report = $this->stop();
                if ($report !== null) {
                    ($this->onShutdown)($report);
                }
            });
        }
    }

    /** Prüfstelle: Hat jemand den Puffer geschlossen, wieder öffnen (Zähler bleiben). */
    public function ensure(): void
    {
        if ($this->active && !$this->open) {
            $this->start();
        }
    }

    /**
     * Schließt den eigenen Puffer und alle darüber; null, wenn nichts abgefangen wurde.
     *
     * @return ?array{bytes: int, excerpt: string, truncated: bool, closed: int}
     */
    public function stop(): ?array
    {
        if (!$this->active) {
            return null;
        }
        $tail = '';
        while (ob_get_level() > $this->base) {
            $level = ob_get_level();
            if ($this->open && $level === $this->level) {
                $this->stopping = true;
                @ob_end_clean();
                $this->open = false;
            } else {
                // Fremder Puffer (Plugin), noch offen: sein Inhalt gehört zur abgefangenen Ausgabe.
                $tail = (string) @ob_get_clean() . $tail;
            }
            if (ob_get_level() >= $level) {
                break; // nicht entfernbarer fremder Puffer
            }
        }
        if ($tail !== '') {
            $this->record($tail);
        }
        $report = ['bytes' => $this->bytes, 'excerpt' => $this->excerpt, 'truncated' => $this->bytes > strlen($this->excerpt), 'closed' => $this->closedByOthers];
        $this->active = false;
        $this->open = false;
        $this->stopping = false;
        $this->excerpt = '';
        $this->bytes = 0;
        $this->closedByOthers = 0;

        return $report['bytes'] === 0 && $report['closed'] === 0 ? null : $report;
    }

    private function handle(string $buffer, int $phase): string
    {
        $this->record($buffer);
        if (($phase & PHP_OUTPUT_HANDLER_FINAL) !== 0 && !$this->stopping) {
            $this->open = false;
            $this->closedByOthers++;
        }

        return '';
    }

    private function record(string $buffer): void
    {
        $this->bytes += strlen($buffer);
        $room = self::MAX_BYTES - strlen($this->excerpt);
        if ($room > 0 && $buffer !== '') {
            $this->excerpt .= substr($buffer, 0, $room);
        }
    }
}
