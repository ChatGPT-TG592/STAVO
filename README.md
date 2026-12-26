# STAVO (Version 2.3.7)

STAVO ist ein generisches, schulweit konfigurierbares Portal für einen eigenständigen Schulstandort pro Installation. Die bisherigen Beratungs- und Klassenbuchfunktionen bleiben als konfigurierbarer Bereich erhalten; die Anwendung ist nicht mandantenfähig. Jede Schule betreibt ihre eigene Installation und Datenbank.
- **Startseite (`index.php`):** Sonderankündigung, Hero-Bereich, Monatskalender & Termine sowie dynamischer Block-Baukasten (Text, Karten, FAQ).
- **Team-Studio (`admin.php`):** Rollen- und rechtegestütztes Backend (`mosaic_users`, `mosaic_permissions`, `mosaic_role_permissions`, `mosaic_user_permissions`) für Übersicht, Kalender, Pausenplan, Schüler & Eltern, Klassenbuch, Monitor-Board, Ankündigungen, Baukasten, Design/Texte, Accounts sowie JSON-Backup & Schema-Migrationen.
- **Lehrer-Portal (`teachers.php`):** Eigener geschützter Bereich für Lehrkräfte (`role = teacher`) zur Pflege der Pausenbesetzung (`mosaic_break_duty`) und des Safe-Space-Klassenbuchs (`mosaic_classbook_entries`).
- **Schüler- & Elternbereich (`student_parent.php`):** Rollenbasierter Bereich für `student` und `parent` mit zugeordneten Profilen sowie für die jeweilige Gruppe freigegebenen Klassenbuch-Einträgen.
- **Team & Hilfe (`mosaic_hub.php`):** Ressourcen- & Hilfeverzeichnis, vertrauliche Gesprächsanfragen (`mosaic_support_requests`) sowie für Team/Lehrkräfte Aufgaben (`mosaic_tasks`), interne Mitteilungen (`mosaic_messages`) und Raumreservierungen (`mosaic_rooms`, `mosaic_room_bookings`).
- **Monitor-Board (`display.php`):** Kiosk-/Flur-/Lehrerzimmer-Ansicht mit automatischer Folienrotation (`split`) oder Gesamtübersicht (`grid`), Zielgruppenfilter (`all`, `public`, `teachers`) und anstehenden Terminen.
- **Stunden- & Vertretungsplan (`plan.php`):** Öffentlicher Wochenplan nach Klasse mit Einzel-/Doppelstunden, einer datumsbezogenen Vertretungsübersicht für alle Klassen und einstellbaren Zeiten für neun Stunden; Pflege im geschützten Team-Studio über `plan_admin.php`.
- **Notfallpläne & Lagebild (`emergency_plans_admin.php`, `emergency_admin.php`, `emergency_display.php`):** Standortbezogene, bearbeitbare Planentwürfe mit Quellenangabe und expliziter Freigabe. Der Mitarbeiter-Bildschirm ist nur mit `emergency.view` erreichbar; Verwaltung und Freigabe benötigen `system.manage`. Keine Einsatzanweisungen sind vorbefüllt. Offizielle Schulabläufe haben Vorrang.
- **GitHub-Releaseprüfung:** Im Bereich „Backup & Migration“ kann die neueste stabile Version geprüft und das GitHub-Release geöffnet werden. Installation bleibt bewusst manuell.
- **Datenbank-Änderungserkennung:** Der Auto-Abgleich vergleicht Inhalte aller STAVO-Tabellen, sodass auch direkte Änderungen an bestehenden Datensätzen erkannt werden.
- **Barrierefreiheit & Kennzahlen (`portal_insights.php`):** Session-basierte Anzeigeoptionen (größere Schrift, stärkerer Kontrast, Bewegungsreduktion), aggregierte Kennzahlen (`dashboard.view`) und Audit-Protokoll (`audit.view`).

## Ersteinrichtung & Datenbank
1. Webserver mit PHP 8.1+ (PDO MySQL) und MariaDB/MySQL bereitstellen.
2. Beim ersten Aufruf einer Seite startet automatisch die Ersteinrichtung (`ensureMosaicConfiguredOrRenderSetup()`). Alternativ können Umgebungsvariablen (`MOSAIC_DB_HOST`, `MOSAIC_DB_NAME`, `MOSAIC_DB_USER`, `MOSAIC_DB_PASS`) gesetzt werden.
3. Nach Eingabe der Datenbankdaten und des ersten Admin-Accounts werden die Tabellen sowie Schema-Migrationen bis Version **11** automatisch angelegt.
4. Seitentitel, Schulname, Logos, rechtliche Angaben und Inhalte sind im Team-Studio standortbezogen einzurichten. Das System benötigt PHP 8.1+ und MariaDB/MySQL; ein Raspberry Pi kann als selbst gehosteter Server dienen, sofern er diese Laufzeit und eine verlässliche Strom-/Netzwerkversorgung bereitstellt. Eine Installation ist für jeweils einen Schulstandort vorgesehen.

Die sichtbare Produktmarke lautet **STAVO**. Das Standardlogo und der Banner liegen unter `assets/STAVO Logo.png` und `assets/STAVO Banner.png`. Interne Dateinamen, Datenbanktabellen und Umgebungsvariablen mit dem bisherigen `mosaic`-Präfix bleiben aus Kompatibilitätsgründen bestehen.