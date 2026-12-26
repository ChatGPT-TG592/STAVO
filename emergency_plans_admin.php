<?php
declare(strict_types=1);

require_once __DIR__ . '/db_config.php';
mosaicStartSession();

if (!ensureMosaicConfiguredOrRenderSetup()) {
    exit;
}

$db = mosaicDb();
$savedAppVersion = mosaicSyncAppVersion($db, MOSAIC_APP_VERSION);
$currentUser = isset($_SESSION['mosaic_db_user']) && is_string($_SESSION['mosaic_db_user'])
    ? strtolower(trim($_SESSION['mosaic_db_user']))
    : '';
if ($currentUser === '') {
    header('Location: admin.php');
    exit;
}
if (!mosaicHasPermission($db, $currentUser, 'system.manage')) {
    http_response_code(403);
    exit('Keine Berechtigung zum Verwalten der Notfallpläne.');
}

function emergencyPlanEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function emergencyPlanCsrfToken(): string
{
    if (empty($_SESSION['emergency_plan_csrf'])) {
        $_SESSION['emergency_plan_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['emergency_plan_csrf'];
}

function emergencyPlanText(string $key, int $maxLength, bool $required = false): string
{
    $rawValue = $_POST[$key] ?? '';
    if (!is_string($rawValue)) {
        throw new InvalidArgumentException('Ungültige Eingabe.');
    }
    $value = trim($rawValue);
    if (($required && $value === '') || mb_strlen($value, 'UTF-8') > $maxLength) {
        throw new InvalidArgumentException('Bitte Pflichtfelder ausfüllen und die erlaubte Textlänge beachten.');
    }
    return $value;
}

$errors = [];
$statusNotice = is_string($_GET['status'] ?? null) ? $_GET['status'] : '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = $_POST['csrf_token'] ?? '';
    if (!is_string($csrf) || !hash_equals(emergencyPlanCsrfToken(), $csrf)) {
        $errors[] = 'Sicherheitstoken ungültig. Bitte Seite neu laden.';
    } else {
        try {
            $action = $_POST['action'] ?? '';
            $id = $_POST['plan_id'] ?? '';
            if ($action === 'save_plan') {
                if (!is_string($id) || ($id !== '' && !preg_match('/^[a-f0-9]{32}$/', $id))) {
                    throw new InvalidArgumentException('Ungültiger Plan.');
                }
                $situation = emergencyPlanText('situation', 120, true);
                $title = emergencyPlanText('title', 160, true);
                $source = emergencyPlanText('official_source', 255);
                $purpose = emergencyPlanText('purpose', 5000);
                $procedure = emergencyPlanText('procedure_text', 20000);
                $communication = emergencyPlanText('communication', 8000);
                $db->beginTransaction();
                try {
                    if ($id === '') {
                        $id = bin2hex(random_bytes(16));
                        $stmt = $db->prepare(
                            "INSERT INTO `mosaic_emergency_plans`
                             (`id`, `situation`, `title`, `official_source`, `purpose`, `procedure_text`, `communication`, `status`, `created_by`, `updated_by`)
                             VALUES (:id, :situation, :title, :source, :purpose, :procedure, :communication, 'draft', :created_by, :updated_by)"
                        );
                        $stmt->execute([
                            ':id' => $id,
                            ':situation' => $situation,
                            ':title' => $title,
                            ':source' => $source,
                            ':purpose' => $purpose,
                            ':procedure' => $procedure,
                            ':communication' => $communication,
                            ':created_by' => $currentUser,
                            ':updated_by' => $currentUser,
                        ]);
                        mosaicWriteAuditLog($db, $currentUser, 'emergency.plan.create', 'emergency_plan', $id, $title);
                    } else {
                        $stmt = $db->prepare(
                            "UPDATE `mosaic_emergency_plans`
                             SET `situation` = :situation, `title` = :title, `official_source` = :source,
                                 `purpose` = :purpose, `procedure_text` = :procedure, `communication` = :communication,
                                 `status` = 'draft', `updated_by` = :updated_by, `approved_by` = NULL, `approved_at` = NULL
                             WHERE `id` = :id"
                        );
                        $stmt->execute([
                            ':id' => $id,
                            ':situation' => $situation,
                            ':title' => $title,
                            ':source' => $source,
                            ':purpose' => $purpose,
                            ':procedure' => $procedure,
                            ':communication' => $communication,
                            ':updated_by' => $currentUser,
                        ]);
                        if ($stmt->rowCount() === 0) {
                            $existsStmt = $db->prepare("SELECT 1 FROM `mosaic_emergency_plans` WHERE `id` = :id LIMIT 1");
                            $existsStmt->execute([':id' => $id]);
                            if (!$existsStmt->fetchColumn()) {
                                throw new InvalidArgumentException('Der Notfallplan wurde nicht gefunden.');
                            }
                        }
                        mosaicWriteAuditLog($db, $currentUser, 'emergency.plan.edit', 'emergency_plan', $id, 'Plan geändert; Freigabe zurückgesetzt');
                    }
                    $db->commit();
                } catch (Throwable $e) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    throw $e;
                }
            } elseif ($action === 'approve_plan' || $action === 'archive_plan') {
                if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/', $id)) {
                    throw new InvalidArgumentException('Ungültiger Plan.');
                }
                $db->beginTransaction();
                try {
                    if ($action === 'approve_plan') {
                        $checkStmt = $db->prepare(
                            "SELECT `title`, `official_source`, `purpose`, `procedure_text`
                             FROM `mosaic_emergency_plans` WHERE `id` = :id LIMIT 1 FOR UPDATE"
                        );
                        $checkStmt->execute([':id' => $id]);
                        $plan = $checkStmt->fetch();
                        if (!$plan) {
                            throw new InvalidArgumentException('Der Notfallplan wurde nicht gefunden.');
                        }
                        if (
                            trim((string) $plan['official_source']) === ''
                            || trim((string) $plan['purpose']) === ''
                            || trim((string) $plan['procedure_text']) === ''
                        ) {
                            throw new InvalidArgumentException('Für die Freigabe sind Quelle, Zweck und Ablauf erforderlich.');
                        }
                        $saveStmt = $db->prepare(
                            "UPDATE `mosaic_emergency_plans`
                             SET `status` = 'approved', `approved_by` = :user, `approved_at` = CURRENT_TIMESTAMP
                             WHERE `id` = :id"
                        );
                        $saveStmt->execute([':user' => $currentUser, ':id' => $id]);
                        mosaicWriteAuditLog($db, $currentUser, 'emergency.plan.approve', 'emergency_plan', $id, (string) $plan['title']);
                    } else {
                        $saveStmt = $db->prepare(
                            "UPDATE `mosaic_emergency_plans`
                             SET `status` = 'archived', `approved_by` = NULL, `approved_at` = NULL, `updated_by` = :user
                             WHERE `id` = :id"
                        );
                        $saveStmt->execute([':user' => $currentUser, ':id' => $id]);
                        if ($saveStmt->rowCount() === 0) {
                            $existsStmt = $db->prepare("SELECT 1 FROM `mosaic_emergency_plans` WHERE `id` = :id LIMIT 1");
                            $existsStmt->execute([':id' => $id]);
                            if (!$existsStmt->fetchColumn()) {
                                throw new InvalidArgumentException('Der Notfallplan wurde nicht gefunden.');
                            }
                        }
                        mosaicWriteAuditLog($db, $currentUser, 'emergency.plan.archive', 'emergency_plan', $id, 'Plan archiviert');
                    }
                    $db->commit();
                } catch (Throwable $e) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }
                    throw $e;
                }
            } else {
                throw new InvalidArgumentException('Unbekannte Aktion.');
            }

            header('Location: emergency_plans_admin.php?status=saved');
            exit;
        } catch (InvalidArgumentException $e) {
            $errors[] = $e->getMessage();
        } catch (Throwable $e) {
            error_log('School portal emergency plan admin failed: ' . $e->getMessage());
            $errors[] = 'Speichern fehlgeschlagen. Bitte Datenbankzugriff prüfen und erneut versuchen.';
        }
    }
}

