<?php

declare(strict_types=1);

namespace Grav\Plugin\Mediaorganizer;

use Grav\Common\Cache;
use Grav\Plugin\Api\Controllers\AbstractApiController;
use Grav\Plugin\Api\Exceptions\NotFoundException;
use Grav\Plugin\Api\Exceptions\ValidationException;
use Grav\Plugin\Api\Response\ApiResponse;
use Grav\Plugin\MediaorganizerPlugin;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\Stream;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\Yaml\Yaml;

/**
 * Admin2-Schnittstellen des Media Organizers.
 *
 * Zwei Ablagen (Parameter quelle): «medien» = Mediathek user://media,
 * «seiten» = Dateien in den Seitenordnern user://pages (nur Medientypen).
 * Rechte: Lesen api.media.read (Seiten zusaetzlich api.pages.read), Aendern
 * api.media.write (Seiten zusaetzlich api.pages.write).
 * Dazu die Ablagen aus der Konfiguration (seit 1.8.0, z. B. Videos): eigenes Recht je Ablage, ohne Verlauf fuer die
 * Dateien selbst (zu gross zum Kopieren) - Umbenennen und Verschieben direkt, Papierkorb = Ordner _papierkorb der Ablage.
 *
 * Jede Aenderung laeuft als Vorgang im Verlauf (classes/Journal.php): die
 * betroffenen Dateien und angepassten Seiten werden vorher gesichert und lassen
 * sich zurueckholen. Bei neuen Dateinamen (Umwandeln, Umbenennen) werden
 * Verweise in Seiten und Konfiguration nachgefuehrt (classes/Verweise.php).
 */
class ApiController extends AbstractApiController
{
    private const BILD = MediaorganizerPlugin::BILD;
    private const META_FELDER = ['title', 'alt', 'caption'];
    private const MAX_PIXEL = 25000000;

    /** Ablage dieses Requests: medien oder seiten */
    private string $q = 'medien';
    private string $benutzer = 'Admin';

    private function plugin(): MediaorganizerPlugin
    {
        return MediaorganizerPlugin::instance();
    }

    /** Ablage bestimmen und Rechte pruefen */
    private function start(ServerRequestInterface $request, bool $schreiben): void
    {
        $q = $request->getQueryParams()['quelle'] ?? null;
        if ($q === null && $request->getMethod() === 'POST') {
            $q = $this->getRequestBody($request)['quelle'] ?? null;
        }
        $this->q = MediaorganizerPlugin::quelle(is_string($q) ? $q : null);
        $this->requirePermission($request, $schreiben ? 'api.media.write' : 'api.media.read');
        if ($this->q === 'seiten') {
            $this->requirePermission($request, $schreiben ? 'api.pages.write' : 'api.pages.read');
        }
        if ($this->ablage()) {
            $recht = $this->plugin()->ablagen()[$this->q]['recht'];
            if ($recht !== '') {
                $this->requirePermission($request, $recht);
            }
            if ($this->root() === '') {
                throw new NotFoundException('Diese Ablage ist nicht eingerichtet.');
            }
            if ($schreiben) {
                $this->papierkorbLeeren();
            }
        }
        try {
            $this->benutzer = (string) ($this->getUser($request)->username ?? 'Admin');
        } catch (\Throwable) {
        }
    }

    /** Zusaetzliche Ablage (Konfiguration ablagen), nicht Mediathek oder Seitenmedien */
    private function ablage(): bool
    {
        return $this->plugin()->istAblage($this->q);
    }

    private function nichtInAblage(): void
    {
        if ($this->ablage()) {
            throw new ValidationException('Das geht in dieser Ablage nicht.');
        }
    }

    /** Datei samt Texten (.meta.yaml) und Standbild (.poster.jpg) verschieben oder umbenennen, ohne Verlauf */
    private function verschiebeMitBeilagen(string $abs, string $ziel): void
    {
        if (file_exists($ziel) || !rename($abs, $ziel)) {
            throw new \RuntimeException('gibt es am Ziel schon oder liess sich nicht verschieben');
        }
        foreach (['.meta.yaml', '.poster.jpg'] as $b) {
            if (is_file($abs . $b)) {
                @rename($abs . $b, $ziel . $b);
            }
        }
    }

    /** Papierkorb einer Ablage: <ablage>/_papierkorb/<zeit>/<pfad>; wird nach verlauf.tage Tagen geleert */
    private function inPapierkorb(string $abs, string $stempel): void
    {
        $ziel = $this->root() . '/_papierkorb/' . $stempel . '/' . $this->rel($abs);
        if (!is_dir(dirname($ziel)) && !mkdir(dirname($ziel), 0755, true)) {
            throw new \RuntimeException('Papierkorb nicht beschreibbar');
        }
        if (!is_dir($abs)) {
            $this->verschiebeMitBeilagen($abs, $ziel);
        } elseif (file_exists($ziel) || !rename($abs, $ziel)) {
            throw new \RuntimeException('liess sich nicht verschieben');
        }
    }

