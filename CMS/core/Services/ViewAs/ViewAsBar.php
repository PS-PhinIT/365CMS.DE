<?php
declare(strict_types=1);

namespace CMS\Services\ViewAs;

use CMS\Http\ReadOnlyMode;
use CMS\Logger;
use CMS\Security;
use CMS\Services\TranslationService;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Balken „Du siehst die Website als …“ (4.5.4) auf jeder HTML-Seite der Ansicht und die Meldung nach ihrem Ende.
 *
 * Er kommt über die Ausgabe auf die Seite, nicht über das Theme: So steht er auch in Themes mit eigenem Kopf und auf Seiten von Plugins.
 * Der Balken ist das erste Element im `<body>` und schiebt die Seite nach unten, statt etwas zu verdecken. Er geht ohne JavaScript; das
 * kleine Skript zählt nur die Minuten und gibt die oberste Ebene frei, wenn kein fester Kopf des Themes den Balken verdeckt.
 */
final class ViewAsBar
{
    public const ID = 'cms-view-as';
    /** Ab dieser Größe geht die Ausgabe weiter, damit Dateien nicht ganz im Speicher landen. */
    private const CHUNK = 65536;

    /** Noch nicht ausgegebener Anfang der Seite, null = der Rest läuft unverändert durch. */
    private ?string $pending = '';
    private bool $inserted = false;

    /**
     * @param \Closure(): string $bar
     * @param \Closure(bool): void $finished läuft am Ende der Ausgabe; true = der Balken steht auf der Seite
     */
    private function __construct(private readonly \Closure $bar, private readonly ?\Closure $finished = null)
    {
    }

    /** Balken für den Rest dieser Anfrage; nur in einer laufenden Ansicht. */
    public static function start(): void
    {
        if (ReadOnlyMode::active() && ViewAsService::state() !== null) {
            self::buffer(new self(self::html(...)));
        }
    }

    /** Nach dem Ende einmal sagen, warum die Ansicht vorbei ist: in der Verwaltung als Meldung, auf der Website als Balken. */
    public static function startNotice(bool $admin): void
    {
        $target = (string) ($_SERVER['HTTP_SEC_FETCH_DEST'] ?? 'document');
        if (ReadOnlyMode::active() || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || $target !== 'document' || ($admin && isset($_SESSION['admin_alert']))) {
            return;
        }
        $reason = ViewAsService::takeNotice();
        if ($reason === '') {
            return;
        }
        if ($admin) {
            $_SESSION['admin_alert'] = ['type' => $reason === 'ended' ? 'success' : 'warning', 'message' => ViewAsPage::text('over.' . $reason)];

            return;
        }
        self::buffer(new self(
            static fn (): string => self::noticeHtml($reason),
            static function (bool $shown) use ($reason): void {
                // Eine Weiterleitung oder Datei zeigt nichts: dann auf der nächsten Seite.
                if (!$shown && session_status() === PHP_SESSION_ACTIVE) {
                    $_SESSION[ViewAsService::NOTICE_KEY] = $reason;
                }
            }
        ));
    }

    private static function buffer(self $bar): void
    {
        if (PHP_SAPI !== 'cli') {
            ob_start($bar->handle(...), self::CHUNK);
        }
    }

    /** Ausgabe-Callback. Hält den Anfang zurück, bis feststeht, wo der Balken hingehört. */
    private function handle(string $buffer, int $phase): string
    {
        $final = ($phase & PHP_OUTPUT_HANDLER_FINAL) !== 0;
        if (($phase & PHP_OUTPUT_HANDLER_CLEAN) !== 0) {
            $this->pending = $this->pending === null ? null : '';
            if ($final && $this->finished !== null) {
                ($this->finished)(false);
            }

            return '';
        }
        if ($this->pending !== null) {
            $this->pending .= $buffer;
            $buffer = '';
            if (!self::isHtml()) {
                [$buffer, $this->pending] = [$this->pending, null];
            } else {
                $placed = self::insert($this->pending, $this->bar, $final);
                if ($placed !== null) {
                    $this->inserted = $placed !== $this->pending;
                    [$buffer, $this->pending] = [$placed, null];
                    if ($this->inserted && !headers_sent()) {
                        header_remove('Content-Length');
                        ViewAsPage::sendHeaders();
                    }
                }
            }
        }
        if ($final && $this->finished !== null) {
            ($this->finished)($this->inserted);
        }

        return $buffer;
    }

    /** Seite mit Balken; null = noch zu wenig gesehen. Bruchstücke ohne Gerüst bleiben, wie sie sind. */
    private static function insert(string $html, \Closure $bar, bool $final): ?string
    {
        $head = stripos($html, '</head>');
        // `<body>` steht hinter dem Kopf; davor kann es in einem Skript vorkommen.
        $from = $head === false ? 0 : $head + 7;
        if (preg_match('/<body\b(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+>/i', $html, $match, PREG_OFFSET_CAPTURE, $from) === 1) {
            $at = $match[0][1] + strlen($match[0][0]);
        } elseif (!$final) {
            return null;
        } elseif ($head !== false) {
            $at = $from;
        } else {
            return $html;
        }
        try {
            return substr($html, 0, $at) . $bar() . substr($html, $at);
        } catch (\Throwable $e) {
            Logger::instance()->withChannel('view.as')->error('Der Balken der Ansicht fehlt auf einer Seite.', ['exception' => $e]);

            return $html;
        }
    }

