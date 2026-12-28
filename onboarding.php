<?php
declare(strict_types=1);

require_once __DIR__ . '/db_config.php';
stavoStartSession();
header('Cache-Control: no-store, private');

if (!ensureStavoConfiguredOrRenderSetup()) {
    exit;
}

$contexts = [
    'stavo_db_user' => ['portal' => 'admin.php', 'label' => 'Team-Studio'],
    'stavo_teacher_user' => ['portal' => 'teachers.php', 'label' => 'Lehrer-Portal'],
    'stavo_hub_user' => ['portal' => 'stavo_hub.php', 'label' => 'Team & Hilfe'],
    'stavo_sp_user' => ['portal' => 'student_parent.php', 'label' => 'Schüler- & Elternbereich'],
];
$username = null;
$portal = 'index.php';
foreach ($contexts as $context => $details) {
    if (is_string($_SESSION[$context] ?? null) && trim($_SESSION[$context]) !== '') {
        $username = strtolower(trim($_SESSION[$context]));
        $portal = $details['portal'];
        break;
    }
}
if ($username === null) {
    header('Location: index.php', true, 303);
    exit;
}

$db = stavoDb();
$accountStmt = $db->prepare(
    "SELECT `id`, `role` FROM `stavo_users`
     WHERE LOWER(`username`) = :username AND `active` = 1 LIMIT 1"
);
$accountStmt->execute([':username' => $username]);
$account = $accountStmt->fetch();
if (!is_array($account)) {
    header('Location: index.php', true, 303);
    exit;
}
$userId = (int) $account['id'];
$role = strtolower((string) $account['role']);
$roleLabel = match ($role) {
    'admin' => 'Administration',
    'teacher' => 'Lehrkraft',
    'student' => 'Schüler:in',
    'parent' => 'Elternkonto',
    default => 'Schulteam / eigene Personalrolle',
};

if (in_array($role, ['student', 'parent'], true)) {
    $portal = 'student_parent.php';
} elseif (stavoHasPermission($db, $username, 'teacher.portal.view')) {
    $portal = 'teachers.php';
} elseif (stavoHasPermission($db, $username, 'system.manage')) {
    $portal = 'admin.php';
} elseif (stavoHasPermission($db, $username, 'hub.resources.view')) {
    $portal = 'stavo_hub.php';
}

