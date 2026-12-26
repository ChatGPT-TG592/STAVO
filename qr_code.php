<?php
declare(strict_types=1);

function stavoQrGfMultiply(int $left, int $right): int
{
    $result = 0;
    while ($right > 0) {
        if (($right & 1) !== 0) {
            $result ^= $left;
        }
        $left <<= 1;
        if (($left & 0x100) !== 0) {
            $left ^= 0x11D;
        }
        $right >>= 1;
    }
    return $result;
}

function stavoQrReedSolomon(array $data, int $degree): array
{
    $generator = [1];
    $root = 1;
    for ($i = 0; $i < $degree; $i++) {
        $next = array_fill(0, count($generator) + 1, 0);
        foreach ($generator as $index => $coefficient) {
            $next[$index] ^= $coefficient;
            $next[$index + 1] ^= stavoQrGfMultiply($coefficient, $root);
        }
        $generator = $next;
        $root = stavoQrGfMultiply($root, 2);
    }

    $remainder = array_merge($data, array_fill(0, $degree, 0));
    for ($i = 0, $dataLength = count($data); $i < $dataLength; $i++) {
        $factor = $remainder[$i];
        if ($factor === 0) {
            continue;
        }
        foreach ($generator as $offset => $coefficient) {
            $remainder[$i + $offset] ^= stavoQrGfMultiply($coefficient, $factor);
        }
    }
    return array_slice($remainder, -$degree);
}

function stavoQrSetFunction(array &$matrix, array &$reserved, int $x, int $y, bool $dark): void
{
    $matrix[$y][$x] = $dark;
    $reserved[$y][$x] = true;
}

