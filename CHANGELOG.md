# Changelog

## 1.8.0 – 2026-12-15

- **Videos** (MP4, M4V, WebM, MOV) in allen Ablagen: Kachel mit Standbild und Dauer, Player im
  Detailbereich, Herunterladen ohne Umweg über den Speicher des Browsers. Abgespielt und geladen
  wird über einen signierten Link (`/mediaorganizer-strom`, sechs Stunden gültig, mit Vorspulen).
  Standbild, Dauer und Bildgrösse liest der Browser beim ersten Anzeigen aus dem Video und legt
  sie als `<datei>.poster.jpg` und in der `.meta.yaml` ab (der Server braucht kein ffmpeg);
  «Dieses Bild als Standbild» nimmt die Stelle, an der der Player steht.
- **Zusätzliche Ablagen** (`ablagen` in der Konfiguration) als eigene Reiter, z. B. ein geschützter
  Ordner für Videos ausserhalb der Mediathek, je Ablage mit eigenem Recht. Ordner, Texte und Tags
  wie in der Mediathek; Umbenennen und Verschieben ohne Verlauf, der Papierkorb ist der Ordner
  `_papierkorb` der Ablage (nach `verlauf.tage` Tagen geleert). Ablagen erscheinen nie auf der Website.
- **Freigabe-Tag** (`tag_oeffentlich`): ist es gesetzt, liefert `mo_bilder` nur Bilder, die
  zusätzlich dieses Tag tragen.

## 1.7.0 – 2026-12-13

- **Tags für Dateien der Mediathek** (Feld `tags` in der `.meta.yaml`), mit demselben
  Wortschatz wie die Seiten-Taxonomie `tag`: Feld in der Einzelbearbeitung, «Tags
  dazu» für mehrere Dateien (fügt hinzu, ersetzt nichts), vorhandene Tags zum
  Antippen, die Suche findet Tags. Bekannte Schreibweisen werden übernommen.
- **Für die Website:** Twig-Funktion `mo_bilder(tag)` liefert die Bilder zu einem
  Tag (ohne gesperrte Bereiche der Downloadseite), z. B. für eine Galerie auf der
  Tag-Seite eines Blogs.

## 1.6.0 – 2026-12-13

- **Neuer Ordner** im Ordnerbaum der Mediathek (im geöffneten Ordner).
- **Verschieben:** ausgewählte Dateien in einen anderen Ordner der Mediathek.
  Bildtexte, Originalsicherung (`_original`) und Reihenfolge gehen mit, Verweise in
  Seiten und Konfiguration werden angepasst, im Verlauf rückgängig zu machen.
  Gibt es den Dateinamen im Ziel schon, bleibt die Datei, wo sie ist. Vor dem
  Verschieben in einen öffentlichen Bereich der Downloadseite wird nachgefragt.
- **Ordner umbenennen und in den Papierkorb** (Knöpfe im Detailbereich, wenn keine
  Datei gewählt ist). Beim Umbenennen werden Verweise auf den Ordner und seine
  Dateien (`media://`, `user://media/`, `user/media/`) angepasst. Vor dem Löschen
  steht, wie viele Dateien betroffen sind und ob sie verwendet werden; der Ordner
  lässt sich im Verlauf zurückholen. Bereiche der Downloadseite bleiben geschützt.
- Beim Umbenennen einer Datei geht die Originalsicherung (`_original`) mit.

## 1.5.1 – 2026-12-12

- Sichtbare Ablagezone «Dateien hochladen» im Detailbereich (wenn keine Datei
  gewählt ist): Dateien hineinziehen oder antippen, um sie auszuwählen. Gilt wie
  der Knopf «Hochladen» für den geöffneten Ordner der Mediathek.
- Sortierung «Zuletzt hinzugefügt» und «Zuletzt verändert» im Dropdown, dazu der
  Knopf «🕒 Neueste» (zuletzt hinzugefügte Dateien aller Ordner zuerst, mit Ordner
  und Datum; nochmal antippen = zurück). «Hinzugefügt» wird beim Hochladen im
  Medienarchiv in der `.meta.yaml` der Datei vermerkt (`hinzugefuegt`); für ältere
  oder anders abgelegte Dateien gilt ersatzweise das Änderungsdatum.