$steps = [
    [
        'title' => 'Orientierung: Startseite und Navigation',
        'intro' => 'Auf der Startseite findest du schulweite Informationen, Termine und – wenn von der Schule aktiviert – weitere öffentliche Bereiche.',
        'items' => [
            'Nutze die Navigation, um zwischen Startseite, Plan, Team & Hilfe und deinem freigegebenen Portal zu wechseln.',
            'Welche Bereiche sichtbar und nutzbar sind, hängt von der Konfiguration deiner Schule ab.',
            'Die STAVO-Kopfzeile führt zur Startseite; das Handbuch bleibt jederzeit erreichbar.',
        ],
    ],
    [
        'title' => 'Dein Konto bestimmt deine Möglichkeiten',
        'intro' => 'Gruppen und Berechtigungen legen fest, welche Daten und Aktionen dein Konto verwenden darf.',
        'items' => [
            'Melde dich nur mit deinem eigenen Konto an und teile weder Passwort noch Wiederherstellungscodes.',
            'Ein fehlender Menüpunkt bedeutet nicht unbedingt einen Fehler: Das Modul kann ausgeschaltet sein oder dein Konto besitzt dafür keine Berechtigung.',
            'Dein von der Schule vorgesehener Einstieg: ' . $roleLabel . ' · <a href="' . htmlspecialchars($portal, ENT_QUOTES, 'UTF-8') . '">Bereich öffnen</a>.',
        ],
    ],
    [
        'title' => 'Schuldaten sicher behandeln',
        'intro' => 'In STAVO können personenbezogene und schulinterne Informationen verarbeitet werden. Greife nur auf Daten zu, die du für deine Aufgabe benötigst.',
        'items' => [
            'Nutze auf gemeinsam verwendeten Geräten keine gespeicherten Passwörter und melde dich nach der Arbeit ab.',
            'Lade personenbezogene Daten nicht in private Cloud-Dienste oder unfreigegebene Apps herunter.',
            'Melde verdächtige Vorgänge, verlorene Geräte oder versehentliche Offenlegungen sofort nach dem schulischen Meldeweg.',
            'Die PWA kann eine Offline-Infoseite zeigen; persönliche STAVO-Daten werden dadurch nicht offline verfügbar.',
        ],
    ],
    [
        'title' => 'Hilfe finden und richtig reagieren',
        'intro' => 'Das integrierte Handbuch erklärt die Bereiche, typische Abläufe und Grenzen der Plattform.',
        'items' => [
            '<a href="handbook.php">Handbuch öffnen</a> · Suche dort den Abschnitt passend zu deiner Aufgabe.',
            'Bei Zugriffs- oder Kontofragen wende dich an die STAVO-Administration deiner Schule.',
            'STAVO-Monitorhinweise und die Notfallsperre sind keine Alarmierung von Einsatzkräften. Im echten Notfall gelten die offiziellen schulischen Abläufe und örtlichen Notrufwege.',
        ],
    ],
    [
        'title' => 'Abschluss: kurz prüfen',
        'intro' => 'Beantworte die Frage und bestätige, dass du weißt, wie du sicher mit deinem Konto und den Schuldaten umgehst.',
        'items' => [
            'Bei einem Bereich, den du für deine Aufgabe nicht verwenden darfst, solltest du nicht nach einem Umweg suchen, sondern deine Administration fragen.',
            'Mit dem Abschluss wird diese Einführung für dein Konto gespeichert. Das Handbuch bleibt weiterhin verfügbar.',
        ],
    ],
];

