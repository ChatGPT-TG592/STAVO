# Schulbetrieb: Umsetzungs- und Nachweisstatus

**Status: nicht für den produktiven Einsatz mit echten Schülerdaten freigegeben.** Dieses Dokument ist eine technische Arbeits- und Nachweisliste, keine Rechtsberatung, Zulassung oder Sicherheitsbescheinigung. Eine Freigabe ist nur für eine konkrete Schule, Installation, Datenverarbeitung und Betriebsumgebung durch die zuständigen schulischen Stellen möglich.

STAVO ist für eine Installation je Schulstandort ausgelegt und nicht mandantenfähig. Die Anwendung allein kann weder Hosting-Standort und Auftragsverarbeitung noch schulische Rechtsgrundlagen, Betriebsprozesse, Wiederherstellbarkeit oder eine schulische Freigabe garantieren.

## Mindest-Gates der Checkliste

| Gate | Aktueller Produkt-/Nachweisstand | Vor Produktivbetrieb noch erforderlich |
| --- | --- | --- |
| G1 – Zugriff | Rollen-/Rechteprüfungen, CSRF-Schutz, sichere Session-Cookies bei HTTPS, Session-ID-Erneuerung sowie Inaktivitäts- und Maximallaufzeit sind im Anwendungscode vorhanden. | MFA und Login-Rate-Limiting für privilegierte Konten fehlen. Eine dokumentierte Rollenmatrix und vollständige serverseitige Autorisierungstests sind nicht als Nachweis vorhanden. |
| G2 – Anwendung | Sicherheitsheader einschließlich CSP, PHP-Syntax-/Session-Prüfung, CSP-Interaktionstests und ein CodeQL-Workflow sind ergänzt. | Workflow-Ergebnisse prüfen und kritische Befunde beheben. SCA/DAST und unabhängiger Penetrationstest sind nicht nachgewiesen; es gibt kein PHP-Abhängigkeitsmanifest. Das Audit-Protokoll liegt in derselben Datenbank und ist nicht manipulationsgeschützt. |
| G3 – Daten | Explizite Sichtbarkeitsfreigaben bestehen für Noten und Elternprofile. | Vollständigen Datenfluss, Aufbewahrung/Löschung, Export- und Löschtests, Verschlüsselung gespeicherter Daten und Schlüsselverwaltung nachweisen. Der JSON-Backup-Export ist nicht durch STAVO verschlüsselt. |
| G4 – Betrieb | Ein Admin-Export und eine Anwendungssperre sind vorhanden. | Verschlüsselte/offsite Backups, erfolgreicher Restore-Test, Monitoring, Incident-/Notfallplan sowie festgelegte RPO/RTO sind für den konkreten Betreiber nicht nachgewiesen. |
| G5 – Datenschutz | Die Anwendung unterstützt konfigurierbare Daten und Konten. | Schule/Betreiber klären Zwecke und Rechtsgrundlagen, AVV falls erforderlich, TOM, Unterauftragnehmer und die Notwendigkeit einer DSFA. Diese Entscheidungen kann die Anwendung nicht treffen. |
| G6 – Freigabe | Keine pauschale NRW-Einzelzulassung wird behauptet. | Dokumentierte Entscheidung der für den konkreten Einsatz zuständigen schulischen Stellen. |

Die Automationsdateien richten CodeQL ein, sie sind **kein** bereits ausgeführter Scanbericht und ersetzen weder DAST noch einen unabhängigen Test. Der CodeQL-Lauf muss nach GitHub-Aktivierung tatsächlich erfolgreich durchlaufen und geprüft werden.

## Bekannte Datenflüsse und Grenzen

- Browser kommuniziert mit dem installierten Webserver; TLS, Zertifikate und Transportverschlüsselung müssen vom Betreiber eingerichtet und geprüft werden.
- Die Anwendung nutzt eine MySQL-/MariaDB-Datenbank. STAVO erzwingt keine Verschlüsselung der Datenbankdateien oder Backups im Ruhezustand.
- Die Release-Prüfung fragt bei ausdrücklicher Nutzung durch eine Admin-Person die GitHub-Release-API im Browser ab. Dabei erhält GitHub Verbindungsmetadaten, aber keine STAVO-Schuldaten.
- Je nach aktivierten Bereichen können Konten, Rollen, Schüler-/Elternzuordnungen, Geburtsdaten, Fotos, Anwesenheit, Entschuldigungsgründe, Noten, Hausaufgabenabgaben und interne Mitteilungen verarbeitet werden. Die Schule muss die tatsächlich aktivierten Zwecke und Datenarten dokumentieren.
- Der JSON-Backup-Export kann personenbezogene Daten und Fotos enthalten und ist nicht von STAVO verschlüsselt. Zugriff, Transport, Aufbewahrung und sichere Löschung müssen Betreiber-seitig geschützt werden.
- Audit-Einträge werden in der Anwendungsdatenbank gespeichert. STAVO stellt dafür weder eine unveränderliche externe Ablage noch eine kryptografische Manipulationserkennung bereit.
- Die Notfallsperre sperrt den Zugriff innerhalb der Anwendung. Sie schützt nicht automatisch statische Dateien, Server, Datenbank oder Netzwerk und alarmiert keine externen Stellen.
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
