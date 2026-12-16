# CoBudget

[English](../README.md) · **Deutsch** · [Français](readme.fr.md) · [Español](readme.es.md)

CoBudget verbindet ein persönliches Haushaltsbuch mit gemeinsamen Bereichen in
Nextcloud. Du erfasst Einnahmen und Ausgaben und legst bei gemeinsamen Zahlungen
fest, wer bezahlt hat und wie der Betrag aufgeteilt wird. Deine persönliche
Übersicht berücksichtigt deinen Anteil; der gemeinsame Bereich zeigt die gesamte
Zahlung und wer wem noch etwas schuldet.

Auf dem Smartphone oder Tablet kannst du mit dem Rechner neben dem Betragsfeld einzelne Posten direkt bei der Eingabe zusammenzählen.

CoBudget hat keine Anbindung an Bankkonten. Die Auswertungen beruhen auf den
Zahlungen, die du erfasst.

[Mehr zum Konzept](concept.md).

## Funktionen

- **Zahlungen:** Einnahmen und Ausgaben mit zweistufigen Kategorien und Zahlungspartnern,
  Labels und Tags erfassen. Ausgewählte Labels zeigen passende Kategorien und Zahlungspartner zuerst.
  In Zahlungs- und Berichtsfiltern steht bei der Suche nach Untereinträgen der Haupteintrag direkt über den Treffern.
- Unter **Einstellungen → Bereiche & Workspaces** legst du fest, welche Bereiche
  bei neuen Zahlungen erscheinen. Nach **Ohne Bereich** folgen die Bereiche,
  die du in den letzten sechs Monaten am häufigsten verwendet hast.
- **Planung:** wiederkehrende Zahlungen, Budgetziele, Auswertungen, Vergleiche
  und Prognosen nutzen.
  Nextcloud bucht fällige Wiederholungen im Hintergrund. Bei einem Cronlauf trägt CoBudget fehlende Jobs wieder ein.
- In **gemeinsamen Bereichen** kannst du Prozentanteile auf zwei Nachkommastellen
  festlegen und offene Salden abrechnen. Erfasse Rückzahlungen zwischen Mitgliedern
  als **Interne Zahlung**. So ändern sich die Salden, ohne dass die Ausgabe doppelt zählt.
- **Belege und Erinnerungen:** Belege in Nextcloud Files ablegen und eigene oder
  zahlungsbezogene Erinnerungen verwalten, erledigen und archivieren.
- **Benachrichtigungen:** Nextcloud, privater CoBudget-Chat in Talk und
  optionale E-Mails lassen sich je unterstütztem Ereignis getrennt aktivieren.
  Erinnerungen können mit einem Kalender synchronisiert werden; Änderungen in
  privaten Kalendern werden auch nach CoBudget übernommen.
- **[Zahlungsimport](payment-imports.de.md):** optional Zahlungen im JSON-Format manuell mit Vorschau oder automatisch aus einem Nextcloud-Ordner importieren.
- **Exporte und Backups:** Berichte drucken, CSV exportieren, Tabellen in eine Tabellenkalkulation kopieren und persönliche Exporte oder Admin-Backups erstellen.
- **Workspaces und Darstellung:** getrennte Datenbestände mit Workspaces, mobile und
  Desktop-Ansicht sowie helles, dunkles oder Systemdesign.
- **Sprachen der Oberfläche:** Englisch, Deutsch, Französisch und Spanisch.
- **Einstellungen:** persönliche Einstellungen sowie Einstellungen für Bereiche, Budgetziele und Verwaltung nach Themen geordnet, mit einer Themenliste am Handy.
- **Externe API (Beta)** für Integrationen mit persönlichen Schlüsseln pro Workspace und getrennten Rechten für persönliche Zahlungen und einzelne Bereiche. Die Nextcloud-Administration schaltet die API für die Instanz frei. Danach kannst du Schlüssel in den CoBudget-Einstellungen erstellen. [Einrichtung und API-Referenz (Englisch)](api.md)

Die weiterführende technische Dokumentation ist auf Englisch:
[Funktionsübersicht](../FEATURES.md), [Auswertungen](reports.md) und
[Konzept von CoBudget](concept.md).

## Screenshots

CoBudget 1.0 mit fiktiven Beispieldaten. Zum Vergrößern auf ein Bild klicken.

