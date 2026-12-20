# Mautic-MCP-Server

Ein [MCP-Server](https://modelcontextprotocol.io/) in einer einzigen PHP-Datei, der KI-Assistenten wie Claude, ChatGPT oder andere MCP-fähige Programme mit [Mautic](https://www.mautic.org/) verbindet. 30 Werkzeuge für Kontakte, Segmente, E-Mails, Kampagnen, Lead Scoring und Auswertungen, mit Sicherheitsregeln: Versand und Löschen sind standardmäßig aus, Kampagnen entstehen immer unveröffentlicht.

Version 1.1.1 · getestet mit Mautic 7

## Installation ohne SSH

Du brauchst kein Plugin, keinen Composer und kein SSH, nur FTP und das Mautic-Backend.
Voraussetzungen: PHP 8.1 oder neuer, Erweiterungen curl und json.

### 1. API in Mautic einschalten

Zahnrad → Konfiguration → API-Einstellungen
- "API aktivieren": Ja
- "HTTP Basic Auth aktivieren": Ja

Speichern.

### 2. Eigenen Benutzer anlegen

Zahnrad → Benutzer → Neu, z. B. `ki-api` mit eigenem, starkem Passwort.
Als Rolle "Administrator" wählen, oder eine eigene Rolle mit den Rechten, die der KI-Assistent haben soll.

### 3. Dateien hochladen

Die Dateien `index.php`, `.htaccess` und `config.example.php` per FTP in einen neuen Ordner `mcp-mautic` im Webordner deiner Mautic-Installation hochladen. Ergebnis zum Beispiel: `https://mautic.example.com/mcp-mautic/`.

Die `.htaccess` in diesem Ordner muss mit hoch. Die `.htaccess` von Mautic sperrt sonst alle
fremden PHP-Dateien (Fehler 403). Die Ausnahme steht bewusst in diesem Ordner und nicht in der
Mautic-Datei, damit ein Mautic-Update sie nicht überschreibt.

### 4. config.php ausfüllen

`config.example.php` in `config.php` umbenennen und ausfüllen:

- `access_key`: ein Zufallsschlüssel mit mindestens 32 Zeichen, nur Buchstaben und Ziffern
  (aus einem Passwortgenerator). Nimm für jeden Server einen eigenen.
- `mautic_url`: Adresse deiner Mautic-Installation, ohne `/api` am Ende.
- `mautic_username` / `mautic_password`: der Benutzer aus Schritt 2.
- `test_recipient`: deine eigene E-Mail-Adresse. Testmails gehen ausschließlich dorthin.
- `allow_send`: steht auf `false`. Setze es auf `true`, wenn der KI-Assistent E-Mails selbst
  versenden darf. Sonst legt er nur Entwürfe an.
- `allow_delete`: steht auf `false`.

### 5. Testen

Im Browser geht das nicht, weil der Server nur POST annimmt. Am einfachsten richtest du
gleich den Server in deinem KI-Assistenten ein (Schritt 6) und bittest ihn um einen
"Mautic-Überblick". Wenn das nicht klappt, findest du unten unter "Häufige Fehler" die
Ursache.

### 6. In deinen KI-Assistenten eintragen

Der Server spricht das offene Model Context Protocol (MCP) über HTTP. Jeder KI-Assistent, der entfernte MCP-Server ("Remote MCP", "Streamable HTTP") einbinden kann, lässt sich damit verbinden, zum Beispiel Claude, ChatGPT, Cursor oder VS Code. Die Adresse ist immer dieselbe:

    https://mautic.example.com/mcp-mautic/?key=DEIN_SCHLUESSEL

Beispiel Claude: Einstellungen → Connectors → Benutzerdefinierten Connector hinzufügen
- Name: Mautic
- URL: siehe oben
- OAuth-Felder leer lassen

Bei anderen Assistenten heißt der Menüpunkt meist "Connector", "MCP-Server" oder "Tools". Programme, die nur lokale MCP-Server starten können, lassen sich über eine Brücke wie [`mcp-remote`](https://www.npmjs.com/package/mcp-remote) anbinden (`npx mcp-remote "URL"`). Getestet ist bisher die Nutzung mit Claude.

Die URL ist das Passwort. Gib sie nicht weiter. Wenn sie doch nach außen gelangt, ändere den `access_key`.

## Tools (30)

| Bereich | Tools |
|---|---|
| Überblick | mautic_overview (Kontaktzahlen, Segmente, Kampagnen, Formulare, letzte E-Mails mit Öffnungsrate) |
| Kontakte | suchen (Mautic-Suchsyntax), abrufen mit Aktivitätsverlauf, anlegen, ändern, **bis zu 100 auf einmal importieren**, Notiz, Punkte, Punkte je Punktegruppe, Stage setzen, Firma zuordnen |
| Auswertung | mautic_email_report (gesendet, geöffnet, Klicks, Abmeldungen, Bounces), Formular-Einsendungen, Kampagnen-Kontakte, gespeicherte Berichte, Statistiktabellen |
| Alles auflisten/abrufen | Segmente, E-Mails, Kampagnen, Formulare, Firmen, Tags, Seiten, Assets, Stages, Punkte, Berichte, Felder … |
| E-Mails | Entwurf anlegen, **vorhandene E-Mail als Design-Vorlage duplizieren**, ändern, **Testmail an dich**, Vorschau-Link |
| Kampagnen | **Kampagne mit komplettem Ablauf bauen** (Aktionen, Entscheidungen, Bedingungen, Wartezeiten), immer unveröffentlicht; duplizieren; Kontakte aufnehmen/entfernen |
| Segmente | statisch und dynamisch anlegen, Kontakte aufnehmen/entfernen |
| Einrichtung | **eigene Felder**, **Lead Scoring** (Punkte-Aktionen, Trigger, Punktegruppen), **Stages**, Firmen, Tags, Kategorien (= E-Mail-Themen), **Projekte (Mautic 7)** |
| Versand | nur wenn allow_send = true |
| Sonstiges | mautic_api: jeder REST-Aufruf unter /api/ und /api/v2/; Löschen nur bei allow_delete |

Sicherheitsregeln: Kampagnen, Punkte-Aktionen, Trigger und Stages entstehen unveröffentlicht.
Laufende Kampagnen werden nie überschrieben. Testmails gehen nur an `test_recipient`.

## Häufige Fehler

- **HTTP 401**: Benutzername oder Passwort stimmen nicht, oder "HTTP Basic Auth" ist nicht
  eingeschaltet. Manche Hoster reichen den Anmelde-Header nicht an PHP weiter. Dann den
  Hoster fragen oder ein Issue anlegen.
- **HTTP 403 "API deaktiviert"**: Schritt 1 fehlt.
- **"Zugriff verweigert"**: Der `?key=` in der Connector-URL passt nicht zu `config.php`.

## Mitmachen

Fehler, Fragen und Ideen gern als [Issue](https://github.com/wrfleischer/mautic-mcp-server/issues). Pull Requests sind willkommen: Repository forken, Änderung in einem eigenen Branch machen, Pull Request öffnen. Bitte niemals echte Zugangsdaten, Schlüssel oder Connector-URLs in Code, Issues oder Screenshots veröffentlichen.

## Lizenz

MIT, siehe [LICENSE](LICENSE). © 2026 Ralf Fleischer
