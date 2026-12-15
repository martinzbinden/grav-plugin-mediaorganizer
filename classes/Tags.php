<?php

declare(strict_types=1);

namespace Grav\Plugin\Mediaorganizer;

use Grav\Common\Page\Medium\MediumFactory;
use Grav\Plugin\MediaorganizerPlugin;
use Symfony\Component\Yaml\Yaml;

/**
 * Tags fuer Mediathek-Dateien (Feld tags in <datei>.meta.yaml), mit demselben Wortschatz
 * wie die Seiten-Taxonomie tag, und Abfrage der Bilder zu einem Tag fuer die Website.
 */
class Tags
{
    /** Eingabe (Text mit Kommas oder Liste) -> saubere Tags; bekannte Schreibweisen aus $vorhanden uebernehmen. */
    public static function normalisieren($eingabe, array $vorhanden = []): array
    {
        $bekannt = [];
        foreach ($vorhanden as $t) {
            $bekannt[mb_strtolower((string) $t)] = (string) $t;
        }
        $teile = is_array($eingabe) ? $eingabe : explode(',', (string) $eingabe);
        $r = [];
        foreach ($teile as $t) {
            if (!is_scalar($t)) {
                continue;
            }
            $t = trim((string) preg_replace('/[\x00-\x1F\x7F<>]+|^\s*#/u', ' ', (string) $t));
            $t = mb_substr((string) preg_replace('/\s+/u', ' ', $t), 0, 50);
            if ($t === '') {
                continue;
            }
            $klein = mb_strtolower($t);
            $r[$klein] ??= $bekannt[$klein] ?? $t;
        }

        return array_slice(array_values($r), 0, 30);
    }

    /** Alle Mediathek-Dateien mit Tags: [absoluter Pfad der Datei => ['tags' => [...], 'meta' => [...]]] */
    public static function dateien(MediaorganizerPlugin $plugin, string $quelle = 'medien'): array
    {
        $root = $plugin->root($quelle);
        if ($root === '' || !is_dir($root)) {
            return [];
        }
        $r = [];
        $filter = new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            static fn (\SplFileInfo $f) => $f->getFilename()[0] !== '.' && (!$f->isDir() || !$plugin->ausgeblendet($f->getFilename()))
        );
        foreach (new \RecursiveIteratorIterator($filter) as $f) {
            $name = $f->getPathname();
            if (!str_ends_with($name, '.meta.yaml')) {
                continue;
            }
            $datei = substr($name, 0, -10);
            $text = (string) @file_get_contents($name);
            if (!str_contains($text, 'tags') || !is_file($datei)) {
                continue;
            }
            try {
                $meta = (array) Yaml::parse($text);
            } catch (\Throwable) {
                continue;
            }
            $tags = self::normalisieren($meta['tags'] ?? []);
            if ($tags) {
                $r[$datei] = ['tags' => $tags, 'meta' => $meta];
            }
        }

        return $r;
    }

    /**
     * Bilder zu einem oder mehreren Tags (Komma), neueste zuerst. Gesperrte Bereiche der
     * Downloadseite fehlen. Nur verkleinerte Kopien verwenden (ohne EXIF/Standort).
     */
    public static function bilder(MediaorganizerPlugin $plugin, string $tag, int $max = 60): array
    {
        $gesucht = array_map('mb_strtolower', self::normalisieren($tag));
        if (!$gesucht) {
            return [];
        }
        $root = $plugin->root('medien');
        $frei = $plugin->oeffentlichTag();
        $treffer = [];
        foreach (self::dateien($plugin) as $datei => $e) {
            $tags = array_map('mb_strtolower', $e['tags']);
            if (!preg_match(MediaorganizerPlugin::BILD, $datei)
                || !array_intersect($gesucht, $tags)
                || ($frei !== '' && !in_array($frei, $tags, true))
                || $plugin->bereichZugang(substr($datei, strlen($root) + 1)) === 'gesperrt') {
                continue;
            }
            $treffer[$datei] = [(int) ($e['meta']['hinzugefuegt'] ?? filemtime($datei)), $e['meta']];
        }
        uasort($treffer, static fn ($a, $b) => $b[0] <=> $a[0]);
        $r = [];
        foreach (array_slice($treffer, 0, $max, true) as $datei => [, $meta]) {
            $medium = MediumFactory::fromFile($datei);
            if (!$medium) {
                continue;
            }
            $text = static fn (string ...$k) => (string) (current(array_filter(array_map(static fn ($n) => $meta[$n] ?? '', $k), 'is_string')) ?: '');
            $r[] = [
                'medium' => $medium,
                'titel' => $text('title', 'titel'),
                'alt' => $text('alt', 'title', 'titel'),
                'beschriftung' => $text('caption', 'beschreibung', 'description'),
            ];
        }

        return $r;
    }
}
