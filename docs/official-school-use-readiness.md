# Schulbetrieb: Umsetzungs- und Nachweisstatus

**Status: nicht für den produktiven Einsatz mit echten Schülerdaten freigegeben.** Dieses Dokument ist eine technische Arbeits- und Nachweisliste, keine Rechtsberatung, Zulassung oder Sicherheitsbescheinigung. Eine Freigabe ist nur für eine konkrete Schule, Installation, Datenverarbeitung und Betriebsumgebung durch die zuständigen schulischen Stellen möglich.

STAVO ist für eine Installation je Schulstandort ausgelegt und nicht mandantenfähig. Die Anwendung allein kann weder Hosting-Standort und Auftragsverarbeitung noch schulische Rechtsgrundlagen, Betriebsprozesse, Wiederherstellbarkeit oder eine schulische Freigabe garantieren.

## Mindest-Gates der Checkliste

| Gate | Aktueller Produkt-/Nachweisstand | Vor Produktivbetrieb noch erforderlich |
| --- | --- | --- |
| G1 – Zugriff | Optionale TOTP-MFA für Konten mit einmaligen Wiederherstellungscodes, Passwortbestätigung beim eigenen MFA-Reset, Admin-Reset mit Passwortbestätigung und Session-Widerruf, progressive Passwort-/MFA-Rate-Limits, CSRF-Schutz, HTTPS-Cookie-Flags, Inaktivitäts-/Maximallaufzeit und eine serverseitig erzwungene Einführung für angemeldete Konten sind implementiert. | `STAVO_APP_KEY` wird bei der ersten MFA-Einrichtung automatisch erzeugt und geschützt unter `data/app-key.php` gespeichert oder kann als geschütztes Deployment-Secret gesetzt werden. Der Schlüssel muss zusammen mit der Serverkonfiguration gesichert werden. Die neuen MySQL-Migrationen und Ende-zu-Ende-Anmelde-/Autorisierungstests sind hier nicht ausgeführt; eine vollständige Rollenmatrix und ein identitätsverifiziertes Verfahren bei Verlust aller Admin-Faktoren sind noch nachzuweisen. |
| G2 – Anwendung | Sicherheitsheader einschließlich CSP, PHP-Syntax-, Session-, MFA-, Onboarding-, Runtime- und PWA-Regressionstests sowie CSP-Interaktionstests laufen im GitHub-Actions-Workflow. CodeQL unterstützt PHP nicht; für PHP wird daher kein CodeQL-Scan behauptet. | Workflow-Ergebnisse prüfen und kritische Befunde beheben. Ein PHP-tauglicher SAST-/SCA-/DAST-Lauf und unabhängiger Penetrationstest sind nicht nachgewiesen; es gibt kein PHP-Abhängigkeitsmanifest. Das Audit-Protokoll liegt in derselben Datenbank und ist nicht manipulationsgeschützt. |
| G3 – Daten | Explizite Sichtbarkeitsfreigaben bestehen für Noten und Elternprofile; der JSON-Backup-Export ist passwortverschlüsselt. | Vollständigen Datenfluss, Aufbewahrung/Löschung, Export- und Löschtests sowie Verschlüsselung gespeicherter Daten und deren Schlüsselverwaltung nachweisen. |
| G4 – Betrieb | Ein passwortverschlüsselter Admin-Datenexport mit CLI-Entschlüsselungswerkzeug, ein Datenbank-Healthcheck (`/health.php`), ein Fünf-Sekunden-Verbindungs-Timeout und die Anwendungssperre sind vorhanden. | Der Teildatenexport ist kein vollständiges Datenbank-Backup und kein Restore-Verfahren. Verschlüsselte/offsite Datenbank-Backups, erfolgreicher Restore-Test, angebundenes Monitoring, Incident-/Notfallplan sowie festgelegte RPO/RTO sind für den konkreten Betreiber nicht nachgewiesen. |
| G5 – Datenschutz | Die Anwendung unterstützt konfigurierbare Daten und Konten. | Schule/Betreiber klären Zwecke und Rechtsgrundlagen, AVV falls erforderlich, TOM, Unterauftragnehmer und die Notwendigkeit einer DSFA. Diese Entscheidungen kann die Anwendung nicht treffen. |
| G6 – Freigabe | Keine pauschale NRW-Einzelzulassung wird behauptet. | Dokumentierte Entscheidung der für den konkreten Einsatz zuständigen schulischen Stellen. |

