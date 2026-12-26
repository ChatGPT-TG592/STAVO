# Mosaic – Safe Space (Schulprojekt Carl-Krämer-Realschule Hilchenbach)

Web-Anwendung für den Safe Space der **Carl-Krämer-Realschule Hilchenbach** inklusive:
- **Startseite (`index.php`):** Sonderankündigung, Hero-Bereich, Monatskalender & Termine sowie dynamischer Block-Baukasten (Text, Karten, FAQ)[cite: 38].
- **Verwaltung (`admin.php`):** Rollen- und rechtegestütztes Backend (`mosaic_users`, `mosaic_permissions`, `mosaic_role_permissions`, `mosaic_user_permissions`) für Einstellungen, Termine, Display-Folien, Klassen & Schülerprofile, Klassenbuch und Benutzerkonten[cite: 38].
- **Lehrkräfte (`teachers.php`):** Bereich für Lehrkräfte zur Pflege des Safe-Space-Klassenbuchs (`mosaic_classbook_entries`) inklusive Namensauflösung und Klärung mehrdeutiger Treffer[cite: 38].
- **Schüler- & Elternbereich (`student_parent.php`):** Freigegebene Klassenbuch-Einträge für Schüler/innen und Eltern sowie Formular für Gesprächs- und Themenanfragen (`mosaic_support_requests`)[cite: 38].
- **Mosaic Hub (`mosaic_hub.php`):** Aufgaben (`mosaic_tasks`), interne Mitteilungen (`mosaic_messages`), Raumreservierungen (`mosaic_rooms`, `mosaic_room_bookings`), Ressourcen (`mosaic_resources`) und Gesprächsanfragen[cite: 38].
- **Display (`display.php`):** Präsentationsansicht mit Folienrotation, Zielgruppenfilter, anstehenden Terminen, Pausenübersicht und Live-Sync über `api_sync.php`[cite: 38].
- **Insights (`portal_insights.php`):** Kennzahlen sowie Aktivitäten- und Audit-Protokoll (`mosaic_audit_logs`)[cite: 38].

## Ersteinrichtung & Datenbank
1. Webserver mit PHP 8.1+ (PDO MySQL) und MariaDB/MySQL bereitstellen[cite: 38].
2. Beim ersten Aufruf startet automatisch die Ersteinrichtung (`ensureMosaicConfiguredOrRenderSetup()`); alternativ können Umgebungsvariablen (`MOSAIC_DB_HOST`, `MOSAIC_DB_NAME`, `MOSAIC_DB_USER`, `MOSAIC_DB_PASS`) genutzt werden[cite: 38].
3. Nach Eingabe der Datenbankdaten und des ersten Admin-Accounts werden Tabellen und Schema-Migrationen automatisch bis Version **5** ausgeführt[cite: 38].