<table>
<tr>
<td width="50%" align="center" valign="top">
<strong>Zahlungen und persönliche Anteile</strong><br>
<a href="../screenshots/screenshot-v1.0.0-payments.jpg"><img src="../screenshots/screenshot-v1.0.0-payments.jpg" alt="Zahlungen und persönliche Anteile" width="600"></a>
</td>
<td width="50%" align="center" valign="top">
<strong>Gemeinsame Ausgaben und Ausgleichszahlungen</strong><br>
<a href="../screenshots/screenshot-v1.0.0-shared.jpg"><img src="../screenshots/screenshot-v1.0.0-shared.jpg" alt="Gemeinsame Ausgaben und Ausgleichszahlungen" width="600"></a>
</td>
</tr>
<tr>
<td width="50%" align="center" valign="top">
<strong>Auswertungen</strong><br>
<a href="../screenshots/screenshot-v1.0.0-reports.jpg"><img src="../screenshots/screenshot-v1.0.0-reports.jpg" alt="Auswertungen" width="600"></a>
</td>
<td width="50%" align="center" valign="top">
<strong>Mobile Zahlungserfassung</strong><br>
<a href="../screenshots/screenshot-v1.0.0-mobile-payments.jpg"><img src="../screenshots/screenshot-v1.0.0-mobile-payments.jpg" alt="Zahlungen auf dem Smartphone" width="180"></a>
<a href="../screenshots/screenshot-v1.0.0-mobile-entry.jpg"><img src="../screenshots/screenshot-v1.0.0-mobile-entry.jpg" alt="Mobile Zahlungserfassung" width="180"></a>
</td>
</tr>
</table>

## Voraussetzungen

CoBudget setzt **Nextcloud 34 oder neuer** voraus.

Benötigt werden eine passende PHP-Version (ab 8.2 für Nextcloud 34, ab 8.3 für 35),
ein moderner Browser und funktionierende Nextcloud-Hintergrundaufgaben. Talk,
Kalender und E-Mail sind optional. E-Mails gehen an die Adresse im Nextcloud-Konto;
der Server muss für den Mailversand eingerichtet sein.

## Installation und Updates

Installiere CoBudget über die App-Verwaltung aus dem
[Nextcloud App Store](https://apps.nextcloud.com/apps/cobudget).
Administratoren können auch `occ app:install cobudget` verwenden.
Für die manuelle Installation:

1. Die signierte Datei `cobudget.tar.gz` aus den [GitHub Releases](https://github.com/whollaus/cobudget/releases) herunterladen.
2. Als Ordner `cobudget` nach `apps/` oder `custom_apps/` der Nextcloud entpacken.
3. Die App aktivieren und ein eventuell anstehendes Update abschließen.

Die automatisch von GitHub erzeugten Quellcodearchive sind keine installierbaren
App-Pakete. Vor Updates ein Backup erstellen. Nextclouds `cron.php` sollte alle fünf
Minuten als Webserver-Benutzer laufen. Details stehen im [Betriebshandbuch](operations.md).

CoBudget prüft in offenen Tabs alle 24 Stunden auf Updates. Wenn rechts oben
**CoBudget Update verfügbar** erscheint, speichere deine
Änderungen. Klappe den Hinweis auf, um die neue Versionsnummer zu sehen, und
klicke auf **Jetzt neu laden**. Der Hinweis bleibt bis zum Neuladen sichtbar.
Tabs, die vor der Installation dieser Funktion geöffnet wurden, müssen einmal
manuell neu geladen werden.

## Was wird gesichert?

Ein **persönlicher Export** bewahrt deine eigene finanzielle Sicht. Er lässt sich
nur in einen leeren CoBudget-Benutzerbestand importieren; gemeinsame Anteile werden
dabei eigenständige persönliche Zahlungen. Ein **Admin-Vollbackup** enthält alle
CoBudget-Finanzdaten und übertragbare Benutzereinstellungen. Seine Wiederherstellung
ersetzt den aktuellen Datenbestand der App.

Unter **Einstellungen → Zurücksetzen** siehst du vor der Bestätigung eine
Vorschau für das Löschen deiner persönlichen CoBudget-Daten.

**Sichere Belegdateien mit deinem Backup für Nextcloud Files.** CoBudget-Archive enthalten Belegverweise. Nach einem Verschieben oder dem Einspielen einer älteren oder fremden Sicherung musst du den Beleg gegebenenfalls erneut anhängen. Halte für die Wiederherstellung des Servers ein vollständiges Nextcloud-Backup bereit.
Während Backup und Restore sperrt CoBudget den
App-Zugriff vorübergehend. Läuft noch ein Vorgang, starte die Sicherung oder
Wiederherstellung danach erneut. Lade offene CoBudget-Tabs nach einem Restore neu.
Siehe [Wiederherstellung](operations.md#backup-and-recovery).

## Rückmeldungen und Unterstützung

Unter **Einstellungen → Über CoBudget** findest du die aktuell verwendete Version,
die Versionshinweise, die Dokumentation und Links für Fehlermeldungen und Spenden.

Fehlermeldungen und Testergebnisse helfen bei der Weiterentwicklung. CoBudget wird
hauptsächlich von einer Person gepflegt; Codebeiträge bitte vorher absprechen.
[GitHub Issues](https://github.com/whollaus/cobudget/issues) · [Mitwirken](../CONTRIBUTING.md) ·
[Änderungen](../CHANGELOG.md) · [Sicherheitsprobleme melden](../SECURITY.md).

Entwicklung unterstützen: [GitHub Sponsors](https://github.com/sponsors/whollaus)
oder [Stripe](https://donate.stripe.com/aFaeVdfARbPNe897bu5J600).
Lizenz: [AGPL-3.0 oder neuer](../LICENSE).