Der GitHub-Actions-Workflow führt PHP-Syntax- und Regressionstests aus. Das ist **kein** statischer Schwachstellenscan und ersetzt weder SCA/DAST noch einen unabhängigen Test. Für PHP muss ein dafür geeignetes Analysewerkzeug separat ausgewählt, eingerichtet und tatsächlich ausgeführt werden.

## Bekannte Datenflüsse und Grenzen

- Browser kommuniziert mit dem installierten Webserver; TLS, Zertifikate und Transportverschlüsselung müssen vom Betreiber eingerichtet und geprüft werden.
- Die Anwendung nutzt eine MySQL-/MariaDB-Datenbank. STAVO erzwingt keine Verschlüsselung der Datenbankdateien oder Backups im Ruhezustand.
- Die Release-Prüfung fragt bei ausdrücklicher Nutzung durch eine Admin-Person die GitHub-Release-API im Browser ab. Dabei erhält GitHub Verbindungsmetadaten, aber keine STAVO-Schuldaten.
- Je nach aktivierten Bereichen können Konten, Rollen, Schüler-/Elternzuordnungen, Geburtsdaten, Fotos, Anwesenheit, Entschuldigungsgründe, Noten, Hausaufgabenabgaben und interne Mitteilungen verarbeitet werden. Die Schule muss die tatsächlich aktivierten Zwecke und Datenarten dokumentieren.
- Der Admin-Teildatenexport ist mit einem vom Betreiber gewählten Passwort geschützt (AES-256-GCM, PBKDF2-SHA256 mit 600.000 Iterationen). Das Passwort darf nicht zusammen mit der Exportdatei abgelegt werden. `scripts/decrypt-backup.php` entschlüsselt in eine neu angelegte Datei mit Modus `0600`; der Export enthält nicht alle Datenbanktabellen oder Zugangsdaten, importiert nichts in die Datenbank und ersetzt weder ein vollständiges Datenbank-Backup noch einen Restore-Test.
- MFA-Schlüssel sind mit AES-256-GCM unter einem aus `STAVO_APP_KEY` abgeleiteten Schlüssel verschlüsselt; der Schlüssel selbst muss der Betreiber außerhalb der Datenbank verwalten und sichern. Die Wiederherstellungscodes werden nur gehasht gespeichert und einmalig angezeigt.
- Ein angemeldetes Konto kann MFA im Profil nach Passwortbestätigung zurücksetzen. Ein aktiver Admin kann MFA für ein anderes Konto nach eigener Passwortbestätigung zurücksetzen; dabei werden die Sitzungen des Zielkontos widerrufen. Wenn sämtliche Admin-Faktoren verloren gehen, muss der Betreiber einen identitätsverifizierten, protokollierten Offline-Wiederherstellungsweg festlegen und testen.
- Login-Rate-Limits speichern keine Klartextnamen oder IP-Adressen. Die kontobasierte Sperre beginnt bei einer Minute und steigt progressiv bis maximal 60 Minuten; ein zusätzlicher Client-Schutz kann 15 Minuten sperren. Die Oberfläche zeigt die tatsächliche verbleibende Zeit; alte Zähler werden nach zwei Tagen entfernt.
- Apache schützt `.env`, temporäre Konfigurationsdateien und den gesamten `data/`-Pfad mit `.htaccess`. **Nginx/YunoHost wertet `.htaccess` nicht aus.** Das Deployment muss die Regeln aus `docs/nginx-sensitive-paths.conf` in seine Serverkonfiguration aufnehmen und den externen Zugriff auf `.env`, `*.tmp.*` und `/data/` testen.
- Audit-Einträge werden in der Anwendungsdatenbank gespeichert. STAVO stellt dafür weder eine unveränderliche externe Ablage noch eine kryptografische Manipulationserkennung bereit.
- Die Systemabschaltung sperrt den Zugriff innerhalb der Anwendung. Sie schützt nicht automatisch statische Dateien, Server, Datenbank oder Netzwerk und alarmiert keine externen Stellen.
- Der Code-Lock erschwert Schreibzugriffe des Webserver-Prozesses, schützt aber nicht gegen privilegierte Serveradministration und ersetzt keinen geregelten Update-/Rollback-Prozess.

