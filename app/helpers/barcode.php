<?php
/**
 * app/helpers/barcode.php
 * Code 128 (character set B) barcodes as inline SVG, so coupons can be printed with a barcode
 * that a handheld scanner reads straight into the coupon field. No library or image files needed.
 *
 * Set B covers every printable ASCII character (space to ~), which is plenty for coupon numbers.
 * Usage: echo code128_svg('NFA-000123-K7M2', 44);
 */

/** The 106 symbol patterns (values 0-102 are characters, 103-105 are the start codes), 1 = bar, 0 = space. */
function code128_patterns(): array
{
    static $patterns = [
        '11011001100',
        '11001101100',
        '11001100110',
        '10010011000',
        '10010001100',
        '10001001100',
        '10011001000',
        '10011000100',
        '10001100100',
        '11001001000',
        '11001000100',
        '11000100100',
        '10110011100',
        '10011011100',
        '10011001110',
        '10111001100',
        '10011101100',
        '10011100110',
        '11001110010',
        '11001011100',
        '11001001110',
        '11011100100',
        '11001110100',
        '11101101110',
        '11101001100',
        '11100101100',
        '11100100110',
        '11101100100',
        '11100110100',
        '11100110010',
        '11011011000',
        '11011000110',
        '11000110110',
        '10100011000',
        '10001011000',
        '10001000110',
        '10110001000',
        '10001101000',
        '10001100010',
        '11010001000',
        '11000101000',
        '11000100010',
        '10110111000',
        '10110001110',
        '10001101110',
        '10111011000',
        '10111000110',
        '10001110110',
        '11101110110',
        '11010001110',
        '11000101110',
        '11011101000',
        '11011100010',
        '11011101110',
        '11101011000',
        '11101000110',
        '11100010110',
        '11101101000',
        '11101100010',
        '11100011010',
        '11101111010',
        '11001000010',
        '11110001010',
        '10100110000',
        '10100001100',
        '10010110000',
        '10010000110',
        '10000101100',
        '10000100110',
        '10110010000',
        '10110000100',
        '10011010000',
        '10011000010',
        '10000110100',
        '10000110010',
        '11000010010',
        '11001010000',
        '11110111010',
        '11000010100',
        '10001111010',
        '10100111100',
        '10010111100',
        '10010011110',
        '10111100100',
        '10011110100',
        '10011110010',
        '11110100100',
        '11110010100',
        '11110010010',
        '11011011110',
        '11011110110',
        '11110110110',
        '10101111000',
        '10100011110',
        '10001011110',
        '10111101000',
        '10111100010',
        '11110101000',
        '11110100010',
        '10111011110',
        '10111101110',
        '11101011110',
        '11110101110',
        '11010000100',
        '11010010000',
        '11010011100',
    ];
    return $patterns;
}

/** The pattern of 1s and 0s for a text, including start, check digit, stop and the final bar. */
function code128_modules(string $text): string
{
    if ($text === '') {
        throw new InvalidArgumentException('Nothing to encode.');
    }
    $patterns = code128_patterns();
    $values   = [104];   // start code B
    $sum      = 104;
    foreach (str_split($text) as $i => $char) {
        $value = ord($char) - 32;
        if ($value < 0 || $value > 94) {
            throw new InvalidArgumentException('Character not available in Code 128 set B.');
        }
        $values[] = $value;
        $sum += $value * ($i + 1);
    }
    $values[] = $sum % 103;   // check symbol

    $bits = '';
    foreach ($values as $v) {
        $bits .= $patterns[$v];
    }
    return $bits . '11000111010' . '11';   // stop pattern and its closing bar
}

/**
 * The barcode as an SVG. The width follows its container (CSS), the height is in pixels.
 * A quiet zone of 10 modules is kept on both sides, as scanners need.
 */
function code128_svg(string $text, int $height = 44, int $quiet = 10): string
{
    $bits  = code128_modules($text);
    $width = strlen($bits) + 2 * $quiet;

    $path = '';
    $len  = strlen($bits);
    for ($i = 0; $i < $len;) {
        if ($bits[$i] === '1') {
            $start = $i;
            while ($i < $len && $bits[$i] === '1') {
                $i++;
            }
            $path .= 'M' . ($quiet + $start) . ',0h' . ($i - $start) . 'v' . $height . 'h-' . ($i - $start) . 'z';
        } else {
            $i++;
        }
    }

    return '<svg xmlns="http://www.w3.org/2000/svg" class="barcode" viewBox="0 0 ' . $width . ' ' . $height . '"'
        . ' preserveAspectRatio="none" shape-rendering="crispEdges" role="img" aria-label="Barcode ' . htmlspecialchars($text, ENT_QUOTES) . '">'
        . '<path fill="#000" d="' . $path . '"/></svg>';
}