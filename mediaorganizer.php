<?php

declare(strict_types=1);

namespace Grav\Plugin;

use Grav\Common\Page\Medium\GlobalMedia;
use Grav\Common\Plugin;
use RocketTheme\Toolbox\Event\Event;

/**
 * Media Organizer: Datei-Browser fuer die Mediathek (user://media) als eigene
 * Seite im Admin2 - Ordnerbaum, Galerie und Liste, Vorschau, Herunterladen
 * (einzeln, Ordner oder Auswahl als ZIP), Texte und EXIF bearbeiten, Bilder
 * optimieren (Original in _original/) und wiederherstellen.
 *
 * Alle Dateitypen werden gelistet und lassen sich herunterladen; Vorschau,
 * Vollbild, EXIF (WebP/JPEG) und Optimieren gibt es fuer Bilder.
 *
 * Konvertierung (optional, plugins.mediaorganizer.konvertierung): Bilder, die
 * im Admin in die Mediathek hochgeladen werden oder in einem geoeffneten
 * Ordner liegen, werden ins Zielformat umgewandelt (Standard WebP), siehe
 * classes/Konverter.php.
 *
 * Downloadseite (optional, plugins.mediaorganizer.medienseite, frueher Plugin
 * "medienseite"): oeffentliche Seite mit Bereichen, Anmeldung per E-Mail-Code,
 * siehe classes/Medienseite/Frontend.php.
 *
 * Rechte: lesen/herunterladen api.media.read, aendern api.media.write.
 * Schnittstellen: classes/ApiController.php (/api/v1/mediaorganizer/...).
 * Entstanden aus dem Medienarchiv des Plugins riedackerhof-templates.
 */
class MediaorganizerPlugin extends Plugin
{
    private static ?self $instance = null;

