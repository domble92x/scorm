# SCORM Player

Nimmt SCORM-Pakete (`.scorm`, `.zip`) in einem Dateifeld an, entpackt sie auf
dem Server und zeigt den Kurs in einem iframe. Unterstützt SCORM 1.2 und
SCORM 2004. Ergebnisse werden nicht gespeichert.

Benötigt Drupal ab 11.4, PHP 8.3 mit den Erweiterungen `zip` und `dom` und ein
privates Dateiverzeichnis.

## Einrichten

1. Den Ordner nach `docroot/modules/custom/scorm_player` kopieren. Liegt er
   woanders, den Pfad der Übersetzungen in `scorm_player.info.yml` anpassen.
2. In `settings.php` ein privates Verzeichnis **außerhalb** des Webroots
   eintragen, falls noch keines gesetzt ist. Der PHP-Container muss dort
   schreiben dürfen, und das Verzeichnis braucht ein dauerhaftes Volume:

       $settings['file_private_path'] = '/pfad/zu/private';

3. Installieren und Übersetzung laden:

       docker compose exec php drush cr
       docker compose exec php drush en scorm_player
       docker compose exec php drush locale:check
       docker compose exec php drush locale:update

4. Beim Inhaltstyp ein Dateifeld anlegen oder ein vorhandenes bearbeiten:
   - erlaubte Dateiendungen: `scorm, zip`
   - Häkchen bei „Dateien als SCORM-Pakete entpacken“
   - Upload-Ziel am besten „Private Dateien“. Bei „Öffentliche Dateien“ kann
     jeder mit der Adresse das Paket selbst herunterladen.
   - maximale Upload-Größe passend zu den Kursen
5. Unter „Anzeige verwalten“ für das Feld das Format „SCORM-Player“ wählen.
6. Die Berechtigung „SCORM-Pakete hochladen“ nur an vertrauenswürdige Rollen
   vergeben.
7. Die Konfiguration mit `drush cex` exportieren.

Dateien, die schon vor Schritt 4 im Feld lagen, werden entpackt, sobald jemand
mit der Berechtigung den Inhalt neu speichert.

### Upload-Größe

Kurse sind oft größer als die üblichen Grenzen. Prüfen: `upload_max_filesize`
und `post_max_size` in PHP und `client_max_body_size` in nginx.

### nginx

Die Kursdateien liefert Drupal aus, nicht der Webserver. Ihre Adressen beginnen
mit `/system/files/scorm-player/`. Konfigurationen für Drupal, zum Beispiel die
von Wodby, leiten `/system/files/` für private Dateien schon an Drupal weiter.
Eine eigene Regel ist dann nicht nötig.

Bleibt der Kurs trotzdem leer und fehlen `.js`- und `.css`-Dateien mit 404,
fehlt diese Weiterleitung:

    location ^~ /system/files/ {
      try_files $uri /index.php?$query_string;
    }

Haben die Seiten ein Sprachpräfix, die Regel für jede Sprache wiederholen
(`location ^~ /de/system/files/`).

## Sicherheit

- Entpackt wird nur, wenn die Person die Berechtigung hat und das Paket die
  Prüfung besteht. Das gilt für Formulare und für jeden anderen Speicherweg.
- Abgelehnt werden Pfade aus dem Paket heraus, symbolische Links, Passwörter,
  PHP und andere ausführbare Dateien, zu viele oder zu große Dateien.
- Die Dateien liegen im privaten Verzeichnis. Jeder Abruf prüft, ob die Person
  einen Inhalt mit diesem Paket sehen darf.
- **Restrisiko:** Das JavaScript eines Kurses läuft auf derselben Domain wie
  die Website, also mit der Sitzung der Person, die den Kurs öffnet. Ein
  bösartiger Kurs könnte in ihrem Namen handeln. Deshalb die eigene
  Berechtigung. Vollständig trennen lässt sich das nur mit einer eigenen Domain
  für die Kurse, die dieses Modul noch nicht unterstützt.

## Grenzen anpassen

    docker compose exec php drush cset scorm_player.settings max_size_mb 2048
    docker compose exec php drush cset scorm_player.settings max_files 20000

## Aufräumen

Wird eine Datei gelöscht, verschwindet die entpackte Kopie sofort. Wird der
Inhalt gelöscht oder das Paket ersetzt, entfernt sie der nächste Cron-Lauf.
Solange eine ältere Revision das Paket noch benutzt, bleibt es erhalten. Die
hochgeladene Datei selbst behält Drupal in der Standardeinstellung.

## Was (noch) nicht geht

- Ergebnisse, Lesezeichen und Fortschritt gehen beim Schließen verloren. Der
  Einstieg zum Nachrüsten ist `commit()` in `js/player.js`.
- Reihenfolge-Regeln aus SCORM 2004 (Sequencing) werden ignoriert. Alle
  Kursteile sind frei anwählbar.
- SCORM 1.1 und AICC.

## Tests

    vendor/bin/phpunit -c docroot/core docroot/modules/custom/scorm_player
