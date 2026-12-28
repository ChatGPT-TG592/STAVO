<?php
declare(strict_types=1);

require dirname(__DIR__) . '/db_config.php';

function expectSchoolRegion(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$countries = stavoCountryOptions();
$catalog = stavoSchoolRegionCatalog();
$expectedCounts = ['DE' => 16, 'AT' => 9, 'FR' => 18, 'LU' => 12, 'US' => 51, 'GB' => 12, 'PL' => 16];
expectSchoolRegion(
    array_keys($catalog) === array_keys($countries),
    'Für jedes unterstützte Land muss eine eigene Regionsliste existieren.'
);

foreach ($expectedCounts as $country => $count) {
    $regions = stavoSchoolRegionOptions($country);
    expectSchoolRegion(
        count($regions) === $count + ($country === 'DE' ? 0 : 1),
        'Falsche Anzahl an Regionsoptionen für ' . $country . '.'
    );
    foreach ($regions as $regionName) {
        expectSchoolRegion(
            !in_array($regionName, $countries, true),
            'Ein Ländername wird fälschlich als Bundesland oder Region angeboten.'
        );
    }
    expectSchoolRegion(
        stavoSchoolRegionFieldLabel($country) !== 'Bundesland / Region der Schule',
        'Regionsfeld muss für das ausgewählte Land passend benannt sein.'
    );
}

expectSchoolRegion(
    count($catalog['DE']) === 16
    && !isset($catalog['DE']['AT'])
    && !isset($catalog['DE']['FR'])
    && !isset($catalog['DE']['US']),
    'Die deutsche Bundeslandliste darf keine Länderoptionen enthalten.'
);
expectSchoolRegion(
    stavoSchoolRegionFieldLabel('DE') === 'Bundesland der Schule'
    && stavoSchoolRegionFieldLabel('US') === 'Bundesstaat / District der Schule',
    'Das Regionsfeld verwendet nicht die passende Bezeichnung.'
);

$regionData = json_decode(stavoSchoolRegionOptionsJson(), true, 32, JSON_THROW_ON_ERROR);
expectSchoolRegion(
    isset($regionData['regions']['AT']['AT-1'], $regionData['regions']['US']['US-CA'])
    && ($regionData['labels']['FR'] ?? '') === 'Region der Schule',
    'Dynamische Länder-/Region-Auswahl ist nicht vollständig.'
);

$setupSource = file_get_contents(dirname(__DIR__) . '/db_config.php');
$adminSource = file_get_contents(dirname(__DIR__) . '/admin.php');
$localizationSource = file_get_contents(dirname(__DIR__) . '/assets/localization.js');
expectSchoolRegion(
    is_string($setupSource)
    && str_contains($setupSource, 'stavoSchoolRegionOptions($schoolCountry)')
    && str_contains($setupSource, 'stavoSchoolRegionOptionsJson()'),
    'Ersteinrichtung verwendet keine landesabhängige Regionsauswahl.'
);
expectSchoolRegion(
    is_string($adminSource)
    && str_contains($adminSource, 'stavoSchoolRegionOptions((string) ($settings[\'school_country\'] ?? \'DE\'))')
    && str_contains($adminSource, 'assets/localization.js'),
    'Systemeinstellungen verwenden keine dynamische Regionsauswahl.'
);
expectSchoolRegion(
    is_string($localizationSource)
    && str_contains($localizationSource, 'school_region')
    && str_contains($localizationSource, "addEventListener('change'"),
    'Länderwechsel aktualisiert die Regionsoptionen nicht.'
);

$previousErrorLog = ini_set('error_log', '/dev/null');
if ($previousErrorLog !== false) {
    $safeSetupMessage = stavoSetupFailureMessage(
        new RuntimeException(
            "Datenbankverbindung fehlgeschlagen: SQLSTATE[HY000][1045] Access denied; password=do-not-display"
        )
    );
    ini_set('error_log', $previousErrorLog);
    expectSchoolRegion(
        str_contains($safeSetupMessage, 'Datenbank-Host')
        && !str_contains($safeSetupMessage, 'SQLSTATE')
        && !str_contains($safeSetupMessage, 'do-not-display'),
        'Datenbankfehler dürfen SQL-Interna oder Passwörter nicht in der Setup-Meldung offenlegen.'
    );
}

echo "School region checks passed.\n";