    private static function isHtml(): bool
    {
        foreach (headers_list() as $header) {
            if (stripos($header, 'Content-Disposition: attachment') === 0) {
                return false;
            }
            if (stripos($header, 'Content-Type:') === 0 && stripos($header, 'text/html') === false) {
                return false;
            }
        }

        return true;
    }

    // ── Darstellung ──────────────────────────────────────────────────────────

    /** Balken der laufenden Ansicht; leer ohne Ansicht. */
    public static function html(): string
    {
        $state = ViewAsService::state();
        if ($state === null) {
            return '';
        }
        $e = self::escape(...);
        $left = ViewAsPage::text($state['minutes'] === 1 ? 'bar.left_one' : 'bar.left_many', ['{minutes}' => (string) $state['minutes']]);

        return self::frame(
            ' aria-label="' . $e(ViewAsPage::text('bar.label')) . '" data-rest="' . max(0, $state['expires_at'] - time()) . '" data-one="' . $e(ViewAsPage::text('bar.left_one')) . '" data-many="' . $e(ViewAsPage::text('bar.left_many')) . '" data-over="' . $e(ViewAsPage::text('bar.over')) . '"',
            '<p><strong>' . $e(ViewAsPage::text('bar.name', ['{name}' => $state['name']])) . '</strong> <span>' . $e(ViewAsPage::text('bar.read_only')) . '</span> '
                . '<span data-left>' . $e($left) . '</span> <span data-until>' . $e(ViewAsPage::text('bar.until', ['{time}' => date('H:i', $state['expires_at'])])) . '</span></p>'
                . ViewAsPage::endForm(),
            '(function(){var b=document.getElementById("' . self::ID . '"),l=b.querySelector("[data-left]"),u=b.querySelector("[data-until]"),d=b.dataset,end=Date.now()+d.rest*1000,t;'
                . 'function tick(){var m=Math.ceil((end-Date.now())/60000);if(m<1){clearInterval(t);u.remove();l.setAttribute("role","status");l.textContent=d.over;return}l.textContent=m===1?d.one:d.many.replace("{minutes}",m)}'
                . 't=setInterval(tick,5000);'
                // Ist der Balken auch ohne oberste Ebene zu sehen, gibt er sie frei: Menüs und Dialoge des Themes liegen dann wieder darüber.
                . 'function level(){var r=b.getBoundingClientRect(),y=r.top+r.height/2;if(y<0)return;b.classList.add("is-low");'
                . 'if([.1,.5,.9].some(function(x){var n=document.elementFromPoint(r.left+r.width*x,y);return n&&!b.contains(n)}))b.classList.remove("is-low")}'
                . 'document.addEventListener("DOMContentLoaded",level);window.addEventListener("load",level)})();'
        );
    }

    private static function noticeHtml(string $reason): string
    {
        return self::frame(' role="status"', '<p>' . self::escape(ViewAsPage::text('over.' . $reason)) . '</p>');
    }

    private static function frame(string $attributes, string $content, string $script = ''): string
    {
        $nonce = Security::instance()->nonceAttr();
        $id = '#' . self::ID;
        // Eigenes Aussehen mit fester ID: Das Theme soll den Balken weder umfärben noch ausblenden.
        $css = $id . ',' . $id . ' *{all:revert;box-sizing:border-box}'
            . $id . '{display:flex;flex-wrap:wrap;align-items:center;justify-content:center;gap:.5rem 1.25rem;position:relative;z-index:2147483000;order:-1;flex:0 0 auto;grid-column:1/-1;width:100%;margin:0;padding:.5rem 1rem;'
            . 'background:#1f2937;color:#fff;border-bottom:4px solid #f59e0b;font:400 1rem/1.5 system-ui,-apple-system,"Segoe UI",sans-serif;text-align:left;letter-spacing:normal;text-transform:none}'
            . $id . '.is-low{z-index:auto}'
            . $id . ' p{margin:0;min-width:0;max-width:100%;overflow-wrap:anywhere;color:#fff;font:inherit}' . $id . ' strong{font-weight:700}' . $id . ' form{margin:0}'
            . $id . ' button{min-height:2.75rem;margin:0;padding:.4rem 1rem;border:2px solid #fff;border-radius:.375rem;background:#fff;color:#111827;font:600 1rem/1.5 system-ui,-apple-system,"Segoe UI",sans-serif;cursor:pointer}'
            . $id . ' button:hover{background:#fde68a;border-color:#fde68a}' . $id . ' button:focus-visible{outline:3px solid #fbbf24;outline-offset:3px}'
            // Die Seitenleiste des Mitgliederbereichs klebt sonst am oberen Rand und läge mit dem Logo unter dem Balken.
            . '@media (min-width:992px){' . $id . '~.member-layout{position:relative}' . $id . '~.member-layout>.member-sidebar{position:absolute}}'
            . '@media (forced-colors:active){' . $id . '{border-bottom-color:CanvasText}' . $id . ' button{border-color:ButtonText}}';

        return '<style ' . $nonce . '>' . $css . '</style><section id="' . self::ID . '" lang="' . self::escape(self::language()) . '"' . $attributes . '>' . $content . '</section>'
            . ($script !== '' ? '<script ' . $nonce . '>' . $script . '</script>' : '');
    }

    /** Sprache der Texte aus ViewAsPage::text(). */
    private static function language(): string
    {
        return ViewAsPage::isEnglish() ? 'en' : (strtolower(substr(TranslationService::getInstance()->getLocale(), 0, 2)) ?: 'de');
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