$editId = is_string($_GET['edit'] ?? null) ? $_GET['edit'] : '';
$editingPlan = null;
if ($editId !== '') {
    if (preg_match('/^[a-f0-9]{32}$/', $editId)) {
        $editStmt = $db->prepare("SELECT * FROM `mosaic_emergency_plans` WHERE `id` = :id LIMIT 1");
        $editStmt->execute([':id' => $editId]);
        $editingPlan = $editStmt->fetch() ?: null;
    }
    if (!$editingPlan) {
        $errors[] = 'Der ausgewählte Notfallplan wurde nicht gefunden.';
    }
}
$plans = $db->query(
    "SELECT `id`, `situation`, `title`, `official_source`, `status`, `updated_by`, `updated_at`, `approved_by`, `approved_at`
     FROM `mosaic_emergency_plans`
     ORDER BY `situation`, `title`
     LIMIT 200"
)->fetchAll();
$planStatusLabels = ['draft' => 'Entwurf', 'approved' => 'Freigegeben', 'archived' => 'Archiviert'];
$formPlan = $editingPlan ?: [];
?>
<!doctype html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Schulweite Notfallpläne (v<?= emergencyPlanEscape($savedAppVersion) ?>)</title>
  <link rel="stylesheet" href="assets/style.css">
  <style>
    .emergency-plans-page { display:grid; gap:18px; padding-top:24px; padding-bottom:64px; }
    .emergency-plans-page .hero-card { margin:0; }
    .emergency-plans-section h2 { margin:0 0 14px; color:var(--mosaic-plum); font-size:1.2rem; }
    .emergency-plans-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(220px,1fr)); gap:14px; }
    .emergency-plans-grid .field { margin:0; }
    .emergency-plans-actions { display:flex; flex-wrap:wrap; gap:8px; margin-top:14px; }
    .emergency-plans-warning { padding:10px 12px; border-left:4px solid #d59a2a; border-radius:8px; background:#fff7e6; color:#5c3b00; }
    .emergency-plans-list { display:grid; gap:12px; }
    .emergency-plan-row { display:flex; justify-content:space-between; align-items:flex-start; gap:16px; flex-wrap:wrap; }
    .emergency-plan-row h3 { margin:0 0 6px; color:var(--mosaic-plum); font-size:1.05rem; }
    .emergency-plan-meta { color:var(--mosaic-muted); font-size:.88rem; }
    .emergency-plan-badge { display:inline-block; padding:4px 9px; border-radius:999px; background:#f4e8f0; color:var(--mosaic-wine); font-size:.78rem; font-weight:700; }
    .emergency-plan-badge--approved { background:#e8f4ec; color:#245d38; }
    .emergency-plan-badge--archived { background:#eee; color:#555; }
  </style>
</head>
<body>
<header class="site-header">
  <div class="container header-inner">
    <a class="brand-link" href="admin.php">Schulportal · Notfallpläne · v<?= emergencyPlanEscape($savedAppVersion) ?></a>
    <nav aria-label="Notfallplan-Navigation">
      <ul class="nav-list">
        <li><a href="emergency_admin.php">Lageverwaltung</a></li>
        <li><a href="emergency_display.php">Mitarbeiter-Lagebild</a></li>
        <li><a href="admin.php">Team-Studio</a></li>
        <li><a href="admin.php?logout=1">Abmelden</a></li>
      </ul>
    </nav>
  </div>
</header>
<main class="container emergency-plans-page">
  <section class="hero">
    <div class="hero-card">
      <span class="hero-eyebrow">Schulportal · Freigabeverwaltung</span>
      <h1>Schulweite Notfallpläne</h1>
      <p>Lege Lagearten und die dazugehörigen, standortspezifischen Abläufe an. Inhalte erscheinen erst nach ausdrücklicher Freigabe im Mitarbeiter-Lagebild.</p>
    </div>
  </section>
  <?php if ($statusNotice === 'saved'): ?><div class="notice notice--ok">Notfallplan gespeichert.</div><?php endif; ?>
  <?php foreach ($errors as $error): ?><div class="notice notice--err"><?= emergencyPlanEscape($error) ?></div><?php endforeach; ?>

  <section class="surface emergency-plans-section">
    <h2><?= $editingPlan ? 'Notfallplan bearbeiten' : 'Notfallplan anlegen' ?></h2>
    <p class="emergency-plans-warning">Lagearten können als leere Entwürfe vorbereitet werden. Für eine Freigabe sind eine offizielle Quelle, der Geltungsbereich und der schulisch bestätigte Ablauf erforderlich. Änderungen an freigegebenen Plänen setzen deren Freigabe zurück; keine Mustermaßnahmen werden vorgegeben.</p>
    <form method="post">
      <input type="hidden" name="csrf_token" value="<?= emergencyPlanEscape(emergencyPlanCsrfToken()) ?>">
      <input type="hidden" name="action" value="save_plan">
      <input type="hidden" name="plan_id" value="<?= emergencyPlanEscape((string) ($formPlan['id'] ?? '')) ?>">
      <div class="emergency-plans-grid">
        <div class="field"><label for="plan_situation">Lageart / Kategorie</label><input id="plan_situation" name="situation" maxlength="120" required value="<?= emergencyPlanEscape((string) ($formPlan['situation'] ?? '')) ?>" placeholder="Schule legt die Lageart fest"></div>
        <div class="field"><label for="plan_title">Planname</label><input id="plan_title" name="title" maxlength="160" required value="<?= emergencyPlanEscape((string) ($formPlan['title'] ?? '')) ?>"></div>
        <div class="field"><label for="plan_source">Offizielle Quelle / Dokument</label><input id="plan_source" name="official_source" maxlength="255" value="<?= emergencyPlanEscape((string) ($formPlan['official_source'] ?? '')) ?>" placeholder="Dokumenttitel, Version oder interner Ablageort"></div>
      </div>
      <div class="field"><label for="plan_purpose">Geltungsbereich / Zweck</label><textarea id="plan_purpose" name="purpose" rows="3" maxlength="5000"><?= emergencyPlanEscape((string) ($formPlan['purpose'] ?? '')) ?></textarea></div>
      <div class="field"><label for="plan_procedure">Freigegebener Ablauf</label><textarea id="plan_procedure" name="procedure_text" rows="8" maxlength="20000"><?= emergencyPlanEscape((string) ($formPlan['procedure_text'] ?? '')) ?></textarea></div>
      <div class="field"><label for="plan_communication">Interne Kommunikation / Kontaktwege</label><textarea id="plan_communication" name="communication" rows="4" maxlength="8000"><?= emergencyPlanEscape((string) ($formPlan['communication'] ?? '')) ?></textarea></div>
      <div class="emergency-plans-actions">
        <button class="btn" type="submit">Als Entwurf speichern</button>
        <?php if ($editingPlan): ?><a class="btn btn-sm" href="emergency_plans_admin.php">Bearbeitung abbrechen</a><?php endif; ?>
      </div>
    </form>
  </section>

  <section class="surface emergency-plans-section">
    <h2>Planbestand</h2>
    <?php if ($plans === []): ?>
      <p>Noch keine Lagearten oder Pläne hinterlegt. Füge die offiziellen Inhalte der Schule ein, bevor ein Plan freigegeben wird.</p>
    <?php else: ?>
      <div class="emergency-plans-list">
        <?php foreach ($plans as $plan): ?>
          <?php $planStatus = (string) $plan['status']; ?>
          <article class="surface emergency-plan-row">
            <div>
              <span class="emergency-plan-badge <?= $planStatus === 'approved' ? 'emergency-plan-badge--approved' : ($planStatus === 'archived' ? 'emergency-plan-badge--archived' : '') ?>"><?= emergencyPlanEscape($planStatusLabels[$planStatus] ?? 'Unbekannt') ?></span>
              <h3><?= emergencyPlanEscape((string) $plan['situation']) ?> · <?= emergencyPlanEscape((string) $plan['title']) ?></h3>
              <div class="emergency-plan-meta">Quelle: <?= emergencyPlanEscape((string) $plan['official_source']) ?> · Bearbeitet von <?= emergencyPlanEscape((string) $plan['updated_by']) ?> am <?= emergencyPlanEscape((string) $plan['updated_at']) ?></div>
              <?php if ($planStatus === 'approved'): ?><div class="emergency-plan-meta">Freigegeben von <?= emergencyPlanEscape((string) $plan['approved_by']) ?> am <?= emergencyPlanEscape((string) $plan['approved_at']) ?></div><?php endif; ?>
            </div>
            <div class="emergency-plans-actions">
              <a class="btn btn-sm" href="emergency_plans_admin.php?edit=<?= emergencyPlanEscape((string) $plan['id']) ?>">Bearbeiten</a>
              <?php if ($planStatus !== 'approved'): ?>
                <form method="post">
                  <input type="hidden" name="csrf_token" value="<?= emergencyPlanEscape(emergencyPlanCsrfToken()) ?>">
                  <input type="hidden" name="action" value="approve_plan">
                  <input type="hidden" name="plan_id" value="<?= emergencyPlanEscape((string) $plan['id']) ?>">
                  <button class="btn btn-sm" type="submit">Freigeben</button>
                </form>
              <?php endif; ?>
              <?php if ($planStatus !== 'archived'): ?>
                <form method="post" onsubmit="return confirm('Plan archivieren?');">
                  <input type="hidden" name="csrf_token" value="<?= emergencyPlanEscape(emergencyPlanCsrfToken()) ?>">
                  <input type="hidden" name="action" value="archive_plan">
                  <input type="hidden" name="plan_id" value="<?= emergencyPlanEscape((string) $plan['id']) ?>">
                  <button class="btn btn-sm btn-danger" type="submit">Archivieren</button>
                </form>
              <?php endif; ?>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>
</main>
</body>
</html>