## Vor der Freigabe auszufüllende Betreiber-Nachweise

Für jede Installation dokumentieren und belegen:

1. Schule/Verantwortliche Stelle, Datenschutzbeauftragte:r, fachliche und technische Verantwortliche sowie erreichbare Incident-Kontakte.
2. Hosting-Anbieter, tatsächlicher Speicher-/Backup-Standort, Zugriffswege, Unterauftragnehmer, Supportzugriffe und Lösch-/Rückgabeverfahren.
3. Datenarten, Zwecke, Rechtsgrundlagen, Empfänger, Speicherfristen, Betroffenenrechte und Zuständigkeit für Auskunft, Berichtigung, Export und Löschung.
4. Datenfluss-/Architekturbild, aktuelle Systemversion, Datenbank- und Webserver-Konfiguration, TLS-Prüfung, Firewall-/Netzwerkregeln und Geheimnisverwaltung.
5. AVV (falls erforderlich), TOM, DSFA-Entscheidung und die dokumentierte Prüfung nach den jeweils geltenden schulischen und landesrechtlichen Regeln.
6. Backup-Verschlüsselung und -Standort, Restore-Protokoll, RPO/RTO, Patch-Fristen, Monitoring, Incident- und Wiederanlaufplan sowie Exit-/Datenrückgabeverfahren.
7. Release-Sicherheitsnachweise: erfolgreicher SAST-/SCA-/DAST-Lauf, Behandlung kritischer Befunde, Autorisierungs- und Lösch-/Exporttests, SBOM soweit erforderlich und unabhängiger Penetrationstest.
8. Tastatur-/Screenreader-/Kontrast-/Zoom-Prüfung und dokumentierte Freigabe durch die zuständigen schulischen Stellen.

Keine Standort-, Rechts-, Vertrags-, Test- oder Restore-Angabe darf aus diesem Repository abgeleitet oder als erledigt markiert werden, solange sie nicht für das konkrete Deployment belegt ist. Vor Nutzung mit Echtdaten sind insbesondere MFA, die in G2/G3/G4 genannten Nachweise und die G5/G6-Entscheidungen offene Freigabeblocker.

## Ausfüllbares Freigabeprotokoll

| Feld | Eintrag / Nachweis |
| --- | --- |
| Schule / verantwortliche Stelle | Noch einzutragen |
| Öffentliche STAVO-URL und Standort-ID | Noch einzutragen |
| Eingesetzte Version und Commit | Noch einzutragen |
| Hosting-Anbieter, Region und Unterauftragnehmer | Noch einzutragen |
| Datenschutzbeauftragte:r und technischer Kontakt | Noch einzutragen |
| Rollenmatrix und MFA-Nachweis (G1) | Offen |
| SAST-, SCA-, DAST- und Penetrationstestbericht (G2) | Offen |
| Datenfluss, Verschlüsselung, Schlüsselverwaltung, Lösch-/Exporttest (G3) | Offen |
| Backup-/Restore-Protokoll, RPO/RTO, Monitoring und Notfallplan (G4) | Offen |
| Rechtsgrundlagen, AVV/TOM und DSFA-Entscheidung (G5) | Offen |
| Zuständige schulische Freigabe, Datum und Beschlussnachweis (G6) | Offen |
