# Portflow DEV – Analyse für den Rewrite

Stand: 04.12.2026 · Basis: Branch `DEV`, Commit `b30287e` („session für sync vorgang“)

Diese Analyse ist die Grundlage für die Entscheidung „Weiterbauen oder Rewrite“ und für die Anforderungen an den Rewrite.
Grundlage sind eine vollständige Testinstallation per `installer.sh`, ein Durchlauf aller Module mit Testdaten
(API, Browser-Automatisierung per Playwright, CLI mit echtem LLDP-Frame, SNMP gegen einen lokalen `snmpd`) und das Lesen des Codes.

## Dokumente

| Datei | Inhalt |
|---|---|
| [01-funktionsinventar.md](01-funktionsinventar.md) | Alle vorhandenen Funktionen mit Teststatus. Das ist die Checkliste dafür, was der Rewrite enthalten muss. |
| [02-befunde.md](02-befunde.md) | Bugs und Sicherheitsbefunde mit Reproduktion und Schweregrad |
| [03-architektur-und-domaene.md](03-architektur-und-domaene.md) | Architektur, Datenmodell und die Domänenlogik, die in den Rewrite übernommen werden muss |
| [04-issues-und-anforderungen.md](04-issues-und-anforderungen.md) | Zuordnung der GitHub-Issues, Anforderungen an den Rewrite, Platz für neue Ideen |
| [05-testprotokoll.md](05-testprotokoll.md) | Wie getestet wurde, Schritt für Schritt nachvollziehbar |
| [06-integration-cybertools.md](06-integration-cybertools.md) | Stack-, Login- und Kundenschlüssel-Entscheidung, Datenfluss und Vorschlag für die Token-API in Cybertools |
| [07-konzept-unifi-sensoren-sicherheit.md](07-konzept-unifi-sensoren-sicherheit.md) | UniFi-Selbstdokumentation, Master/Sensor, Konfigurations- und Schwachstellenprüfung |

## Kurzfazit

**Funktional ist Portflow DEV deutlich weiter als `main` und fachlich stark.**
Diese Teile funktionieren in der Praxis und enthalten echtes Domänenwissen:

- Der CLI-Erfassungsworkflow (LLDP → Patchpanel → Dose → Endgerät in einem Call)
- Der Soll/Ist-Gedanke (`expected_*`)
- SNMP-Discovery mit Stack-Erkennung, FDB/ARP und LLDP-Nachbarn
- Cable-Trace
- Portview-Ketten
- Die Automation-Pipeline mit Queue und Rollback

**Qualitativ trägt die Codebasis den geplanten Einsatz aber nicht:**

1. **Mehrere Kernfunktionen sind auf einer frischen Installation defekt.**
   - Der Installer bricht ab (B-01).
   - Der erste Admin wird ohne Mailserver ausgesperrt (B-03).
   - Suche, Filter, Paging und Journal/Lifecycle-Aufrufe der UI laufen unter Lighttpd ins Leere (B-05).
   - Drift- und Stale-Report sind wegen fehlerhaftem SQL komplett leer (B-06).
   - Anhänge sind nicht abrufbar (B-08).
2. **Sicherheitslücken.**
   - Jeder angemeldete Benutzer kann über den CLI-Endpoint Verkabelung schreiben, auch ohne API-Rechte (S-01).
   - Die Selbstregistrierung ist nach dem Setup offen (S-02).
   - Das Web-Setup legt `.env` mit `0644` ab (S-03).
   - Interne Dateien sind per Web abrufbar bzw. ausführbar (S-04).
3. **Keine Transaktionen.** Fehlerfälle hinterlassen Teil-Datensätze (B-02). Fehler werden verschluckt und nur als INFO geloggt (B-06).
4. **Struktur.**
   - `itam.php` (8.259 Zeilen) und `settings.php` (7.926 Zeilen) vermischen Controller, SQL, HTML und JS.
   - Die SSH-Ausführung existiert 4×.
   - Konfiguration liegt verteilt in `.env`, verschlüsselten JSON-Dateien unter `data/` und der DB.
   - Es gibt keine Migrationen (Schema aus JSON plus Auto-Repair) und keine automatisierten Tests.
5. **Kein Mandantenkonzept.** Kunden lassen sich nur über die Location-Hierarchie abbilden (Region = Kunde). Rechte, Suche, CLI-Raumauflösung und Inventar sind nicht kundengetrennt. Die CLI-Erfassung findet Räume global über die Bezeichnung und kann damit beim falschen Kunden schreiben (B-20).

**Empfehlung: Rewrite mit Laravel, ausdrücklich als Portierung und nicht als Neuerfindung.**
Datenmodell, Soll/Ist-Semantik, die `record_link`-Konfliktlogik, die Reconciler-Regeln, Cable-Trace und die Drift-Klassen
werden als Spezifikation übernommen und mit Tests abgesichert (Details in [03](03-architektur-und-domaene.md)).
Das CLI (`cli/`) bleibt Python und wird nur an Auth, Endpoint und Mandantenkontext angepasst.
Stack wie Cybertools: Laravel 12, PHP 8.4, nwidart-Module, Vue-3-SPA, FreeIPA-Login. Portflow wird ein eigenes Projekt mit Token-API-Kopplung (siehe [06](06-integration-cybertools.md)).

## Schweregrad-Übersicht

| Kategorie | Kritisch | Hoch | Mittel | Niedrig |
|---|---|---|---|---|
| Sicherheit (S-xx) | 1 | 2 | 4 | 2 |
| Funktion (B-xx) | 4 | 5 | 7 | 4 |

Details und Reproduktion: [02-befunde.md](02-befunde.md).