- Korrektur: Die Suche nach PHP-Code im Dateianfang lehnte echte Fotos ab (Fehlalarm,
  z. B. bei Fotos von Google Fotos). Sie gilt jetzt nur noch für SVG; Bilder, PDF, ZIP
  und Office-Dateien werden über Endung und Dateikopf geprüft, PHP-Endungen
  bleiben gesperrt.

## 1.5.0 – 2026-12-12

- **Hochladen im Medienarchiv:** Dateien auf die Dateiansicht ziehen und ablegen
  (die Ablagezone wird hervorgehoben) oder über den Knopf «Hochladen» auswählen
  (mehrere möglich, auch auf dem Handy). Sie landen im gerade geöffneten Ordner
  der Mediathek; Fortschritt, «N Dateien hochgeladen» und verständliche Fehler je
  Datei, danach wird die Ansicht neu geladen. Seitenmedien: noch nicht.
- **Metadaten gleich ergänzen (freiwillig):** Nach dem Upload fragt die Meldung
  «Titel und Beschreibung jetzt ergänzen?». «Ergänzen» wählt die hochgeladenen
  Dateien aus (unter ihrem neuen Namen, auch nach der WebP-Umwandlung) und öffnet
  die vorhandene Bearbeitung (Titel, Alt-Text, Beschriftung); «Nicht jetzt» lässt alles so.
- Neue Route `POST /api/v1/mediaorganizer/hochladen` (multipart: `dateien[]`,
  `ordner`) mit Recht `api.media.write`. Jeder Upload ist ein Vorgang im Verlauf
  und lässt sich rückgängig machen (auch die automatische Umwandlung gehört dazu).
- Sicher: erlaubt sind Bilder (JPG, PNG, WebP, GIF, AVIF, TIFF), SVG, PDF, EPS/AI,
  ZIP und Office-Dateien; Inhalt wird geprüft (Bildkopf, PDF, kein PHP, SVG ohne
  Skripte), Dateinamen werden bereinigt (keine Umlaute/Sonderzeichen, keine
  Punkte im Namen), bei gleichem Namen wird `-2`, `-3` … angehängt – nichts wird
  überschrieben. Grenzen von PHP (`upload_max_filesize`, `post_max_size`,
  `max_file_uploads`) werden vorab geprüft und verständlich gemeldet.
- Nach dem Hochladen werden Bilder wie bisher umgewandelt (`konvertierung.aktiv`),
  ausser in Bereichen der Downloadseite.

## 1.4.0 – 2026-11-07

- **Downloadseite** aus dem bisherigen Plugin `medienseite` übernommen
  (`medienseite.aktiv`, Standard aus): Seite mit Vorlage `medienseite`,
  Downloads in Bereichen, je Bereich öffentlich oder nur für Registrierte,
  Anmeldung per E-Mail-Code mit Registrierung und Freigabe-Link, Verwaltung
  direkt auf der Seite. Routen `/mediendaten/…` unverändert.
- Ablage standardmässig die Mediathek (`user/media`): die Bereiche sind Ordner
  im Medienarchiv und dort mit 🌐 (öffentlich) bzw. 🔒 (nach Anmeldung) markiert.
  Ein eigener Ablageordner (`medienseite.media_dir`) bleibt möglich.
- Die `.htaccess` der obersten Ablage-Ebene wird in der Mediathek nur mit
  ausdrücklichem `medienseite.wurzel_oeffentlich` geschrieben.
- Bereiche der Downloadseite werden nicht automatisch umgewandelt
  (`medienseite.konvertieren`, Standard aus).
- Läuft das frühere Plugin `medienseite` noch, bleibt die Downloadseite aus.

## 1.3.0 – 2026-10-11

- Flexibles Layout und Mobilansicht.

## 1.2.1 – 2026-10-08

- Verlauf: nur tatsächlich betroffene Dateien zeigen, Grösse als Sicherung.

## 1.2.0 – 2026-10-08

- Seitenmedien, Verweise, Verlauf mit Rückgängig.

## 1.1.0 – 2026-10-08

- Konvertierung (WebP/JPEG/AVIF) und EXIF für JPEG.

## 1.0.0 – 2026-10-08

- Datei-Browser für die Mediathek im Admin2.