$progressStmt = $db->prepare(
    "INSERT IGNORE INTO `stavo_user_onboarding` (`user_id`) VALUES (:user_id)"
);
$progressStmt->execute([':user_id' => $userId]);
$progressStmt = $db->prepare(
    "SELECT `current_step`, `completed_version` FROM `stavo_user_onboarding`
     WHERE `user_id` = :user_id LIMIT 1"
);
$progressStmt->execute([':user_id' => $userId]);
$progress = $progressStmt->fetch();
if (is_array($progress) && (string) $progress['completed_version'] === STAVO_ONBOARDING_VERSION) {
    header('Location: ' . $portal, true, 303);
    exit;
}
$currentStep = min(max(0, (int) ($progress['current_step'] ?? 0)), count($steps) - 1);
$error = '';
if (!is_string($_SESSION['stavo_onboarding_csrf'] ?? null)) {
    $_SESSION['stavo_onboarding_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['stavo_onboarding_csrf'];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $providedToken = $_POST['csrf_token'] ?? null;
    if (!is_string($providedToken) || !hash_equals($csrfToken, $providedToken)) {
        http_response_code(400);
        $error = 'Sicherheitstoken ungültig. Bitte lade die Seite neu.';
    } else {
        $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
        if ($action === 'next' || $action === 'back') {
            $nextStep = stavoOnboardingStepAfter($currentStep, $action, count($steps));
            if ($nextStep === null) {
                http_response_code(400);
                $error = 'Dieser Schritt kann nicht übersprungen werden.';
            } else {
                $update = $db->prepare(
                    "UPDATE `stavo_user_onboarding`
                     SET `current_step` = :step
                     WHERE `user_id` = :user_id AND `completed_version` <> :version"
                );
                $update->execute([
                    ':step' => $nextStep,
                    ':user_id' => $userId,
                    ':version' => STAVO_ONBOARDING_VERSION,
                ]);
                header('Location: onboarding.php', true, 303);
                exit;
            }
        } elseif (
            $action === 'complete'
            && $currentStep === count($steps) - 1
            && ($_POST['answer'] ?? '') === 'ask_school_admin'
            && ($_POST['understood'] ?? '') === 'yes'
        ) {
            $complete = $db->prepare(
                "UPDATE `stavo_user_onboarding`
                 SET `completed_version` = :version, `current_step` = :step, `completed_at` = CURRENT_TIMESTAMP
                 WHERE `user_id` = :user_id"
            );
            $complete->execute([
                ':version' => STAVO_ONBOARDING_VERSION,
                ':step' => count($steps),
                ':user_id' => $userId,
            ]);
            unset($_SESSION['stavo_onboarding_csrf']);
            header('Location: ' . $portal, true, 303);
            exit;
        } else {
            http_response_code(400);
            $error = 'Bitte wähle die sichere Vorgehensweise aus und bestätige den Abschluss.';
        }
    }
}

$step = $steps[$currentStep];
$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$progressPercent = (int) round((($currentStep + 1) / count($steps)) * 100);
?>
<!doctype html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="#7254c6">
  <title>STAVO-Einführung · Schritt <?= $currentStep + 1 ?> von <?= count($steps) ?></title>
  <link rel="stylesheet" href="assets/style.css">
</head>
<body>
<header class="site-header">
  <div class="container header-inner">
    <a class="brand-link" href="index.php"><span class="brand-mark" aria-hidden="true">S</span><span>STAVO-Einführung<span class="brand-sub">Verpflichtender Einstieg für jedes Konto</span></span></a>
    <nav aria-label="Hilfe">
      <ul class="nav-list">
        <li><a href="handbook.php">Handbuch</a></li>
        <li><a href="<?= $escape($portal) ?>">Mein Bereich</a></li>
      </ul>
    </nav>
  </div>
</header>
<main class="container guide-wrap">
  <section class="surface guide-card" aria-labelledby="guide-title">
    <p class="tag">Schritt <?= $currentStep + 1 ?> von <?= count($steps) ?> · <?= $progressPercent ?> %</p>
    <div class="guide-progress" role="progressbar" aria-label="Fortschritt der Einführung" aria-valuemin="0" aria-valuemax="<?= count($steps) ?>" aria-valuenow="<?= $currentStep + 1 ?>">
      <span style="width:<?= $progressPercent ?>%"></span>
    </div>
    <h1 id="guide-title"><?= $escape($step['title']) ?></h1>
    <p class="guide-intro"><?= $step['intro'] ?></p>
    <?php if ($error !== ''): ?><div class="guide-error" role="alert"><?= $escape($error) ?></div><?php endif; ?>
    <ul class="guide-points">
      <?php foreach ($step['items'] as $item): ?><li><?= $item ?></li><?php endforeach; ?>
    </ul>
    <?php if ($currentStep === count($steps) - 1): ?>
      <form method="post" class="guide-form">
        <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
        <label for="guide-answer">Wenn du für einen STAVO-Bereich keine Berechtigung hast, was ist der richtige nächste Schritt?</label>
        <select id="guide-answer" name="answer" required>
          <option value="">Bitte auswählen</option>
          <option value="ask_school_admin">Die schulische STAVO-Administration fragen.</option>
          <option value="borrow_account">Ein anderes Konto verwenden.</option>
          <option value="share_link">Einen direkten Link oder Umweg suchen.</option>
        </select>
        <label class="guide-confirm"><input type="checkbox" name="understood" value="yes" required> Ich nutze nur mein eigenes Konto und beachte die schulischen Datenschutz- und Sicherheitsregeln.</label>
        <div class="guide-actions">
          <button class="btn btn-light" type="submit" name="action" value="back">Zurück</button>
          <button class="btn guide-primary" type="submit" name="action" value="complete">Einführung abschließen</button>
        </div>
      </form>
    <?php else: ?>
      <form method="post" class="guide-actions">
        <input type="hidden" name="csrf_token" value="<?= $escape($csrfToken) ?>">
        <?php if ($currentStep > 0): ?><button class="btn btn-light" type="submit" name="action" value="back">Zurück</button><?php endif; ?>
        <button class="btn guide-primary" type="submit" name="action" value="next">Weiter</button>
      </form>
    <?php endif; ?>
  </section>
</main>
</body>
</html>