    /** Rasterbilder (Vorschau ueber Grav, EXIF, Optimieren) */
    public const BILD = '/\.(webp|jpe?g|png|gif|avif)$/i';
    /** Dateien, die nie gelistet oder ausgeliefert werden */
    private const VERBORGEN = '/(^\.|\.meta\.yaml$|^media_order\.yaml$|\.poster\.jpg$)/i';
    /** Videos: Abspielen und Herunterladen ueber einen signierten Link, Standbild <datei>.poster.jpg (seit 1.8.0) */
    public const VIDEO = '/\.(mp4|m4v|webm|mov)$/i';
    private const VIDEO_MIME = ['mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'webm' => 'video/webm', 'mov' => 'video/quicktime'];
    private const STROM_PFAD = '/mediaorganizer-strom';
    private const STROM_STUNDEN = 6;
    /** Seitenmedien: nur diese Dateitypen (keine Seiten, Vorlagen, Skripte) */
    public const SEITEN_MEDIEN = '/\.(jpe?g|png|webp|gif|avif|svg|pdf|docx?|xlsx?|pptx?|odt|ods|odp|csv|zip|mp3|m4a|wav|ogg|mp4|webm|mov)$/i';
    public const QUELLEN = ['medien' => 'user://media', 'seiten' => 'user://pages'];

    public static function instance(): ?self
    {
        return self::$instance;
    }

    public function __construct($name, $grav, $config = null)
    {
        parent::__construct($name, $grav, $config);
        self::$instance = $this;
        // Die API speichert ihre Routen zwischen; die Controller-Klasse muss deshalb
        // auch ohne onApiRegisterRoutes ladbar sein.
        spl_autoload_register(static function (string $class): void {
            $prefix = 'Grav\\Plugin\\Mediaorganizer\\';
            if (str_starts_with($class, $prefix)) {
                $file = __DIR__ . '/classes/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                if (is_file($file)) {
                    require_once $file;
                }
            }
        });
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // Konvertierung: Uploads (POST /api/v1/media) und Ordneransicht (GET)
            'onRequestHandlerInit' => ['onRequestHandlerInit', 100000],
            'onApiRegisterRoutes' => ['onApiRegisterRoutes', 0],
            'onApiSidebarItems' => ['onApiSidebarItems', 0],
            'onApiPluginPageInfo' => ['onApiPluginPageInfo', 0],
            // Website: Bilder zu einem Tag (Twig-Funktion mo_bilder)
            'onTwigInitialized' => ['onTwigInitialized', 0],
            // Downloadseite (medienseite.aktiv)
            'onPluginsInitialized' => ['onPluginsInitialized', 0],
        ];
    }

    /* ---------------- Downloadseite ---------------- */

    private ?\Grav\Plugin\Mediaorganizer\Medienseite\Frontend $medienseite = null;
    private ?bool $medienseiteAn = null;

    /**
     * Downloadseite an? Nur mit medienseite.aktiv, eingeschaltetem login-Plugin
     * und solange das fruehere Plugin "medienseite" nicht selbst laeuft.
     */
    public function medienseiteAktiv(): bool
    {
        if ($this->medienseiteAn !== null) {
            return $this->medienseiteAn;
        }
        $an = (bool) $this->cfg('medienseite.aktiv', false);
        if ($an && $this->config->get('plugins.medienseite.enabled')
            && $this->grav['locator']->findResource('plugins://medienseite/medienseite.php')) {
            $this->grav['log']->notice('Media Organizer: Downloadseite bleibt aus, solange das Plugin "medienseite" aktiv ist.');
            $an = false;
        }
        if ($an && !$this->config->get('plugins.login.enabled')) {
            $this->grav['log']->warning('Media Organizer: Downloadseite braucht das Plugin "login".');
            $an = false;
        }

        return $this->medienseiteAn = $an;
    }

    public function medienseite(): ?\Grav\Plugin\Mediaorganizer\Medienseite\Frontend
    {
        if (!$this->medienseiteAktiv()) {
            return null;
        }

        return $this->medienseite ??= new \Grav\Plugin\Mediaorganizer\Medienseite\Frontend($this->grav, (array) $this->cfg('medienseite', []));
    }

    /**
     * Zugriffsregel eines Bereichs der Downloadseite fuer einen Mediathek-Pfad:
     * 'oeffentlich', 'gesperrt' oder null (kein Bereich, eigene Ablage, aus).
     */
    public function bereichZugang(string $rel): ?string
    {
        $ms = $this->medienseite();
        if (!$ms || $ms->mediaRoot() !== $this->root('medien')) {
            return null;
        }
        $b = $ms->bereiche()[explode('/', trim($rel, '/'))[0]] ?? null;

        return $b ? ($b['oeffentlich'] ? 'oeffentlich' : 'gesperrt') : null;
    }

    public function onPluginsInitialized(): void
    {
        $this->stromAusliefern();
        $ms = $this->medienseite();
        if (!$ms) {
            return;
        }
        // Auch im Admin: nach dem Umschalten "oeffentlich" sofort gueltig
        $ms->zugriffAbgleichen();
        if ($this->isAdmin()) {
            return;
        }
        $this->enable([
            'onPagesInitialized' => ['onPagesInitialized', 0],
            'onTwigTemplatePaths' => ['onTwigTemplatePaths', 0],
            'onTwigSiteVariables' => ['onTwigSiteVariables', 0],
        ]);
    }

    public function onPagesInitialized(): void
    {
        $this->medienseite()?->onPagesInitialized();
    }

    public function onTwigSiteVariables(): void
    {
        $this->medienseite()?->onTwigSiteVariables();
    }

    public function onTwigTemplatePaths(): void
    {
        $this->grav['twig']->twig_paths[] = __DIR__ . '/templates';
    }

    /* ---------------- Konfiguration ---------------- */

    public function cfg(string $key, $default = null)
    {
        return $this->config->get('plugins.mediaorganizer.' . $key, $default);
    }

    public function titel(): string
    {
        return (string) ($this->cfg('titel') ?: 'Medienarchiv');
    }

    /** Ordnernamen, die im Baum und in Listen fehlen (z.B. Sicherungen) */
    public function ausgeblendet(string $name): bool
    {
        return $name === '_original' || $name === '_papierkorb' || in_array($name, (array) $this->cfg('ausblenden', []), true);
    }

    /** Praefix fuer ZIP-Dateinamen, Standard: Hostname ohne www und Punkte */
    public function zipPraefix(): string
    {
        $p = (string) $this->cfg('zip_praefix', '');
        if ($p === '') {
            $host = (string) ($this->grav['uri']->host() ?? 'medien');
            $p = preg_replace('/^www\./', '', $host);
        }

        return trim((string) preg_replace('/[^a-z0-9-]+/i', '-', $p), '-') ?: 'medien';
    }

    /* ---------------- Konvertierung ---------------- */

    public function konvertierungAktiv(): bool
    {
        return (bool) $this->cfg('konvertierung.aktiv', false);
    }

    public function konverter(): \Grav\Plugin\Mediaorganizer\Konverter
    {
        $log = $this->grav['log'] ?? null;

        return new \Grav\Plugin\Mediaorganizer\Konverter(
            (array) $this->cfg('konvertierung', []),
            $log ? static function (string $level, string $text) use ($log): void { $log->{$level}($text); } : null
        );
    }

    /** Fuer die Admin-Seite: Einstellungen der Konvertierung */
    public function konvertierungInfo(): array
    {
        $k = $this->konverter();

        return ['aktiv' => $this->konvertierungAktiv(), 'ziel' => $k->ziel(),
            'verfuegbar' => \Grav\Plugin\Mediaorganizer\Konverter::verfuegbar($k->ziel()),
            'quellen' => $k->quellen()];
    }

    /** Endungen, die der Upload im Admin annimmt (wie die Downloadseite, dazu GIF/AVIF); kein PHP, nichts Ausfuehrbares. */
    public const UPLOAD_ERLAUBT = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'avif', 'tif', 'tiff', 'svg', 'pdf', 'eps', 'ai', 'zip',
        'docx', 'dotx', 'pptx', 'potx', 'xlsx'];

    /** Fuer die Admin-Seite: Grenzen des Servers und erlaubte Endungen beim Hochladen */
    public function hochladenInfo(): array
    {
        $bytes = static function (string $v): int {
            $n = (int) $v;

            return match (strtolower(substr(trim($v), -1))) { 'g' => $n << 30, 'm' => $n << 20, 'k' => $n << 10, default => $n };
        };
        $datei = $bytes((string) ini_get('upload_max_filesize'));
        $gesamt = $bytes((string) ini_get('post_max_size'));

        return ['max_datei' => $datei, 'max_gesamt' => $gesamt ?: $datei, 'max_anzahl' => max(1, (int) ini_get('max_file_uploads') ?: 20),
            'erlaubt' => self::UPLOAD_ERLAUBT];
    }

    /** Unterordner der Mediathek, der nach diesem Request umgewandelt wird. */
    private ?string $konvertierenNach = null;

    public function onRequestHandlerInit($event): void
    {
        if (!$this->konvertierungAktiv()) {
            return;
        }
        $path = rtrim($event->getRoute()->getRoute(), '/');
        $api = '/' . trim((string) $this->config->get('plugins.api.route', '/api'), '/') . '/' . trim((string) $this->config->get('plugins.api.version_prefix', 'v1'), '/');
        if ($path !== $api . '/media') {
            return;
        }
        // Nur Admin-Anfragen (Token im Header oder als ?token=); die Berechtigung prueft danach das API-Plugin
        if (empty($_SERVER['HTTP_AUTHORIZATION']) && empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])
            && empty($_SERVER['HTTP_X_API_TOKEN']) && empty($_GET['token'])) {
            return;
        }
        $sub = (string) ($_GET['path'] ?? '');
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if ($method === 'GET') {
            $this->ordnerKonvertieren($sub);          // vor der Auflistung: Admin sieht schon das Zielformat
        } elseif ($method === 'POST') {
            $this->konvertierenNach = $sub;           // nach dem Upload
            $this->enable(['onShutdown' => ['onShutdown', 0]]);
        }
    }

    public function onShutdown(): void
    {
        if ($this->konvertierenNach !== null) {
            $this->ordnerKonvertieren($this->konvertierenNach);
        }
    }

    /** Alle betroffenen Bilder eines Mediathek-Ordners umwandeln (mit Verlauf und Verweisen) */
    public function ordnerKonvertieren(string $sub): int
    {
        $dir = $this->pfad($sub);
        if (!$dir || !is_dir($dir)) {
            return 0;
        }
        // Bereiche der Downloadseite behalten ihre Originale (ausser medienseite.konvertieren)
        if (!$this->cfg('medienseite.konvertieren', false) && $this->bereichZugang($sub) !== null) {
            return 0;
        }
        $k = $this->konverter();
        $dateien = array_filter(scandir($dir) ?: [], fn ($f) => $f[0] !== '.' && is_file("$dir/$f") && $k->betrifft($f));
        if (!$dateien || !\Grav\Plugin\Mediaorganizer\Konverter::verfuegbar($k->ziel())) {
            return 0;
        }
        $user = $this->grav['user'] ?? null;
        $j = $this->neuerVorgang('automatisch', 'Automatisch umgewandelt in ' . strtoupper($k->ziel()) . ': ' . ($sub ?: 'Mediathek'), 'medien',
            ($user && $user->authenticated) ? (string) $user->username : 'Admin');
        $n = 0;
        foreach ($dateien as $f) {
            try {
                if ($this->konvertiere("$dir/$f", 'medien', $j, $k)['status'] === 'umgewandelt') {
                    $n++;
                }
            } catch (\Throwable $e) {
                $this->grav['log']->warning("Mediathek: $f: " . $e->getMessage());
            }
        }
        $j->abschliessen();

        return $n;
    }

    /** Eine Datei umwandeln und Verweise in Seiten/Konfiguration nachfuehren */
    public function konvertiere(string $abs, string $quelle, \Grav\Plugin\Mediaorganizer\Journal $j, ?\Grav\Plugin\Mediaorganizer\Konverter $k = null): array
    {
        $alt = $this->relVon($abs, $quelle);
        $r = ($k ?? $this->konverter())->datei($abs, $j);
        $r['verweise'] = 0;
        if ($r['status'] === 'umgewandelt' && $alt !== null) {
            $neu = $this->relVon($r['datei'], $quelle);
            if ($neu !== null) {
                $r['verweise'] = $this->verweise()->ersetze($quelle, $alt, $neu, $j);
            }
        }

        return $r;
    }

    /* ---------------- Verlauf und Verweise ---------------- */

    public function verlaufBasis(): string
    {
        $wurzeln = [
            'user' => (string) $this->grav['locator']->findResource('user://', true),
            'medien' => $this->root('medien'),
        ];
        // Ablagen ausserhalb von user/ brauchen eine eigene Wurzel (nur fuer die kleinen .meta.yaml, siehe ApiController)
        foreach (array_keys($this->ablagen()) as $id) {
            $wurzeln['abl' . preg_replace('/[^a-z]/', '', $id)] = $this->root($id);
        }
        \Grav\Plugin\Mediaorganizer\Journal::wurzeln($wurzeln);
        $data = (string) $this->grav['locator']->findResource('user://data', true, true);

        return \Grav\Plugin\Mediaorganizer\Journal::verzeichnis($data . '/mediaorganizer/verlauf');
    }

    public function neuerVorgang(string $aktion, string $text, string $quelle, string $benutzer): \Grav\Plugin\Mediaorganizer\Journal
    {
        $basis = $this->verlaufBasis();
        \Grav\Plugin\Mediaorganizer\Journal::aufraeumen($basis, (int) $this->cfg('verlauf.tage', 60), (int) $this->cfg('verlauf.max_mb', 1000) * 1048576);

        return \Grav\Plugin\Mediaorganizer\Journal::neu($basis, $aktion, $text, $benutzer, $quelle);
    }

    private ?\Grav\Plugin\Mediaorganizer\Verweise $verweise = null;

    public function verweise(): \Grav\Plugin\Mediaorganizer\Verweise
    {
        return $this->verweise ??= new \Grav\Plugin\Mediaorganizer\Verweise((string) $this->grav['locator']->findResource('user://', true));
    }

    /** Pfad relativ zur Ablage (auch fuer nicht mehr existierende Dateien) */
    public function relVon(string $abs, string $quelle): ?string
    {
        $root = $this->root($quelle);
        $dir = realpath(dirname($abs));
        $voll = $dir ? $dir . '/' . basename($abs) : $abs;

        return ($root !== '' && str_starts_with($voll, $root . '/')) ? substr($voll, strlen($root) + 1) : null;
    }

    /* ---------------- Dateien ---------------- */

    public static function quelle(?string $q): string
    {
        if ($q === 'seiten') {
            return 'seiten';
        }

        return ($q !== null && self::$instance && self::$instance->istAblage($q)) ? $q : 'medien';
    }

    public function root(string $quelle = 'medien'): string
    {
        $q = self::quelle($quelle);
        if ($this->istAblage($q)) {
            return $this->ablageRoot($q);
        }

        $abs = (string) $this->grav['locator']->findResource(self::QUELLEN[$q], true);
        if ($abs === '' && $q === 'medien') {
            // Website ohne Mediathek (user/media fehlt): anlegen, damit das Medienarchiv nicht ins Leere greift
            $abs = (string) $this->grav['locator']->findResource(self::QUELLEN[$q], true, true);
            if ($abs !== '' && !is_dir($abs)) {
                @mkdir($abs, 0755, true);
            }
        }

        return (string) realpath($abs);
    }

    /* ---------------- Zusaetzliche Ablagen (seit 1.8.0) ---------------- */

    private ?array $ablagen = null;
    private array $ablageRoots = [];

    /**
     * Zusaetzliche Ablagen als eigene Reiter, z. B. ein geschuetzter Ordner fuer Videos ausserhalb der Mediathek:
     * id => ['titel', 'pfad', 'recht']. Sie erscheinen nie auf der Website (kein mo_bilder, keine Downloadseite).
     */
    public function ablagen(): array
    {
        if ($this->ablagen !== null) {
            return $this->ablagen;
        }
        $r = [];
        foreach ((array) $this->cfg('ablagen', []) as $a) {
            $id = is_array($a) ? (string) ($a['id'] ?? '') : '';
            $pfad = is_array($a) ? trim((string) ($a['pfad'] ?? '')) : '';
            if ($pfad === '' || !preg_match('/^[a-z][a-z0-9-]{1,30}$/', $id) || in_array($id, ['medien', 'seiten', 'verlauf'], true)) {
                continue;
            }
            $r[$id] = ['titel' => trim((string) ($a['titel'] ?? '')) ?: ucfirst($id), 'pfad' => $pfad, 'recht' => trim((string) ($a['recht'] ?? ''))];
        }

        return $this->ablagen = $r;
    }

    public function istAblage(string $quelle): bool
    {
        return isset($this->ablagen()[$quelle]);
    }

    /** Ordner einer Ablage (wird angelegt und gegen direkten Abruf gesperrt); '' wenn der Pfad nicht taugt */
    private function ablageRoot(string $id): string
    {
        if (isset($this->ablageRoots[$id])) {
            return $this->ablageRoots[$id];
        }
        $pfad = $this->ablagen()[$id]['pfad'];
        $abs = str_contains($pfad, '://')
            ? (string) $this->grav['locator']->findResource($pfad, true, true)
            : ($pfad[0] === '/' ? $pfad : GRAV_ROOT . '/' . $pfad);
        if ($abs !== '' && !is_dir($abs)) {
            @mkdir($abs, 0755, true);
        }
        $abs = (string) realpath($abs);
        // Nie die Website selbst, Konten, Konfiguration, Seiten oder die Mediathek als Ablage
        $user = (string) realpath(GRAV_ROOT . '/user');
        $tabu = [(string) realpath(GRAV_ROOT), $user, "$user/accounts", "$user/config", "$user/pages", "$user/plugins", "$user/themes", "$user/data",
            (string) realpath((string) $this->grav['locator']->findResource('user://media', true))];
        foreach (["$user/accounts", "$user/config", "$user/plugins", "$user/themes", GRAV_ROOT . '/system', GRAV_ROOT . '/vendor'] as $innen) {
            if ($abs !== '' && str_starts_with($abs . '/', rtrim($innen, '/') . '/')) {
                $abs = '';
            }
        }
        if ($abs === '' || in_array($abs, $tabu, true)) {
            $this->grav['log']->warning("Media Organizer: Ablage «{$id}» hat keinen brauchbaren Pfad ({$pfad}).");

            return $this->ablageRoots[$id] = '';
        }
        if (!is_file("$abs/.htaccess")) {
            @file_put_contents("$abs/.htaccess", "# Media Organizer: Ablage nur ueber das Plugin (Anmeldung)\nRequire all denied\n");
        }

        return $this->ablageRoots[$id] = $abs;
    }

    /* ---------------- Videos: signierter Link (seit 1.8.0) ---------------- */

    private function stromSignatur(string $quelle, string $rel, int $ablauf): string
    {
        return $ablauf . '.' . substr(hash_hmac('sha256', "mediaorganizer|$quelle|$rel|$ablauf", \Grav\Common\Security::getNonceKey()), 0, 40);
    }

    /** Link zum Abspielen (Range) oder Herunterladen eines Videos; gilt einige Stunden, ohne Anmeldung nicht zu erraten */
    public function stromLink(string $quelle, string $rel, bool $download = false): string
    {
        $q = ['q' => $quelle, 'p' => $rel, 's' => $this->stromSignatur($quelle, $rel, time() + self::STROM_STUNDEN * 3600)] + ($download ? ['d' => 1] : []);

        // relativ zum Grav-Ordner; der Aufrufer setzt die Adresse der Website davor (im Admin window.__GRAV_API_SERVER_URL)
        return self::STROM_PFAD . '?' . http_build_query($q);
    }

    /** /mediaorganizer-strom?q=<quelle>&p=<pfad>&s=<signatur>[&d=1] – nur Videos, nur mit gueltiger Signatur */
    private function stromAusliefern(): void
    {
        if ('/' . trim((string) $this->grav['uri']->path(), '/') !== self::STROM_PFAD) {
            return;
        }
        $q = (string) ($_GET['q'] ?? '');
        $rel = (string) ($_GET['p'] ?? '');
        $sig = (string) ($_GET['s'] ?? '');
        $ablauf = (int) explode('.', $sig)[0];
        $abs = (self::quelle($q) === $q && $ablauf >= time() && hash_equals($this->stromSignatur($q, $rel, $ablauf), $sig)) ? $this->datei($rel, $q) : null;
        header('X-Robots-Tag: noindex, nofollow, noarchive');
        header('Referrer-Policy: no-referrer');
        if (!$abs || !preg_match(self::VIDEO, $abs)) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            header('Cache-Control: no-store');
            exit('Link abgelaufen. Bitte das Medienarchiv neu laden.');
        }
        $typ = self::VIDEO_MIME[strtolower(pathinfo($abs, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
        $this->streamen($abs, $typ, empty($_GET['d']) ? '' : (string) preg_replace('/[^A-Za-z0-9._ -]+/', '_', basename($abs)));
    }

    /** Datei mit Range ausliefern (Vorspulen im Player, fortsetzbare Downloads) */
    private function streamen(string $pfad, string $typ, string $download = ''): never
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        @set_time_limit(0);
        $groesse = filesize($pfad);
        $start = 0;
        $ende = $groesse - 1;
        header('Content-Type: ' . $typ);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=3600');
        header('Accept-Ranges: bytes');
        $etag = '"' . dechex($groesse) . '-' . dechex((int) filemtime($pfad)) . '"';
        header('ETag: ' . $etag);
        if ($download !== '') {
            header('Content-Disposition: attachment; filename="' . $download . '"');
        }
        $range = trim((string) ($_SERVER['HTTP_RANGE'] ?? ''));
        if ($range !== '' && ($_SERVER['HTTP_IF_RANGE'] ?? $etag) === $etag && preg_match('/^bytes=(\d*)-(\d*)$/', $range, $r) && ($r[1] !== '' || $r[2] !== '')) {
            $start = $r[1] === '' ? max(0, $groesse - (int) $r[2]) : (int) $r[1];
            $ende = ($r[1] !== '' && $r[2] !== '') ? min((int) $r[2], $groesse - 1) : $ende;
            if ($start > $ende || $start >= $groesse) {
                http_response_code(416);
                header("Content-Range: bytes */$groesse");
                exit;
            }
            http_response_code(206);
            header("Content-Range: bytes $start-$ende/$groesse");
        }
        header('Content-Length: ' . ($ende - $start + 1));
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
            exit;
        }
        $f = fopen($pfad, 'rb');
        fseek($f, $start);
        $rest = $ende - $start + 1;
        while ($rest > 0 && !feof($f) && !connection_aborted()) {
            $teil = (string) fread($f, min(1048576, $rest));
            echo $teil;
            $rest -= strlen($teil);
            flush();
        }
        fclose($f);
        exit;
    }

    /** Absoluter, gepruefter Pfad in der Ablage (null bei ungueltigem Pfad). */
    public function pfad(string $rel, string $quelle = 'medien'): ?string
    {
        $root = $this->root($quelle);
        $rel = trim(str_replace('\\', '/', $rel), '/');
        if ($root === '' || str_contains($rel, '..')) {
            return null;
        }
        $abs = realpath($root . ($rel !== '' ? '/' . $rel : ''));

        return ($abs && ($abs === $root || str_starts_with($abs, $root . '/'))) ? $abs : null;
    }

    public function istSichtbar(string $name, string $quelle = 'medien'): bool
    {
        if (preg_match(self::VERBORGEN, $name)) {
            return false;
        }

        return $quelle !== 'seiten' || (bool) preg_match(self::SEITEN_MEDIEN, $name);
    }

    /** Gepruefter absoluter Pfad einer Datei (nicht verborgen), sonst null. */
    public function datei(string $rel, string $quelle = 'medien'): ?string
    {
        $abs = $this->pfad($rel, $quelle);

        return ($abs && is_file($abs) && $this->istSichtbar(basename($abs), $quelle)) ? $abs : null;
    }

    /** Typ fuer die Anzeige: bild, video, svg, pdf oder datei */
    public static function typ(string $name): string
    {
        if (preg_match(self::BILD, $name)) {
            return 'bild';
        }
        if (preg_match(self::VIDEO, $name)) {
            return 'video';
        }
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return $ext === 'svg' ? 'svg' : ($ext === 'pdf' ? 'pdf' : 'datei');
    }

    /** Grav-Medium eines Rasterbilds (fuer verkleinerte Vorschauen), sonst null. */
    public function medium(string $rel, string $quelle = 'medien')
    {
        $rel = trim($rel, '/');
        if (!isset(self::QUELLEN[self::quelle($quelle)]) || !$this->datei($rel, $quelle) || !preg_match(self::BILD, $rel)) {
            return null;   // Ablagen liegen ausserhalb der Grav-Medien: keine verkleinerten Kopien
        }
        $medium = GlobalMedia::getInstance()[self::QUELLEN[self::quelle($quelle)] . '/' . $rel] ?? null;

        return ($medium && $medium->get('type') === 'image') ? $medium : null;
    }

    /** ZIP eines Ordners (rekursiv, alle sichtbaren Dateien) als temporaere Datei, sonst null. */
    public function ordnerZip(string $rel, string $quelle = 'medien'): ?string
    {
        $abs = $this->pfad($rel, $quelle);
        if (!$abs || !is_dir($abs) || !class_exists(\ZipArchive::class)) {
            return null;
        }
        $dateien = [];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($abs, \FilesystemIterator::SKIP_DOTS),
                fn ($f) => $f->isDir() ? ($f->getFilename()[0] !== '.' && !$this->ausgeblendet($f->getFilename())) : $this->istSichtbar($f->getFilename(), $quelle)
            )
        );
        foreach ($it as $file) {
            if ($file->isFile()) {
                $dateien[] = $file->getPathname();
            }
        }

        return $this->zipAus($dateien, $abs);
    }

    /** ZIP aus absoluten Pfaden; Namen relativ zu $basis. */
    public function zipAus(array $dateien, string $basis): ?string
    {
        if (!class_exists(\ZipArchive::class)) {
            return null;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'mo');
        $zip = new \ZipArchive();
        $zip->open($tmp, \ZipArchive::OVERWRITE);
        foreach ($dateien as $f) {
            $name = ltrim(substr($f, strlen(rtrim($basis, '/'))), '/');
            $zip->addFile($f, $name);
            if (preg_match('/\.(webp|jpe?g|png|gif|avif|zip|pdf)$/i', $name)) {
                $zip->setCompressionName($name, \ZipArchive::CM_STORE); // schon komprimiert
            }
        }
        $zip->close();

        return $tmp;
    }

    /* ---------------- Admin2-Integration ---------------- */

    public function onApiRegisterRoutes(Event $event): void
    {
        $c = \Grav\Plugin\Mediaorganizer\ApiController::class;
        $routes = $event['routes'];
        $routes->get('/mediaorganizer/baum', [$c, 'baum']);
        $routes->get('/mediaorganizer/dateien', [$c, 'dateien']);
        $routes->get('/mediaorganizer/vorschau', [$c, 'vorschau']);
        $routes->get('/mediaorganizer/exif', [$c, 'exif']);
        $routes->get('/mediaorganizer/datei', [$c, 'datei']);
        $routes->get('/mediaorganizer/strom', [$c, 'strom']);
        $routes->get('/mediaorganizer/poster', [$c, 'poster']);
        $routes->post('/mediaorganizer/video-info', [$c, 'videoInfo']);
        $routes->get('/mediaorganizer/zip', [$c, 'zip']);
        $routes->post('/mediaorganizer/zip', [$c, 'zip']);
        $routes->post('/mediaorganizer/meta', [$c, 'meta']);
        $routes->post('/mediaorganizer/optimieren', [$c, 'optimieren']);
        $routes->post('/mediaorganizer/konvertieren', [$c, 'konvertieren']);
        $routes->get('/mediaorganizer/verweise', [$c, 'verweise']);
        $routes->post('/mediaorganizer/umbenennen', [$c, 'umbenennen']);
        $routes->post('/mediaorganizer/papierkorb', [$c, 'papierkorb']);
        $routes->post('/mediaorganizer/kopieren', [$c, 'kopieren']);
        $routes->post('/mediaorganizer/ordner', [$c, 'ordner']);
        $routes->post('/mediaorganizer/verschieben', [$c, 'verschieben']);
        $routes->post('/mediaorganizer/ordner-umbenennen', [$c, 'ordnerUmbenennen']);
        $routes->post('/mediaorganizer/ordner-loeschen', [$c, 'ordnerLoeschen']);
        $routes->post('/mediaorganizer/hochladen', [$c, 'hochladen']);
        $routes->get('/mediaorganizer/verlauf', [$c, 'verlauf']);
        $routes->post('/mediaorganizer/rueckgaengig', [$c, 'rueckgaengig']);
        $routes->post('/mediaorganizer/wiederherstellen', [$c, 'wiederherstellen']);
    }

    /** Twig: mo_bilder('tag') -> Bilder der Mediathek mit diesem Tag (siehe classes/Tags.php) */
    public function onTwigInitialized(): void
    {
        $this->grav['twig']->twig()->addFunction(new \Twig\TwigFunction(
            'mo_bilder',
            fn ($tag, int $max = 60) => \Grav\Plugin\Mediaorganizer\Tags::bilder($this, (string) $tag, $max)
        ));
    }

    /**
     * Freigabe-Tag (tag_oeffentlich, seit 1.8.0): ist es gesetzt, zeigt mo_bilder nur Dateien, die es zusaetzlich tragen.
     * Eine Marke der Redaktion, kein Zugriffsschutz - Dateien der Mediathek bleiben ueber ihre Adresse abrufbar.
     */
    public function oeffentlichTag(): string
    {
        return mb_strtolower(trim((string) $this->cfg('tag_oeffentlich', '')));
    }

    /** Tags fuer die Vorschlaege: die der Seiten (Taxonomie tag) und die der Mediathek, alphabetisch */
    public function tagVorschlaege(string $quelle = 'medien'): array
    {
        $alle = [];
        try {
            $pages = $this->grav['pages'];
            if (method_exists($pages, 'enablePages')) {
                $pages->enablePages();
            }
            foreach (array_keys((array) ($this->grav['taxonomy']->taxonomy()['tag'] ?? [])) as $t) {
                $alle[mb_strtolower((string) $t)] = (string) $t;
            }
        } catch (\Throwable $e) {
            $this->grav['log']->warning('Media Organizer: Tags der Seiten nicht lesbar: ' . $e->getMessage());
        }
        foreach (\Grav\Plugin\Mediaorganizer\Tags::dateien($this, $quelle) as $d) {
            foreach ($d['tags'] as $t) {
                $alle[mb_strtolower($t)] ??= $t;
            }
        }
        ksort($alle, SORT_NATURAL);

        return array_values($alle);
    }

    public function onApiSidebarItems(Event $event): void
    {
        $items = $event['items'] ?? [];
        $items[] = [
            'id' => 'mediaorganizer',
            'plugin' => 'mediaorganizer',
            'label' => $this->titel(),
            'icon' => (string) $this->cfg('icon', 'fa-images'),
            'route' => '/plugin/mediaorganizer',
            'priority' => (int) $this->cfg('prioritaet', 5),
            'authorize' => 'api.media.read',
        ];
        $event['items'] = $items;
    }

    public function onApiPluginPageInfo(Event $event): void
    {
        if ($event['plugin'] !== 'mediaorganizer') {
            return;
        }
        $event['definition'] = [
            'id' => 'mediaorganizer',
            'plugin' => 'mediaorganizer',
            'title' => $this->titel(),
            'icon' => (string) $this->cfg('icon', 'fa-images'),
            'page_type' => 'component',
        ];
    }
}
