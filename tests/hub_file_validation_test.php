<?php
declare(strict_types=1);

require dirname(__DIR__) . '/hub_files.php';

function expectHubFileValidation(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$temporaryPath = tempnam(sys_get_temp_dir(), 'stavo-hub-file-');
if (!is_string($temporaryPath)) {
    throw new RuntimeException('Temporäre Testdatei konnte nicht erstellt werden.');
}

try {
    file_put_contents($temporaryPath, "Schulmaterial\n");
    $metadata = stavoHubFileMetadata($temporaryPath, '../../material.txt');
    expectHubFileValidation(
        $metadata['original_name'] === 'material.txt'
        && $metadata['mime_type'] === 'text/plain'
        && $metadata['file_size'] === strlen("Schulmaterial\n"),
        'Erlaubte Dateien müssen mit sicherem Dateinamen und MIME-Typ erkannt werden.'
    );

    $rejectedExtension = false;
    try {
        stavoHubFileMetadata($temporaryPath, 'payload.php');
    } catch (InvalidArgumentException) {
        $rejectedExtension = true;
    }
    expectHubFileValidation($rejectedExtension, 'Ausführbare Dateiendungen dürfen nicht hochgeladen werden.');

    $rejectedMismatch = false;
    try {
        stavoHubFileMetadata($temporaryPath, 'fake.pdf');
    } catch (InvalidArgumentException) {
        $rejectedMismatch = true;
    }
    expectHubFileValidation($rejectedMismatch, 'Die Dateiendung muss zum erkannten Inhaltstyp passen.');

    expectHubFileValidation(
        stavoHubCanViewFileAudience('students', 'student', true, false, false, false)
        && !stavoHubCanViewFileAudience('staff', 'student', true, false, false, false)
        && stavoHubCanViewFileAudience('parents', 'parent', true, false, false, false)
        && !stavoHubCanViewFileAudience('students', 'parent', true, false, false, false)
        && stavoHubCanViewFileAudience('staff', 'teacher', true, false, true, true)
        && stavoHubCanViewFileAudience('students', 'teacher', true, true, true, true)
        && !stavoHubCanViewFileAudience('all', 'student', false, false, false, false),
        'Dateizugriff muss sowohl die angemeldete Rolle als auch die gewählte Zielgruppe prüfen.'
    );
} finally {
    unlink($temporaryPath);
}

echo "Hub file validation checks passed.\n";