    private function papierkorbLeeren(): void
    {
        $dir = $this->root() . '/_papierkorb';
        $tage = max(1, (int) $this->plugin()->cfg('verlauf.tage', 60));
        foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $s) {
            if (!preg_match('/^\d{8}-\d{6}/', $s) || filemtime("$dir/$s") > time() - $tage * 86400) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$dir/$s", \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir("$dir/$s");
        }
    }

    private function vorgang(string $aktion, string $text): Journal
    {
        return $this->plugin()->neuerVorgang($aktion, $text, $this->q, $this->benutzer);
    }

    private function root(): string
    {
        return $this->plugin()->root($this->q);
    }

    /** Gepruefter Pfad einer Datei (relativ zur Mediathek) -> absolut. */
    private function dateiPfad(string $rel): string
    {
        $abs = $this->plugin()->datei($rel, $this->q);
        if (!$abs) {
            throw new NotFoundException("Datei nicht gefunden: $rel");
        }

        return $abs;
    }

    /** Wie dateiPfad(), aber nur Rasterbilder (EXIF, Optimieren) */
    private function bild(string $rel): string
    {
        $abs = $this->dateiPfad($rel);
        if (!preg_match(self::BILD, $abs)) {
            throw new ValidationException("Kein Bild: $rel");
        }

        return $abs;
    }

    private function rel(string $abs): string
    {
        return ltrim(substr($abs, strlen($this->root())), '/');
    }

    private function pfade(ServerRequestInterface $request): array
    {
        $body = $this->getRequestBody($request);
        $pfade = array_values(array_filter((array) ($body['pfade'] ?? []), 'is_string'));
        if (!$pfade) {
            throw new ValidationException('Keine Dateien ausgewählt.');
        }
        if (count($pfade) > 2000) {
            throw new ValidationException('Zu viele Dateien auf einmal.');
        }

        return $pfade;
    }

    /* ---------------- Lesen ---------------- */

    /** GET …/baum — Ordnerbaum mit Bildzahlen (direkt und inkl. Unterordner). */
    public function baum(ServerRequestInterface $request): ResponseInterface
    {
        $this->start($request, false);
        $root = $this->root();
        $walk = function (string $abs, string $rel) use (&$walk): array {
            $kinder = [];
            $direkt = 0;
            foreach (scandir($abs) ?: [] as $f) {
                if ($f[0] === '.') {
                    continue;
                }
                if (is_dir("$abs/$f")) {
                    if (!$this->plugin()->ausgeblendet($f)) {
                        $kinder[] = $walk("$abs/$f", ltrim("$rel/$f", '/'));
                    }
                } elseif ($this->plugin()->istSichtbar($f, $this->q)) {
                    $direkt++;
                }
            }
            usort($kinder, function ($a, $b) {
                if ($this->q === 'seiten') {
                    return strnatcasecmp($a['ordner'], $b['ordner']);
                }
                $da = (bool) preg_match('/^\d{4}/', $a['name']);
                $db = (bool) preg_match('/^\d{4}/', $b['name']);

                return $da !== $db ? ($da ? -1 : 1) : ($da ? strnatcasecmp($b['name'], $a['name']) : strnatcasecmp($a['name'], $b['name']));
            });

            if ($this->q === 'seiten') {
                $kinder = array_values(array_filter($kinder, fn ($k) => $k['total'] > 0));
            }
            $name = $rel === '' ? ($this->q === 'seiten' ? 'Seiten' : ($this->ablage() ? $this->plugin()->ablagen()[$this->q]['titel'] : $this->plugin()->titel())) : basename($rel);
            $titel = ($this->q === 'seiten' && $rel !== '') ? $this->seitentitel($abs) : null;

            $knoten = ['name' => $titel ?: $name, 'ordner' => basename($rel), 'path' => $rel, 'direkt' => $direkt,
                'total' => $direkt + array_sum(array_column($kinder, 'total')), 'kinder' => $kinder];
            // Bereich der Downloadseite: oeffentlich oder gesperrt
            if ($this->q === 'medien' && $rel !== '' && !str_contains($rel, '/')
                && ($zugang = $this->plugin()->bereichZugang($rel)) !== null) {
                $knoten['zugang'] = $zugang;
            }

            return $knoten;
        };
        $baum = $walk($root, '');
        $baum['quelle'] = $this->q;
        $baum['konvertierung'] = $this->plugin()->konvertierungInfo();
        $baum['hochladen'] = $this->plugin()->hochladenInfo();
        $baum['tags'] = $this->q === 'seiten' ? [] : $this->plugin()->tagVorschlaege($this->q);
        $baum['tag_oeffentlich'] = $this->q === 'medien' ? $this->plugin()->oeffentlichTag() : '';
        // Reiter der zusaetzlichen Ablagen, soweit die Person sie sehen darf
        $baum['ablagen'] = [];
        $user = $this->getUser($request);
        foreach ($this->plugin()->ablagen() as $id => $a) {
            if ($a['recht'] === '' || $this->isSuperAdmin($user) || $this->hasPermission($user, $a['recht'])) {
                $baum['ablagen'][] = ['id' => $id, 'titel' => $a['titel']];
            }
        }
        $baum['ablage'] = $this->ablage();

        return ApiResponse::create($baum);
    }

    /** GET …/dateien?ordner=…&rekursiv=1 — alle Dateien mit Eigenschaften (Bilder mit EXIF-Kurzfassung). */
    public function dateien(ServerRequestInterface $request): ResponseInterface
    {
        $this->start($request, false);
        $q = $request->getQueryParams();
        $abs = $this->plugin()->pfad((string) ($q['ordner'] ?? ''), $this->q);
        if (!$abs || !is_dir($abs)) {
            throw new NotFoundException('Ordner nicht gefunden.');
        }
        $rekursiv = !empty($q['rekursiv']);
        $dateien = [];
        $sammle = function (string $dir) use (&$sammle, &$dateien, $rekursiv): void {
            foreach (scandir($dir) ?: [] as $f) {
                if ($f[0] === '.') {
                    continue;
                }
                if (is_dir("$dir/$f")) {
                    if ($rekursiv && !$this->plugin()->ausgeblendet($f)) {
                        $sammle("$dir/$f");
                    }
                } elseif ($this->plugin()->istSichtbar($f, $this->q)) {
                    $dateien[] = "$dir/$f";
                }
            }
        };
        $sammle($abs);
        $out = [];
        $mitVerweisen = !empty($q['verweise']);
        foreach ($dateien as $f) {
            $out[] = $this->eintrag($f, $mitVerweisen);
        }

        return ApiResponse::create($out);
    }

    private function eintrag(string $f, bool $mitVerweisen = false): array
    {
        $typ = MediaorganizerPlugin::typ($f);
        $info = $typ === 'bild' ? (@getimagesize($f) ?: [0, 0]) : [0, 0];
        $meta = $this->sidecar($f);
        // titel/beschreibung (Medienseite) als Ersatz fuer title/caption
        $meta['title'] = $meta['title'] ?? $meta['titel'] ?? null;
        $meta['caption'] = $meta['caption'] ?? $meta['beschreibung'] ?? $meta['description'] ?? null;
        $exif = $typ === 'bild' ? Exif::zusammenfassung(Exif::zerlegen(Exif::tiffAusDatei($f))) : (object) [];
        $rel = $this->rel($f);
        $backup = dirname($f) . '/_original/' . basename($f);
        $verweise = ($mitVerweisen && !$this->ablage()) ? $this->plugin()->verweise()->anzahl($this->q, $rel) : null;
        $video = $typ === 'video' ? (array) ($meta['video'] ?? []) : [];
        if ($video) {
            $info = [(int) ($video['breite'] ?? 0), (int) ($video['hoehe'] ?? 0)];
        }

        return [
            'path' => $rel, 'ordner' => dirname($rel) === '.' ? '' : dirname($rel), 'file' => basename($f), 'typ' => $typ,
            'ext' => strtoupper(pathinfo($f, PATHINFO_EXTENSION)),
            'size' => filesize($f), 'mtime' => filemtime($f), 'added' => (int) ($meta['hinzugefuegt'] ?? filemtime($f)), 'width' => $info[0], 'height' => $info[1],
            'tags' => Tags::normalisieren($meta['tags'] ?? []),
            'title' => $meta['title'] ?? null, 'alt' => $meta['alt'] ?? null, 'caption' => $meta['caption'] ?? null,
            'exif' => $exif, 'backup' => is_file($backup), 'backupSize' => is_file($backup) ? filesize($backup) : null,
            'verweise' => $verweise, 'quelle' => $this->q,
            'dauer' => isset($video['dauer']) ? (float) $video['dauer'] : null, 'poster' => $typ === 'video' && is_file("$f.poster.jpg"),
        ];
    }

    /** GET …/vorschau?pfad=…&w=…&crop=1 — URL einer verkleinerten Kopie (wird bei Bedarf erzeugt). */
    public function vorschau(ServerRequestInterface $request): ResponseInterface
    {
        $this->start($request, false);
        $q = $request->getQueryParams();
        $this->bild((string) ($q['pfad'] ?? ''));
        $medium = $this->plugin()->medium((string) $q['pfad'], $this->q);
        if (!$medium) {
            throw new NotFoundException('Keine Vorschau fuer diese Datei.');
        }
        $w = max(64, min(2400, (int) ($q['w'] ?? 400)));
        if (!empty($q['crop'])) {
            $medium->cropZoom($w, (int) round($w * 0.75));
        } elseif ((int) $medium->get('width') > $w || (int) $medium->get('height') > $w) {
            $medium->cropResize($w, $w);
        }

        return ApiResponse::create(['url' => $medium->format('webp')->url()]);
    }

    /** GET …/exif?pfad=… — alle EXIF-Tags + Mediathek-Texte. */
    public function exif(ServerRequestInterface $request): ResponseInterface
    {
        $this->start($request, false);
        $abs = $this->bild((string) ($request->getQueryParams()['pfad'] ?? ''));
        $p = Exif::zerlegen(Exif::tiffAusDatei($abs));

        return ApiResponse::create(['eintrag' => $this->eintrag($abs), 'tags' => Exif::alle($p)]);
    }

    /** GET …/datei?pfad=… */
    public function datei(ServerRequestInterface $request): ResponseInterface
    {
        $this->start($request, false);
        $abs = $this->dateiPfad((string) ($request->getQueryParams()['pfad'] ?? ''));
        $mime = mime_content_type($abs) ?: 'application/octet-stream';
        // SVG (oft als text/plain erkannt) fuer die Vorschau per Blob korrekt auszeichnen
        if (preg_match('/\.svg$/i', $abs)) {
            $mime = 'image/svg+xml';
        }

        return $this->stream($abs, basename($abs), $mime);
    }

    /** Gepruefter Pfad eines Videos */
    private function video(string $rel): string
    {
        $abs = $this->dateiPfad($rel);
        if (!preg_match(MediaorganizerPlugin::VIDEO, $abs)) {
            throw new ValidationException("Kein Video: $rel");
        }

        return $abs;
    }

    /** GET …/strom?pfad=… — signierte Links zum Abspielen und Herunterladen eines Videos (einige Stunden gueltig) */
    public function strom(ServerRequestInterface $request): ResponseInterface
    {
        $this->start($request, false);
        $rel = $this->rel($this->video((string) ($request->getQueryParams()['pfad'] ?? '')));

        return ApiResponse::create(['url' => $this->plugin()->stromLink($this->q, $rel), 'download' => $this->plugin()->stromLink($this->q, $rel, true)]);
    }

    /** GET …/poster?pfad=… — Standbild eines Videos (<datei>.poster.jpg) */
    public function poster(ServerRequestInterface $request): ResponseInterface
    {
        $this->start($request, false);
        $bild = $this->video((string) ($request->getQueryParams()['pfad'] ?? '')) . '.poster.jpg';
        if (!is_file($bild)) {
            throw new NotFoundException('Kein Standbild.');
        }

        return new Response(200, ['Content-Type' => 'image/jpeg', 'Content-Length' => (string) filesize($bild),
            'Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff'], Stream::create(fopen($bild, 'rb')));
    }

    /**
     * POST …/video-info {pfad, dauer, breite, hoehe, poster} — Dauer, Bildgroesse und Standbild, die der Browser aus dem Video
     * gelesen hat (auf dem Server gibt es meist kein ffmpeg). poster = data:image/jpeg;base64,… (hoechstens 400 KB, 1280 px).
     */
    public function videoInfo(ServerRequestInterface $request): ResponseInterface
    {
        $this->start($request, true);
        $body = $this->getRequestBody($request);
        $abs = $this->video((string) ($body['pfad'] ?? ''));
        $dauer = (float) ($body['dauer'] ?? 0);
        $meta = $this->sidecar($abs);
        if ($dauer > 0 && $dauer < 86400) {
            $meta['video'] = ['dauer' => round($dauer, 2), 'breite' => max(0, min(16384, (int) ($body['breite'] ?? 0))), 'hoehe' => max(0, min(16384, (int) ($body['hoehe'] ?? 0)))];
            $this->schreibeSidecar($abs, $meta);
        }
        $poster = (string) ($body['poster'] ?? '');
        if (str_starts_with($poster, 'data:image/jpeg;base64,')) {
            $roh = (string) base64_decode(substr($poster, 23), true);
            $g = strlen($roh) > 100 && strlen($roh) <= 409600 ? @getimagesizefromstring($roh) : false;
            if (!$g || $g[2] !== IMAGETYPE_JPEG || $g[0] > 1280 || $g[1] > 1280) {
                throw new ValidationException('Standbild nicht brauchbar (JPEG bis 1280 px und 400 KB).');
            }
            file_put_contents("$abs.poster.jpg", $roh);
            @chmod("$abs.poster.jpg", 0644);
        }

        return ApiResponse::create($this->eintrag($abs));
    }

    /** GET …/zip?ordner=… (ganzer Ordner) oder POST …/zip {pfade: […]} (Auswahl) */
    public function zip(ServerRequestInterface $request): ResponseInterface
    {
        $this->start($request, false);
        $this->nichtInAblage();
        if ($request->getMethod() === 'POST') {
            $dateien = array_map(fn ($p) => $this->dateiPfad($p), $this->pfade($request));
            $tmp = $this->plugin()->zipAus($dateien, $this->root());
            if (!$tmp) {
                throw new ValidationException('ZIP ist auf diesem Server nicht verfuegbar.');
            }
            $label = 'auswahl-' . date('Ymd-His');
        } else {
            $ordner = (string) ($request->getQueryParams()['ordner'] ?? '');
            $tmp = $this->plugin()->ordnerZip($ordner, $this->q);
            if (!$tmp) {
                throw new NotFoundException('Ordner nicht gefunden.');
            }
            $label = trim(str_replace('/', '_', trim($ordner, '/'))) ?: 'alle';
        }
        $resp = $this->stream($tmp, $this->plugin()->zipPraefix() . "-$label.zip", 'application/zip');
        register_shutdown_function(static fn () => @unlink($tmp));

        return $resp;
    }

    /* ---------------- Ändern ---------------- */

    /**
     * POST …/meta {pfade: […], felder: {artist, copyright, description, datetime, title, alt, caption}}
     * Nur mitgeschickte Felder werden geändert; '' löscht das Feld.
     */
    public function meta(ServerRequestInterface $request): ResponseInterface
    {
        $this->start($request, true);
        $pfade = $this->pfade($request);
        $felder = (array) ($this->getRequestBody($request)['felder'] ?? []);
        $exifFelder = array_intersect_key($felder, Exif::EDITIERBAR);
        if ($exifFelder && $this->ablage()) {
            throw new ValidationException('EXIF-Felder gibt es in dieser Ablage nicht.');
        }
        $metaFelder = array_intersect_key($felder, array_flip(self::META_FELDER));
        // Tags: Liste in der .meta.yaml; bei mehreren Dateien auf Wunsch zu den vorhandenen hinzufuegen
        $tags = array_key_exists('tags', $felder) ? Tags::normalisieren($felder['tags'], $this->plugin()->tagVorschlaege($this->q)) : null;
        $tagsDazu = !empty($this->getRequestBody($request)['tags_hinzufuegen']);
        if (isset($exifFelder['datetime']) && $exifFelder['datetime'] !== ''
            && !preg_match('/^\d{4}:\d{2}:\d{2} \d{2}:\d{2}:\d{2}$/', (string) $exifFelder['datetime'])) {
            throw new ValidationException('Aufnahmedatum im Format JJJJ:MM:TT hh:mm:ss angeben.');
        }
        $ok = 0;
        $fehler = [];
        $namen = implode(', ', array_keys($felder));
        $j = $this->vorgang('texte', (count($pfade) === 1 ? basename($pfade[0]) : count($pfade) . ' Dateien') . ": $namen geändert");
        foreach ($pfade as $rel) {
            try {
                $abs = $this->dateiPfad($rel);
                if ($exifFelder) {
                    $j->sichern($abs);
                }
                if ($metaFelder || $tags !== null) {
                    $j->sichern("$abs.meta.yaml");
                }
                if ($exifFelder && !preg_match(self::BILD, $abs)) {
                    throw new \RuntimeException('EXIF nur bei Bildern');
                }
                if ($exifFelder) {
                    if (!Exif::schreibbar($abs)) {
                        throw new \RuntimeException('EXIF nur bei WebP und JPEG bearbeitbar');
                    }
                    $p = Exif::zerlegen(Exif::tiffAusDatei($abs));
                    foreach ($exifFelder as $k => $v) {
                        [$ifd, $tag] = Exif::EDITIERBAR[$k];
                        Exif::setzeText($p, $ifd, $tag, mb_substr((string) $v, 0, 500));
                    }
                    if (!Exif::schreiben($abs, Exif::bauen($p))) {
                        throw new \RuntimeException('EXIF konnte nicht geschrieben werden');
                    }
                }
                if ($metaFelder || $tags !== null) {
                    $meta = $this->sidecar($abs);
                    foreach ($metaFelder as $k => $v) {
                        $v = mb_substr(trim((string) $v), 0, 1000);
                        if ($v === '') {
                            unset($meta[$k]);
                        } else {
                            $meta[$k] = $v;
                        }
                    }
                    if ($tags !== null) {
                        $neu = $tagsDazu ? Tags::normalisieren(array_merge(Tags::normalisieren($meta['tags'] ?? []), $tags)) : $tags;
                        if ($neu) {
                            $meta['tags'] = $neu;
                        } else {
                            unset($meta['tags']);
                        }
                    }
                    $this->schreibeSidecar($abs, $meta);
                }
                $ok++;
            } catch (\Throwable $e) {
                $fehler[] = "$rel: " . $e->getMessage();
            }
        }

        $id = $j->abschliessen();

        return ApiResponse::create(['geaendert' => $ok, 'fehler' => $fehler, 'vorgang' => $id]);
    }

    /**
     * POST …/optimieren {pfade: […], max: 3000, qualitaet: 85}
     * Verkleinert auf max px (längste Kante) und komprimiert neu. Original -> _original/ (falls noch nicht da).
     * EXIF bleibt erhalten. Ohne Ersparnis bleibt die Datei unverändert.
     */
    public function optimieren(ServerRequestInterface $request): ResponseInterface
    {
        $this->start($request, true);
        $this->nichtInAblage();
        $pfade = $this->pfade($request);
        $body = $this->getRequestBody($request);
        $max = max(800, min(8000, (int) ($body['max'] ?? 3000)));
        $q = max(50, min(100, (int) ($body['qualitaet'] ?? 85)));
        @set_time_limit(300);
        $ergebnis = [];
        $j = $this->vorgang('optimieren', (count($pfade) === 1 ? basename($pfade[0]) : count($pfade) . ' Bilder') . " optimiert (max. $max px, Qualität $q)");
        foreach ($pfade as $rel) {
            try {
                $ergebnis[] = ['path' => $rel] + $this->optimiereEines($this->bild($rel), $max, $q, $j);
            } catch (\Throwable $e) {
                $ergebnis[] = ['path' => $rel, 'status' => 'fehler', 'meldung' => $e->getMessage()];
            }
        }
        $id = $j->abschliessen();
        $this->cacheUngueltig();

        return ApiResponse::create(array_map(fn ($e) => $e + ['vorgang' => $id], $ergebnis));
    }

    private function optimiereEines(string $abs, int $max, int $q, Journal $j): array
    {
        $info = @getimagesize($abs);
        if (!$info) {
            throw new \RuntimeException('kein lesbares Bild');
        }
        [$w, $h] = $info;
        $limit = $this->bytes((string) ini_get('memory_limit'));
        if ($limit > 0 && $w * $h * 10 > $limit - memory_get_usage()) {
            throw new \RuntimeException('zu gross für den Arbeitsspeicher des Servers');
        }
        $img = match ($info[2]) {
            IMAGETYPE_WEBP => imagecreatefromwebp($abs),
            IMAGETYPE_JPEG => imagecreatefromjpeg($abs),
            IMAGETYPE_PNG => imagecreatefrompng($abs),
            default => false,
        };
        if (!$img) {
            throw new \RuntimeException('Format nicht unterstützt');
        }
        $f = min(1, $max / max($w, $h));
        if ($f < 1) {
            $img = imagescale($img, (int) round($w * $f), (int) round($h * $f), IMG_BICUBIC);
        }
        imagealphablending($img, false);
        imagesavealpha($img, true);
        $tmp = $abs . '.tmp-opt';
        // Zielformat: bei aktiver Konvertierung das eingestellte, sonst das bisherige
        $quelle = strtolower(pathinfo($abs, PATHINFO_EXTENSION));
        $format = $this->plugin()->konvertierungAktiv() ? $this->plugin()->konverter()->ziel()
            : ($quelle === 'jpeg' ? 'jpg' : $quelle);
        if ($format === 'gif' || !Konverter::verfuegbar($format === 'png' ? 'webp' : $format) && $format !== 'png') {
            $format = 'webp';
        }
        $ziel = preg_replace('/\.(jpe?g|png|gif|webp|avif)$/i', '.' . $format, $abs);
        $ok = match ($format) {
            'jpg' => imagejpeg($img, $tmp, $q),
            'png' => imagepng($img, $tmp, 9),
            'avif' => imageavif($img, $tmp, $q),
            default => imagewebp($img, $tmp, $q),
        };
        if (!$ok) {
            @unlink($tmp);
            throw new \RuntimeException('Speichern fehlgeschlagen');
        }
        $alt = filesize($abs);
        $neu = filesize($tmp);
        // Ohne Verkleinern nur speichern, wenn es sich lohnt (jedes Neukomprimieren kostet etwas Qualität)
        if ($f >= 1 && $neu >= $alt * 0.9) {
            @unlink($tmp);

            return ['status' => 'unveraendert', 'vorher' => $alt, 'nachher' => $alt, 'meldung' => 'weniger als 10 % Ersparnis'];
        }
        // EXIF übernehmen (Pixelmasse anpassen)
        $p = Exif::zerlegen(Exif::tiffAusDatei($abs));
        if ($p['ifd0'] || $p['exif'] || $p['gps']) {
            $nw = imagesx($img);
            $nh = imagesy($img);
            $p['exif'][0xA002] = [4, 1, pack($p['le'] ? 'V' : 'N', $nw)];
            $p['exif'][0xA003] = [4, 1, pack($p['le'] ? 'V' : 'N', $nh)];
            if (Exif::schreibbar($ziel)) {
                Exif::schreiben($tmp, Exif::bauen($p));
            }
            $neu = filesize($tmp);
        }
        $j->sichern($abs);
        $j->sichern($ziel);
        // Mediathek: Original zusaetzlich unter _original (nur einmal). Seitenordner:
        // nur Verlauf (ein _original-Ordner wuerde dort als Unterseite erscheinen).
        if ($this->q === 'medien') {
            $bdir = dirname($abs) . '/_original';
            if (!is_dir($bdir)) {
                mkdir($bdir, 0755);
            }
            $backup = $bdir . '/' . basename($abs);
            if (!is_file($backup)) {
                $j->sichern($backup);
                copy($abs, $backup);
                @chmod($backup, 0644);
            }
        }
        @chmod($tmp, 0644);
        rename($tmp, $ziel);
        $verweise = 0;
        if ($ziel !== $abs) {
            if (is_file("$abs.meta.yaml")) {
                $j->sichern("$abs.meta.yaml");
                $j->sichern("$ziel.meta.yaml");
                rename("$abs.meta.yaml", "$ziel.meta.yaml");
            }
            unlink($abs);
            $verweise = $this->plugin()->verweise()->ersetze($this->q, $this->rel($abs), $this->rel($ziel), $j);
        }
        $this->kopienLoeschen($ziel);

        return ['status' => 'optimiert', 'vorher' => $alt, 'nachher' => $neu,
            'breite' => imagesx($img), 'hoehe' => imagesy($img), 'verweise' => $verweise];
    }

    /** POST …/konvertieren {pfade: […]} — ins eingestellte Zielformat umwandeln (auch wenn die automatische Konvertierung aus ist). */
    public function konvertieren(ServerRequestInterface $request): ResponseInterface
    {
        $this->start($request, true);
        $this->nichtInAblage();
        $konverter = $this->plugin()->konverter();
        @set_time_limit(300);
        $ergebnis = [];
        $pfade = $this->pfade($request);
        $j = $this->vorgang('konvertieren', (count($pfade) === 1 ? basename($pfade[0]) : count($pfade) . ' Bilder') . ' in ' . strtoupper($konverter->ziel()) . ' umgewandelt');
        foreach ($pfade as $rel) {
            try {
                $r = $this->plugin()->konvertiere($this->bild($rel), $this->q, $j, $konverter);
                $ergebnis[] = ['path' => $rel, 'status' => $r['status'], 'meldung' => $r['meldung'], 'neu' => $this->rel($r['datei']), 'verweise' => $r['verweise']];
            } catch (\Throwable $e) {
                $ergebnis[] = ['path' => $rel, 'status' => 'fehler', 'meldung' => $e->getMessage()];
            }
        }
        $id = $j->abschliessen();
        $this->cacheUngueltig();

        return ApiResponse::create(array_map(fn ($e) => $e + ['vorgang' => $id], $ergebnis));
    }

    /** POST …/wiederherstellen {pfade: […]} — Original aus _original/ zurückholen. */
    public function wiederherstellen(ServerRequestInterface $request): ResponseInterface
    {
        $this->start($request, true);
        $this->nichtInAblage();
        $ergebnis = [];
        $pfade = $this->pfade($request);
        $j = $this->vorgang('wiederherstellen', (count($pfade) === 1 ? basename($pfade[0]) : count($pfade) . ' Bilder') . ': Original aus _original zurückgeholt');
        foreach ($pfade as $rel) {
            try {
                $abs = $this->bild($rel);
                $backup = dirname($abs) . '/_original/' . basename($abs);
                $j->sichern($abs);
                $j->sichern($backup);
                if (!is_file($backup)) {
                    throw new \RuntimeException('kein Original gesichert');
                }
                $info = @getimagesize($backup);
                if ($info && $info[0] * $info[1] > self::MAX_PIXEL) {
                    throw new \RuntimeException('Original über 25 MP, kann nicht angezeigt werden (bleibt in _original)');
                }
                rename($backup, $abs);
                $this->kopienLoeschen($abs);
                $ergebnis[] = ['path' => $rel, 'status' => 'wiederhergestellt'];
            } catch (\Throwable $e) {
                $ergebnis[] = ['path' => $rel, 'status' => 'fehler', 'meldung' => $e->getMessage()];
            }
        }
        $id = $j->abschliessen();
        $this->cacheUngueltig();

        return ApiResponse::create(array_map(fn ($e) => $e + ['vorgang' => $id], $ergebnis));
    }

    /* ---------------- Organisieren ---------------- */

    /** GET …/verweise?pfad=… — wo wird die Datei verwendet (Seiten, Konfiguration) */
    public function verweise(ServerRequestInterface $request): ResponseInterface
    {
        $this->start($request, false);
        $rel = (string) ($request->getQueryParams()['pfad'] ?? '');
        $this->dateiPfad($rel);
        if ($this->ablage()) {
            return ApiResponse::create([]);
        }

        return ApiResponse::create($this->plugin()->verweise()->finde($this->q, $rel));
    }

    /** POST …/umbenennen {pfad, name} — neuer Dateiname (gleicher Ordner), Verweise werden nachgefuehrt */
    public function umbenennen(ServerRequestInterface $request): ResponseInterface
    {
        $this->start($request, true);
        $body = $this->getRequestBody($request);
        $abs = $this->dateiPfad((string) ($body['pfad'] ?? ''));
        $name = trim((string) ($body['name'] ?? ''));
        $alteEndung = strtolower(pathinfo($abs, PATHINFO_EXTENSION));
        if ($name === '' || $name !== basename($name) || $name[0] === '.' || preg_match('~[\\\\/:*?"<>|\x00-\x1f]~', $name)) {
            throw new ValidationException('Ungültiger Dateiname.');
        }
        if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== $alteEndung) {
            throw new ValidationException('Die Endung bleibt gleich (.' . $alteEndung . '). Für ein anderes Format «Umwandeln» verwenden.');
        }
        $ziel = dirname($abs) . '/' . $name;
        if ($ziel === $abs) {
            return ApiResponse::create(['neu' => $this->rel($abs), 'verweise' => 0, 'vorgang' => null]);
        }
        if (file_exists($ziel)) {
            throw new ValidationException("«$name» gibt es in diesem Ordner schon.");
        }
        if ($this->ablage()) {
            $this->verschiebeMitBeilagen($abs, $ziel);

            return ApiResponse::create(['neu' => $this->rel($ziel), 'verweise' => 0, 'vorgang' => null]);
        }
        $j = $this->vorgang('umbenennen', basename($abs) . " → $name");
        foreach ([$abs, $ziel, "$abs.meta.yaml", "$ziel.meta.yaml", dirname($abs) . '/media_order.yaml'] as $f) {
            $j->sichern($f);
        }
        rename($abs, $ziel);
        if (is_file("$abs.meta.yaml")) {
            rename("$abs.meta.yaml", "$ziel.meta.yaml");
        }
        // Originalsicherung mitnehmen, damit «Original zurueck» weiter geht (nie eine vorhandene ueberschreiben)
        $original = dirname($abs) . '/_original/' . basename($abs);
        $zielOriginal = dirname($abs) . '/_original/' . $name;
        if ($this->q === 'medien' && is_file($original) && !file_exists($zielOriginal)) {
            $j->sichern($original);
            $j->sichern($zielOriginal);
            rename($original, $zielOriginal);
        }
        $order = dirname($abs) . '/media_order.yaml';
        if (is_file($order)) {
            $d = Yaml::parse((string) file_get_contents($order)) ?: [];
            if (isset($d['media_order']) && is_array($d['media_order'])) {
                $d['media_order'] = array_map(fn ($n) => $n === basename($abs) ? $name : $n, $d['media_order']);
                file_put_contents($order, Yaml::dump($d, 99, 2));
            }
        }
        $verweise = $this->plugin()->verweise()->ersetze($this->q, $this->rel($abs), $this->rel($ziel), $j);
        $this->kopienLoeschen($abs);
        $id = $j->abschliessen();
        $this->cacheUngueltig();

        return ApiResponse::create(['neu' => $this->rel($ziel), 'verweise' => $verweise, 'vorgang' => $id]);
    }

    /** POST …/papierkorb {pfade} — Dateien entfernen (gesichert, im Verlauf rueckgaengig zu machen) */
    public function papierkorb(ServerRequestInterface $request): ResponseInterface
    {
        $this->start($request, true);
        $pfade = $this->pfade($request);
        $ok = 0;
        $fehler = [];
        if ($this->ablage()) {
            $stempel = date('Ymd-His');
            foreach ($pfade as $rel) {
                try {
                    $this->inPapierkorb($this->dateiPfad($rel), $stempel);
                    $ok++;
                } catch (\Throwable $e) {
                    $fehler[] = basename($rel) . ': ' . $e->getMessage();
                }
            }

            return ApiResponse::create(['entfernt' => $ok, 'fehler' => $fehler, 'vorgang' => null]);
        }
        $j = $this->vorgang('papierkorb', (count($pfade) === 1 ? basename($pfade[0]) : count($pfade) . ' Dateien') . ' in den Papierkorb gelegt');
        foreach ($pfade as $rel) {
            try {
                $abs = $this->dateiPfad($rel);
                $j->sichern($abs);
                $j->sichern("$abs.meta.yaml");
                unlink($abs);
                @unlink("$abs.meta.yaml");
                $this->kopienLoeschen($abs);
                $ok++;
            } catch (\Throwable $e) {
                $fehler[] = "$rel: " . $e->getMessage();
            }
        }
        $id = $j->abschliessen();
        $this->cacheUngueltig();

        return ApiResponse::create(['entfernt' => $ok, 'fehler' => $fehler, 'vorgang' => $id]);
    }

    /** POST …/ordner {ordner, name} — neuen Ordner in der Mediathek anlegen */
    public function ordner(ServerRequestInterface $request): ResponseInterface
    {
        $this->start($request, true);
        $body = $this->getRequestBody($request);
        $eltern = $this->medienOrdner((string) ($body['ordner'] ?? ''));
        $name = $this->ordnerName((string) ($body['name'] ?? ''));
        $ziel = $eltern . '/' . $name;
        if (file_exists($ziel)) {
            throw new ValidationException("«$name» gibt es hier schon.");
        }
        if (!is_writable($eltern) || !mkdir($ziel, 0755)) {
            throw new ValidationException('In diesem Ordner darf der Server nicht schreiben.');
        }
        $this->cacheUngueltig();

        return ApiResponse::create(['ordner' => $this->rel($ziel)]);
    }

    /**
     * POST …/verschieben {pfade, ziel} — Dateien in einen anderen Ordner der Mediathek. Bildtexte (.meta.yaml), die
     * Originalsicherung (_original) und die Reihenfolge gehen mit, Verweise in Seiten und Konfiguration werden
     * angepasst; alles steht im Verlauf und lässt sich rückgängig machen.
     */
    public function verschieben(ServerRequestInterface $request): ResponseInterface
    {
        $this->start($request, true);
        $zielDir = $this->medienOrdner((string) ($this->getRequestBody($request)['ziel'] ?? ''));
        if (!is_writable($zielDir)) {
            throw new ValidationException('In diesen Ordner darf der Server nicht schreiben.');
        }
        $zielRel = $this->rel($zielDir);
        $pfade = $this->pfade($request);
        if ($this->ablage()) {
            $neu = [];
            $fehler = [];
            foreach ($pfade as $rel) {
                try {
                    $abs = $this->dateiPfad($rel);
                    if (dirname($abs) !== $zielDir) {
                        $this->verschiebeMitBeilagen($abs, $zielDir . '/' . basename($abs));
                        $neu[] = $this->rel($zielDir . '/' . basename($abs));
                    }
                } catch (\Throwable $e) {
                    $fehler[] = basename($rel) . ': ' . $e->getMessage();
                }
            }

            return ApiResponse::create(['verschoben' => count($neu), 'neu' => $neu, 'ziel' => $zielRel, 'verweise' => 0, 'fehler' => $fehler, 'vorgang' => null]);
        }
        $j = $this->vorgang('verschieben', (count($pfade) === 1 ? basename($pfade[0]) : count($pfade) . ' Dateien') . ' verschoben nach ' . ($zielRel ?: 'Mediathek'));
        $neu = [];
        $fehler = [];
        $verweise = 0;
        foreach ($pfade as $rel) {
            try {
                $abs = $this->dateiPfad($rel);
                if (dirname($abs) === $zielDir) {
                    continue;
                }
                $name = basename($abs);
                $ziel = "$zielDir/$name";
                $original = dirname($abs) . "/_original/$name";
                $zielOriginal = "$zielDir/_original/$name";
                if (file_exists($ziel) || (is_file($original) && file_exists($zielOriginal))) {
                    throw new \RuntimeException('gibt es im Zielordner schon (zuerst umbenennen)');
                }
                foreach ([$abs, $ziel, "$abs.meta.yaml", "$ziel.meta.yaml", dirname($abs) . '/media_order.yaml', "$zielDir/media_order.yaml"] as $f) {
                    $j->sichern($f);
                }
                if (!rename($abs, $ziel)) {
                    throw new \RuntimeException('Verschieben fehlgeschlagen');
                }
                if (is_file("$abs.meta.yaml")) {
                    rename("$abs.meta.yaml", "$ziel.meta.yaml");
                }
                if (is_file($original)) {
                    if (!is_dir("$zielDir/_original")) {
                        mkdir("$zielDir/_original", 0755);
                    }
                    $j->sichern($original);
                    $j->sichern($zielOriginal);
                    rename($original, $zielOriginal);
                }
                $this->reihenfolge(dirname($abs), fn (array $o) => array_values(array_diff($o, [$name])));
                $this->reihenfolge($zielDir, fn (array $o) => array_values(array_unique([...$o, $name])));
                $verweise += $this->plugin()->verweise()->ersetze($this->q, $this->rel($abs), $this->rel($ziel), $j);
                $this->kopienLoeschen($abs);
                $neu[] = $this->rel($ziel);
            } catch (\Throwable $e) {
                $fehler[] = basename($rel) . ': ' . $e->getMessage();
            }
        }
        $id = $j->abschliessen();
        $this->cacheUngueltig();

        return ApiResponse::create(['verschoben' => count($neu), 'neu' => $neu, 'ziel' => $zielRel, 'verweise' => $verweise, 'fehler' => $fehler, 'vorgang' => $id]);
    }

    /** POST …/ordner-umbenennen {ordner, name} — Ordner umbenennen; Verweise auf ihn und seine Dateien gehen mit. */
    public function ordnerUmbenennen(ServerRequestInterface $request): ResponseInterface
    {
        $this->start($request, true);
        $body = $this->getRequestBody($request);
        $alt = $this->aenderbarerOrdner((string) ($body['ordner'] ?? ''));
        $name = $this->ordnerName((string) ($body['name'] ?? ''));
        $neu = dirname($alt) . '/' . $name;
        $altRel = $this->rel($alt);
        if ($neu === $alt) {
            return ApiResponse::create(['ordner' => $altRel, 'verweise' => 0, 'vorgang' => null]);
        }
        if (file_exists($neu)) {
            throw new ValidationException("«$name» gibt es hier schon.");
        }
        if ($this->ablage()) {
            if (!rename($alt, $neu)) {
                throw new ValidationException('Der Ordner liess sich nicht umbenennen.');
            }

            return ApiResponse::create(['ordner' => $this->rel($neu), 'verweise' => 0, 'vorgang' => null]);
        }
        if (!str_contains($altRel, '/') && $this->plugin()->bereichZugang($name) !== null) {
            throw new ValidationException("«$name» ist ein Bereich der Downloadseite.");
        }
        $neuRel = $this->rel($neu);
        $j = $this->vorgang('ordner-umbenennen', "Ordner $altRel → $name");
        try {
            $j->ordnerUmbenennen($alt, $neu);
        } catch (\RuntimeException $e) {
            $j->verwerfen();
            throw new ValidationException($e->getMessage());
        }
        $verweise = $this->plugin()->verweise()->ersetzeOrdner($altRel, $neuRel, $j);
        $id = $j->abschliessen();
        $this->cacheUngueltig();

        return ApiResponse::create(['ordner' => $neuRel, 'verweise' => $verweise, 'vorgang' => $id]);
    }

    /**
     * POST …/ordner-loeschen {ordner, pruefen} — Ordner samt Inhalt in den Papierkorb (im Verlauf zurueckzuholen).
     * Mit pruefen=true nur zaehlen: Dateien, Groesse, Verwendungen.
     */
    public function ordnerLoeschen(ServerRequestInterface $request): ResponseInterface
    {
        $this->start($request, true);
        $body = $this->getRequestBody($request);
        $dir = $this->aenderbarerOrdner((string) ($body['ordner'] ?? ''));
        $rel = $this->rel($dir);
        $dateien = [];
        $ordner = [];
        $bytes = 0;
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            if ($f->isLink()) {
                throw new ValidationException('Der Ordner enthält Verknüpfungen (Symlinks) und wird nicht gelöscht.');
            }
            if ($f->isDir()) {
                $ordner[] = $f->getPathname();
            } else {
                $dateien[] = $f->getPathname();
                $bytes += $f->getSize();
            }
        }
        $ordner[] = $dir;
        $sichtbar = count(array_filter($dateien, fn ($f) => !str_contains($f, '/_original/') && $this->plugin()->istSichtbar(basename($f), 'medien')));
        if (!empty($body['pruefen'])) {
            return ApiResponse::create(['dateien' => $sichtbar, 'bytes' => $bytes, 'verwendet' => $this->ablage() ? 0 : $this->plugin()->verweise()->ordnerAnzahl($rel)]);
        }
        if ($this->ablage()) {
            try {
                $this->inPapierkorb($dir, date('Ymd-His'));
            } catch (\RuntimeException $e) {
                throw new ValidationException('Der Ordner ' . $e->getMessage() . '.');
            }

            return ApiResponse::create(['entfernt' => $sichtbar, 'vorgang' => null]);
        }
        $max = (int) $this->plugin()->cfg('verlauf.max_mb', 1000);
        if ($max > 0 && $bytes > $max * 1048576) {
            throw new ValidationException("Der Ordner ist grösser als der Verlauf fassen kann ($max MB). Bitte in Teilen löschen.");
        }
        $j = $this->vorgang('papierkorb', "Ordner $rel ($sichtbar " . ($sichtbar === 1 ? 'Datei' : 'Dateien') . ') in den Papierkorb gelegt');
        try {
            foreach ($dateien as $f) {
                $j->sichern($f);
            }
            foreach ($dateien as $f) {
                if (!unlink($f)) {
                    throw new \RuntimeException('Löschen fehlgeschlagen: ' . basename($f));
                }
                $this->kopienLoeschen($f);
            }
            foreach ($ordner as $o) {
                $j->ordnerEntfernen($o);
            }
        } catch (\RuntimeException $e) {
            $j->abschliessen();
            throw new ValidationException($e->getMessage() . ' – Bereits Gelöschtes lässt sich im Verlauf zurückholen.');
        }
        $id = $j->abschliessen();
        $this->cacheUngueltig();

        return ApiResponse::create(['entfernt' => $sichtbar, 'vorgang' => $id]);
    }

    /** Ordner, der umbenannt oder geloescht werden darf: nicht die Mediathek selbst, kein Bereich der Downloadseite. */
    private function aenderbarerOrdner(string $rel): string
    {
        $abs = $this->medienOrdner($rel);
        $rel = $this->rel($abs);
        if ($rel === '') {
            throw new ValidationException('Die Mediathek selbst lässt sich nicht ändern.');
        }
        if ($this->q === 'medien' && !str_contains($rel, '/') && $this->plugin()->bereichZugang($rel) !== null) {
            throw new ValidationException("«$rel» ist ein Bereich der Downloadseite; zuerst in den Einstellungen ändern.");
        }
        if (!is_writable(dirname($abs)) || !is_writable($abs)) {
            throw new ValidationException('Der Server darf diesen Ordner nicht ändern.');
        }

        return $abs;
    }

    private function ordnerName(string $name): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100 || $name[0] === '.' || preg_match('~[\\\\/:*?"<>|\x00-\x1f]~', $name)
            || $this->plugin()->ausgeblendet($name)) {
            throw new ValidationException('Ungültiger Ordnername.');
        }

        return $name;
    }

    /** Vorhandener, sichtbarer Ordner der Mediathek (nicht in Seitenordnern) -> absoluter Pfad. */
    private function medienOrdner(string $rel): string
    {
        if ($this->q === 'seiten') {
            throw new ValidationException('Das geht nur in der Mediathek.');
        }
        $rel = trim(str_replace('\\', '/', $rel), '/');
        $abs = $this->plugin()->pfad($rel, $this->q);
        $segmente = $rel === '' ? [] : explode('/', $rel);
        if (!$abs || !is_dir($abs) || array_filter($segmente, fn ($s) => $s === '' || $s[0] === '.' || $this->plugin()->ausgeblendet($s))) {
            throw new ValidationException('Diesen Ordner gibt es nicht.');
        }

        return $abs;
    }

    /** media_order.yaml eines Ordners anpassen, falls es eine gibt. */
    private function reihenfolge(string $dir, callable $aendern): void
    {
        $datei = "$dir/media_order.yaml";
        if (!is_file($datei)) {
            return;
        }
        $d = Yaml::parse((string) file_get_contents($datei)) ?: [];
        if (isset($d['media_order']) && is_array($d['media_order'])) {
            $d['media_order'] = $aendern($d['media_order']);
            file_put_contents($datei, Yaml::dump($d, 99, 2));
        }
    }

    /** POST …/kopieren {pfade, ziel} — Seitenmedien in einen Mediathek-Ordner kopieren (Originale bleiben) */
    public function kopieren(ServerRequestInterface $request): ResponseInterface
    {
        $this->start($request, true);
        $this->nichtInAblage();
        $this->requirePermission($request, 'api.media.write');
        $body = $this->getRequestBody($request);
        $zielRel = trim(str_replace('\\', '/', (string) ($body['ziel'] ?? '')), '/');
        if ($zielRel === '' || str_contains($zielRel, '..') || preg_match('/(^|\/)\./', $zielRel)) {
            throw new ValidationException('Bitte einen Zielordner in der Mediathek angeben.');
        }
        $medienRoot = $this->plugin()->root('medien');
        $zielDir = $medienRoot . '/' . $zielRel;
        $pfade = $this->pfade($request);
        $j = $this->vorgang('kopieren', (count($pfade) === 1 ? basename($pfade[0]) : count($pfade) . ' Dateien') . " in die Mediathek kopiert ($zielRel)");
        if (!is_dir($zielDir)) {
            mkdir($zielDir, 0755, true);
        }
        $ok = 0;
        $fehler = [];
        foreach ($pfade as $rel) {
            try {
                $abs = $this->dateiPfad($rel);
                $base = pathinfo($abs, PATHINFO_FILENAME);
                $ext = pathinfo($abs, PATHINFO_EXTENSION);
                $name = basename($abs);
                for ($i = 2; file_exists("$zielDir/$name"); $i++) {
                    $name = "$base-$i.$ext";
                }
                $j->sichern("$zielDir/$name");
                copy($abs, "$zielDir/$name");
                @chmod("$zielDir/$name", 0644);
                if (is_file("$abs.meta.yaml")) {
                    $j->sichern("$zielDir/$name.meta.yaml");
                    copy("$abs.meta.yaml", "$zielDir/$name.meta.yaml");
                }
                $ok++;
            } catch (\Throwable $e) {
                $fehler[] = "$rel: " . $e->getMessage();
            }
        }
        $id = $j->abschliessen();

        return ApiResponse::create(['kopiert' => $ok, 'fehler' => $fehler, 'vorgang' => $id, 'ziel' => $zielRel]);
    }

    /**
     * POST …/hochladen (multipart: dateien[], ordner, quelle) — Dateien in einen Mediathek-Ordner hochladen.
     * Ein Vorgang im Verlauf (Rueckgaengig entfernt die Dateien wieder); Bilder werden wie sonst
     * umgewandelt (konvertierung.aktiv), ausser in Bereichen der Downloadseite.
     */
    public function hochladen(ServerRequestInterface $request): ResponseInterface
    {
        $this->start($request, true);
        if ($this->q !== 'medien') {
            throw new ValidationException('Hochladen geht nur in die Mediathek.');
        }
        $q = $request->getQueryParams();
        $body = $this->getRequestBody($request);
        $ordner = trim(str_replace('\\', '/', (string) ($q['ordner'] ?? $body['ordner'] ?? '')), '/');
        $zielDir = $this->plugin()->pfad($ordner, 'medien');
        $segmente = $ordner === '' ? [] : explode('/', $ordner);
        if (!$zielDir || !is_dir($zielDir) || array_filter($segmente, fn ($s) => $s[0] === '.' || $this->plugin()->ausgeblendet($s))) {
            throw new ValidationException('Dieser Ordner ist nicht zum Hochladen geeignet.');
        }
        if (!is_writable($zielDir)) {
            throw new ValidationException('In diesen Ordner darf der Server nicht schreiben.');
        }
        $dateien = $this->hochgeladene($request->getUploadedFiles());
        if (!$dateien) {
            $max = $this->plugin()->hochladenInfo()['max_gesamt'];
            $len = (int) ($request->getServerParams()['CONTENT_LENGTH'] ?? 0);
            throw new ValidationException($len > $max && $max > 0
                ? 'Die Dateien sind zusammen zu gross (Grenze des Servers: ' . $this->mb($max) . ').'
                : 'Keine Dateien empfangen.');
        }
        $k = $this->plugin()->konverter();
        $umwandeln = $this->plugin()->konvertierungAktiv() && \Grav\Plugin\Mediaorganizer\Konverter::verfuegbar($k->ziel())
            && ($this->plugin()->cfg('medienseite.konvertieren', false) || $this->plugin()->bereichZugang($ordner) === null);

        $j = $this->vorgang('hochladen', 'Hochladen: ' . (count($dateien) === 1 ? ($dateien[0]->getClientFilename() ?: 'Datei') : count($dateien) . ' Dateien') . ($ordner !== '' ? " ($ordner)" : ''));
        $ok = [];
        $fehler = [];
        foreach ($dateien as $f) {
            $orig = (string) $f->getClientFilename();
            try {
                $ok[] = $this->hochgeladeneSpeichern($f, $zielDir, $j, $umwandeln ? $k : null);
            } catch (\Throwable $e) {
                $fehler[] = ['name' => $orig, 'meldung' => $e->getMessage()];
            }
        }
        $id = $j->abschliessen();
        $this->cacheUngueltig();

        return ApiResponse::create(['hochgeladen' => $ok, 'fehler' => $fehler, 'vorgang' => $id, 'ordner' => $ordner]);
    }

    /** @return \Psr\Http\Message\UploadedFileInterface[] alle Dateien aus der verschachtelten Liste (leere Felder inbegriffen) */
    private function hochgeladene(array $liste): array
    {
        $r = [];
        foreach ($liste as $f) {
            if ($f instanceof \Psr\Http\Message\UploadedFileInterface) {
                if ($f->getError() !== UPLOAD_ERR_NO_FILE) {
                    $r[] = $f;
                }
            } elseif (is_array($f)) {
                $r = array_merge($r, $this->hochgeladene($f));
            }
        }

        return $r;
    }

    private function mb(int $bytes): string
    {
        return $bytes >= 1048576 ? round($bytes / 1048576, 1) . ' MB' : round($bytes / 1024) . ' KB';
    }

    /** Eine hochgeladene Datei pruefen, unter bereinigtem und freiem Namen speichern, ggf. umwandeln. */
    private function hochgeladeneSpeichern(\Psr\Http\Message\UploadedFileInterface $f, string $dir, Journal $j, ?Konverter $k): array
    {
        $orig = (string) $f->getClientFilename();
        $fehler = match ($f->getError()) {
            UPLOAD_ERR_OK => null,
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Datei ist zu gross (Grenze des Servers: ' . $this->mb($this->plugin()->hochladenInfo()['max_datei']) . ').',
            UPLOAD_ERR_PARTIAL => 'Die Übertragung wurde unterbrochen.',
            UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE => 'Der Server konnte die Datei nicht zwischenspeichern.',
            default => 'Hochladen fehlgeschlagen.',
        };
        if ($fehler) {
            throw new ValidationException($fehler);
        }
        $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
        if (!in_array($ext, MediaorganizerPlugin::UPLOAD_ERLAUBT, true)) {
            throw new ValidationException($ext === '' ? 'Dateityp nicht erkannt (Endung fehlt).' : 'Dateityp .' . $ext . ' ist nicht erlaubt.');
        }
        $name = $this->dateiname(pathinfo($orig, PATHINFO_FILENAME));
        $stream = $f->getStream();
        $kopf = (string) $stream->read(2048);
        $stream->rewind();
        if (preg_match(self::BILD, ".$ext") && !$this->bildKopf($ext, $kopf)) {
            throw new ValidationException('Die Datei ist kein gültiges Bild (' . strtoupper($ext) . ').');
        }
        if ($ext === 'pdf' && !str_contains($kopf, '%PDF-')) {
            throw new ValidationException('Die Datei ist kein gültiges PDF.');
        }
        if ($ext === 'svg') {
            $svg = (string) $stream->getContents();
            $stream->rewind();
            if (preg_match('/<\s*(script|foreignObject|iframe|embed|object)\b|\son[a-z]+\s*=|javascript:|<\?(php|=)/i', $svg)) {
                throw new ValidationException('Das SVG enthält aktive Inhalte (Skript) und wird nicht angenommen.');
            }
        }
        // Freier Name: -2, -3 …; bei Umwandlung darf auch der Name im Zielformat nicht vergeben sein
        $zielExt = ($k && $k->betrifft("x.$ext")) ? $k->ziel() : null;
        $final = "$name.$ext";
        for ($i = 2; file_exists("$dir/$final") || ($zielExt && file_exists("$dir/" . pathinfo($final, PATHINFO_FILENAME) . ".$zielExt")); $i++) {
            $final = "$name-$i.$ext";
        }
        $abs = "$dir/$final";
        $j->sichern($abs);
        $f->moveTo($abs);
        @chmod($abs, 0644);
        $r = ['name' => $orig, 'datei' => $final, 'status' => 'hochgeladen', 'meldung' => ''];
        if ($k && $k->betrifft($final)) {
            try {
                $u = $this->plugin()->konvertiere($abs, 'medien', $j, $k);
                if ($u['status'] === 'umgewandelt') {
                    $r['datei'] = basename($u['datei']);
                    $r['status'] = 'umgewandelt';
                } elseif ($u['status'] === 'fehler') {
                    $r['meldung'] = 'Hochgeladen, aber nicht umgewandelt: ' . $u['meldung'];
                }
            } catch (\Throwable $e) {
                $r['meldung'] = 'Hochgeladen, aber nicht umgewandelt: ' . $e->getMessage();
            }
        }
        $r['path'] = $this->rel(dirname($abs) . '/' . $r['datei']);
        // Zeitpunkt des Hinzufuegens festhalten (Sortierung «Zuletzt hinzugefuegt»); bleibt beim Umbenennen/Umwandeln erhalten
        $endgueltig = dirname($abs) . '/' . $r['datei'];
        $j->sichern("$endgueltig.meta.yaml");
        $this->schreibeSidecar($endgueltig, ['hinzugefuegt' => time()] + $this->sidecar($endgueltig));

        return $r;
    }

    /** Stimmt der Anfang der Datei mit dem Bildformat der Endung ueberein? */
    private function bildKopf(string $ext, string $kopf): bool
    {
        return match ($ext) {
            'jpg', 'jpeg' => str_starts_with($kopf, "\xFF\xD8\xFF"),
            'png' => str_starts_with($kopf, "\x89PNG"),
            'gif' => str_starts_with($kopf, 'GIF8'),
            'webp' => str_starts_with($kopf, 'RIFF') && substr($kopf, 8, 4) === 'WEBP',
            'avif' => substr($kopf, 4, 4) === 'ftyp',
            default => true,
        };
    }

    /** Dateiname ohne Pfad, Umlaute und Sonderzeichen; Punkte im Namen werden zu Bindestrichen (kein «x.php.jpg»). */
    private function dateiname(string $s): string
    {
        $s = strtr($s, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue', 'ß' => 'ss', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'à' => 'a', 'â' => 'a', 'ç' => 'c', 'ô' => 'o', 'î' => 'i', 'û' => 'u']);
        $s = preg_replace('/[^A-Za-z0-9_-]+/', '-', $s);
        $s = trim(preg_replace('/-+/', '-', $s), '-_');

        return substr($s !== '' ? $s : 'datei', 0, 80);
    }

    /* ---------------- Verlauf ---------------- */

    /** GET …/verlauf — alle Vorgaenge, neueste zuerst */
    public function verlauf(ServerRequestInterface $request): ResponseInterface
    {
        $this->start($request, false);

        return ApiResponse::create(Journal::liste($this->plugin()->verlaufBasis()));
    }

    /** POST …/rueckgaengig {id, erzwingen} — Vorgang rueckgaengig machen */
    public function rueckgaengig(ServerRequestInterface $request): ResponseInterface
    {
        $this->start($request, true);
        $body = $this->getRequestBody($request);
        $id = (string) ($body['id'] ?? '');
        // Vorgaenge in Seitenordnern brauchen Seiten-Schreibrechte
        foreach (Journal::liste($this->plugin()->verlaufBasis(), 100000) as $v) {
            if ($v['id'] === $id && ($v['quelle'] ?? '') === 'seiten') {
                $this->requirePermission($request, 'api.pages.write');
            }
        }
        try {
            $r = Journal::rueckgaengig($this->plugin()->verlaufBasis(), $id, $this->benutzer, !empty($body['erzwingen']));
        } catch (\RuntimeException $e) {
            throw new ValidationException($e->getMessage());
        }
        $this->cacheUngueltig();

        return ApiResponse::create($r);
    }

    /* ---------------- Hilfen ---------------- */

    /** Titel einer Seite aus dem Kopfbereich ihrer .md-Datei (erste gefundene Sprache) */
    private function seitentitel(string $dir): ?string
    {
        $mds = glob($dir . '/*.md') ?: [];
        usort($mds, fn ($a, $b) => (str_contains($a, '.de.md') ? 0 : 1) <=> (str_contains($b, '.de.md') ? 0 : 1));
        foreach ($mds as $md) {
            $t = (string) file_get_contents($md, false, null, 0, 4000);
            if (preg_match('/^---\s*\n(.*?)\n---/s', $t, $m)) {
                try {
                    $kopf = Yaml::parse($m[1]);
                } catch (\Throwable) {
                    $kopf = null;
                }
                if (is_array($kopf) && !empty($kopf['title']) && is_string($kopf['title'])) {
                    return $kopf['title'];
                }
            }
        }

        return null;
    }

    private function sidecar(string $abs): array
    {
        $f = "$abs.meta.yaml";

        return is_file($f) ? ((array) (Yaml::parse((string) file_get_contents($f)) ?: [])) : [];
    }

    private function schreibeSidecar(string $abs, array $meta): void
    {
        $f = "$abs.meta.yaml";
        if (!$meta) {
            @unlink($f);

            return;
        }
        file_put_contents($f, Yaml::dump($meta, 4, 2));
        @chmod($f, 0644);
    }

    /** Verkleinerte Kopien eines Bildes im Bild-Cache löschen (Grav erzeugt sie neu). */
    private function kopienLoeschen(string $abs): void
    {
        $slug = preg_replace('/[^a-z0-9-]/', '', strtolower(pathinfo($abs, PATHINFO_FILENAME)));
        $dir = (string) $this->grav['locator']->findResource('cache://images', true);
        if ($slug === '' || !is_dir($dir)) {
            return;
        }
        $re = '/^[0-9a-f]{40}-' . preg_quote($slug, '/') . '(\d+w)?\.(webp|jpe?g|png|gif)$/';
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->isFile() && preg_match($re, $file->getFilename())) {
                @unlink($file->getPathname());
            }
        }
    }

    private function cacheUngueltig(): void
    {
        try {
            Cache::clearCache('invalidate');
        } catch (\Throwable) {
        }
    }

    private function bytes(string $v): int
    {
        $n = (int) $v;

        return match (strtolower(substr(trim($v), -1))) { 'g' => $n << 30, 'm' => $n << 20, 'k' => $n << 10, default => $n };
    }

    private function stream(string $abs, string $name, string $mime): ResponseInterface
    {
        return new Response(200, [
            'Content-Type' => $mime,
            'Content-Length' => (string) filesize($abs),
            'Content-Disposition' => 'attachment; filename="' . str_replace('"', '', $name) . '"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], Stream::create(fopen($abs, 'rb')));
    }
}
