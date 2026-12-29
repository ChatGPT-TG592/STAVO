<?php
declare(strict_types=1);

const STAVO_HUB_MAX_FILE_BYTES = 5 * 1024 * 1024;

function stavoHubCanViewFileAudience(
    string $audience,
    string $role,
    bool $canViewFiles,
    bool $canManageResources,
    bool $canViewMessages,
    bool $canSendMessages
): bool {
    if (!$canViewFiles) {
        return false;
    }

    return match ($audience) {
        'all' => true,
        'students' => $role === 'student' || $canManageResources,
        'parents' => $role === 'parent' || $canManageResources,
        'staff' => $canManageResources || $canViewMessages || $canSendMessages,
        default => false,
    };
}

function stavoHubFileMetadata(string $temporaryPath, string $clientFileName): array
{
    if (!is_file($temporaryPath) || !is_readable($temporaryPath)) {
        throw new InvalidArgumentException('Die Datei kann nicht gelesen werden.');
    }

    $fileSize = filesize($temporaryPath);
    if (!is_int($fileSize) || $fileSize < 1 || $fileSize > STAVO_HUB_MAX_FILE_BYTES) {
        throw new InvalidArgumentException('Dateien müssen vorhanden sein und dürfen höchstens 5 MB groß sein.');
    }

    $originalName = basename(str_replace('\\', '/', $clientFileName));
    $originalName = trim((string) preg_replace('/[\x00-\x1F\x7F]/', '', $originalName));
    if ($originalName === '' || !mb_check_encoding($originalName, 'UTF-8')) {
        throw new InvalidArgumentException('Der Dateiname ist ungültig.');
    }
    $originalName = mb_substr($originalName, 0, 180, 'UTF-8');

    $allowedTypes = [
        'pdf' => ['application/pdf'],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'webp' => ['image/webp'],
        'txt' => ['text/plain'],
        'csv' => ['text/csv', 'text/plain', 'application/csv'],
    ];
    $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $finfo->file($temporaryPath);
    if (!isset($allowedTypes[$extension]) || !is_string($mimeType) || !in_array($mimeType, $allowedTypes[$extension], true)) {
        throw new InvalidArgumentException('Erlaubt sind PDF, JPG, PNG, WebP, TXT und CSV-Dateien mit passendem Dateityp.');
    }

    return [
        'original_name' => $originalName,
        'mime_type' => $mimeType,
        'file_size' => $fileSize,
    ];
}
