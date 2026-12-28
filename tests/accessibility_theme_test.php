<?php
declare(strict_types=1);

$css = file_get_contents(dirname(__DIR__) . '/assets/style.css');
if (!is_string($css)) {
    throw new RuntimeException('Haupt-Stylesheet konnte nicht gelesen werden.');
}

function themeColor(string $css, string $pattern, string $name): string
{
    if (preg_match($pattern, $css, $matches) !== 1) {
        throw new RuntimeException('Farbdefinition fehlt: ' . $name);
    }
    return strtolower($matches[1]);
}

function relativeLuminance(string $hex): float
{
    $channels = [];
    foreach ([1, 3, 5] as $offset) {
        $channel = hexdec(substr($hex, $offset, 2)) / 255;
        $channels[] = $channel <= 0.04045 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4;
    }
    return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
}

function contrastRatio(string $foreground, string $background): float
{
    $luminances = [relativeLuminance($foreground), relativeLuminance($background)];
    rsort($luminances);
    return ($luminances[0] + 0.05) / ($luminances[1] + 0.05);
}

$mutedCalendarColor = themeColor(
    $css,
    '/\.mini-cal-day--muted\s*\{[^}]*color:\s*(#[0-9a-f]{6})/i',
    'abgeschwächte Kalenderdaten'
);
if (contrastRatio($mutedCalendarColor, '#ffffff') < 4.5) {
    throw new RuntimeException('Kalenderdaten außerhalb des Monats unterschreiten den WCAG-AA-Kontrast.');
}

echo "Accessibility theme checks passed.\n";