function stavoQrCodeSvg(string $text): string
{
    $length = strlen($text);
    if ($length > 134) {
        throw new LengthException('The verification URL is too long for the supported QR code size.');
    }
    $version = $length <= 106 ? 5 : 6;
    $size = 17 + 4 * $version;
    $blocks = $version === 5 ? [[108, 26]] : [[68, 18], [68, 18]];
    $dataCodewords = $version === 5 ? 108 : 136;

    $bits = [];
    $appendBits = static function (int $value, int $count) use (&$bits): void {
        for ($i = $count - 1; $i >= 0; $i--) {
            $bits[] = ($value >> $i) & 1;
        }
    };
    $appendBits(0x4, 4);
    $appendBits($length, 8);
    for ($i = 0; $i < $length; $i++) {
        $appendBits(ord($text[$i]), 8);
    }

    $capacity = $dataCodewords * 8;
    for ($i = 0, $terminatorLength = min(4, $capacity - count($bits)); $i < $terminatorLength; $i++) {
        $bits[] = 0;
    }
    while (count($bits) % 8 !== 0) {
        $bits[] = 0;
    }

    $data = [];
    for ($offset = 0, $bitCount = count($bits); $offset < $bitCount; $offset += 8) {
        $value = 0;
        for ($i = 0; $i < 8; $i++) {
            $value = ($value << 1) | $bits[$offset + $i];
        }
        $data[] = $value;
    }
    $padding = [0xEC, 0x11];
    while (count($data) < $dataCodewords) {
        $data[] = $padding[count($data) % 2];
    }

    $codewords = [];
    $offset = 0;
    $dataBlocks = [];
    $errorBlocks = [];
    foreach ($blocks as [$blockDataLength, $errorLength]) {
        $block = array_slice($data, $offset, $blockDataLength);
        $offset += $blockDataLength;
        $dataBlocks[] = $block;
        $errorBlocks[] = stavoQrReedSolomon($block, $errorLength);
    }
    $maxDataLength = max(array_map('count', $dataBlocks));
    $maxErrorLength = max(array_map('count', $errorBlocks));
    for ($i = 0; $i < $maxDataLength; $i++) {
        foreach ($dataBlocks as $block) {
            if (isset($block[$i])) {
                $codewords[] = $block[$i];
            }
        }
    }
    for ($i = 0; $i < $maxErrorLength; $i++) {
        foreach ($errorBlocks as $block) {
            if (isset($block[$i])) {
                $codewords[] = $block[$i];
            }
        }
    }

    $matrix = array_fill(0, $size, array_fill(0, $size, null));
    $reserved = array_fill(0, $size, array_fill(0, $size, false));
    $finderOrigins = [[0, 0], [$size - 7, 0], [0, $size - 7]];
    foreach ($finderOrigins as [$originX, $originY]) {
        for ($dy = -1; $dy <= 7; $dy++) {
            for ($dx = -1; $dx <= 7; $dx++) {
                $x = $originX + $dx;
                $y = $originY + $dy;
                if ($x < 0 || $x >= $size || $y < 0 || $y >= $size) {
                    continue;
                }
                $inside = $dx >= 0 && $dx <= 6 && $dy >= 0 && $dy <= 6;
                $dark = $inside && (
                    $dx === 0 || $dx === 6 || $dy === 0 || $dy === 6
                    || ($dx >= 2 && $dx <= 4 && $dy >= 2 && $dy <= 4)
                );
                stavoQrSetFunction($matrix, $reserved, $x, $y, $dark);
            }
        }
    }

    $alignmentCenters = $version === 5 ? [6, 30] : [6, 34];
    foreach ($alignmentCenters as $centerY) {
        foreach ($alignmentCenters as $centerX) {
            if ($reserved[$centerY][$centerX]) {
                continue;
            }
            for ($dy = -2; $dy <= 2; $dy++) {
                for ($dx = -2; $dx <= 2; $dx++) {
                    $dark = max(abs($dx), abs($dy)) !== 1;
                    stavoQrSetFunction($matrix, $reserved, $centerX + $dx, $centerY + $dy, $dark);
                }
            }
        }
    }

    for ($i = 8; $i < $size - 8; $i++) {
        if (!$reserved[6][$i]) {
            stavoQrSetFunction($matrix, $reserved, $i, 6, $i % 2 === 0);
        }
        if (!$reserved[$i][6]) {
            stavoQrSetFunction($matrix, $reserved, 6, $i, $i % 2 === 0);
        }
    }

    $formatData = 0x08;
    $formatRemainder = $formatData;
    for ($i = 0; $i < 10; $i++) {
        $formatRemainder = ($formatRemainder << 1) ^ ((($formatRemainder >> 9) & 1) * 0x537);
    }
    $formatBits = (($formatData << 10) | $formatRemainder) ^ 0x5412;
    for ($i = 0; $i <= 5; $i++) {
        stavoQrSetFunction($matrix, $reserved, 8, $i, (($formatBits >> $i) & 1) !== 0);
    }
    stavoQrSetFunction($matrix, $reserved, 8, 7, (($formatBits >> 6) & 1) !== 0);
    stavoQrSetFunction($matrix, $reserved, 8, 8, (($formatBits >> 7) & 1) !== 0);
    stavoQrSetFunction($matrix, $reserved, 7, 8, (($formatBits >> 8) & 1) !== 0);
    for ($i = 9; $i < 15; $i++) {
        stavoQrSetFunction($matrix, $reserved, 14 - $i, 8, (($formatBits >> $i) & 1) !== 0);
    }
    for ($i = 0; $i < 8; $i++) {
        stavoQrSetFunction($matrix, $reserved, $size - 1 - $i, 8, (($formatBits >> $i) & 1) !== 0);
    }
    for ($i = 8; $i < 15; $i++) {
        stavoQrSetFunction($matrix, $reserved, 8, $size - 15 + $i, (($formatBits >> $i) & 1) !== 0);
    }
    stavoQrSetFunction($matrix, $reserved, 8, $size - 8, true);

    $dataBits = [];
    foreach ($codewords as $codeword) {
        for ($i = 7; $i >= 0; $i--) {
            $dataBits[] = ($codeword >> $i) & 1;
        }
    }
    $bitIndex = 0;
    $upward = true;
    for ($right = $size - 1; $right >= 1; $right -= 2) {
        if ($right === 6) {
            $right--;
        }
        for ($vertical = 0; $vertical < $size; $vertical++) {
            $y = $upward ? $size - 1 - $vertical : $vertical;
            for ($side = 0; $side < 2; $side++) {
                $x = $right - $side;
                if ($reserved[$y][$x]) {
                    continue;
                }
                $value = $dataBits[$bitIndex] ?? 0;
                $matrix[$y][$x] = (bool) ($value ^ ((($x + $y) % 2) === 0 ? 1 : 0));
                $bitIndex++;
            }
        }
        $upward = !$upward;
    }

    $path = '';
    for ($y = 0; $y < $size; $y++) {
        for ($x = 0; $x < $size; $x++) {
            if ($matrix[$y][$x] === true) {
                $path .= 'M' . ($x + 4) . ' ' . ($y + 4) . 'h1v1h-1z';
            }
        }
    }
    $viewSize = $size + 8;
    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $viewSize . ' ' . $viewSize
        . '" role="img" aria-label="QR-Code zur Onlineprüfung" shape-rendering="crispEdges">'
        . '<rect width="' . $viewSize . '" height="' . $viewSize . '" fill="#fff"/>'
        . '<path d="' . $path . '" fill="#24172b"/></svg>';
}
