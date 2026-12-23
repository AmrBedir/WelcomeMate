<?php
declare(strict_types=1);

/** Draws the welcome picture. The squares on the right show the member number in binary. */

const CARD_FONT_BOLD = __DIR__ . '/../fonts/IBMPlexSans_700Bold.ttf';
const CARD_FONT_TEXT = __DIR__ . '/../fonts/IBMPlexSans_600SemiBold.ttf';

/** Keep only characters the card font can draw (Latin letters, digits, punctuation). */
function cardText(string $text): string
{
    return trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[^\x{20}-\x{7E}\x{A0}-\x{17F}]/u', '', $text)));
}

/** Largest size, then a shortened text if needed, that fits the width. */
function fitText(string $text, string $font, int $size, int $min, int $width): array
{
    $measure = function (string $t, int $s) use ($font): int {
        $b = imagettfbbox($s, 0, $font, $t);
        return $b[2] - $b[0];
    };
    while ($size > $min && $measure($text, $size) > $width) {
        $size -= 2;
    }
    if ($measure($text, $size) > $width) {
        while ($text !== '' && $measure($text . '...', $size) > $width) {
            $text = mb_substr($text, 0, -1);
        }
        $text = rtrim($text) . '...';
    }
    return [$text, $size];
}

/** @return string PNG bytes */
function drawCard(string $username, string $serverName, int $memberNumber, ?string $avatarBytes): string
{
    $s = 2; // drawn at double size, then reduced for smooth edges
    [$w, $h] = [1000 * $s, 340 * $s];
    $im = imagecreatetruecolor($w, $h);
    $color = fn (int $hex) => imagecolorallocate($im, $hex >> 16, ($hex >> 8) & 255, $hex & 255);
    [$bg, $off, $amber, $white, $muted] = [$color(0x14171F), $color(0x262B38), $color(0xFFB454), $color(0xF4F1EA), $color(0x9AA3B5)];
    imagefill($im, 0, 0, $bg);

    // Avatar with a ring
    [$cx, $cy, $d] = [170 * $s, 170 * $s, 200 * $s];
    imagefilledellipse($im, $cx, $cy, $d + 20 * $s, $d + 20 * $s, $amber);
    imagefilledellipse($im, $cx, $cy, $d + 8 * $s, $d + 8 * $s, $bg);
    $src = $avatarBytes ? @imagecreatefromstring($avatarBytes) : false;
    $name = cardText($username) ?: 'new member';
    if ($src) {
        $face = imagecreatetruecolor($d, $d);
        imagefill($face, 0, 0, imagecolorallocate($face, 0x26, 0x2B, 0x38));
        imagecopyresampled($face, $src, 0, 0, 0, 0, $d, $d, imagesx($src), imagesy($src));
        $r = $d / 2;
        for ($y = 0; $y < $d; $y++) {
            $half = (int) sqrt(max(0, $r * $r - ($y - $r) ** 2));
            imagecopy($im, $face, $cx - $half, $cy - (int) $r + $y, (int) $r - $half, $y, $half * 2, 1);
        }
    } else {
        imagefilledellipse($im, $cx, $cy, $d, $d, $off);
        $letter = mb_strtoupper(mb_substr($name, 0, 1));
        $b = imagettfbbox(72 * $s, 0, CARD_FONT_BOLD, $letter);
        imagettftext($im, 72 * $s, 0, $cx - intdiv($b[0] + $b[2], 2), $cy - intdiv($b[1] + $b[7], 2), $amber, CARD_FONT_BOLD, $letter);
    }

    // Text
    $x = 320 * $s;
    $server = cardText($serverName);
    [$line, $size] = fitText($server === '' ? 'Welcome' : "Welcome to {$server}", CARD_FONT_TEXT, 24 * $s, 16 * $s, 480 * $s);
    imagettftext($im, $size, 0, $x, 118 * $s, $muted, CARD_FONT_TEXT, $line);
    [$line, $size] = fitText($name, CARD_FONT_BOLD, 50 * $s, 26 * $s, 480 * $s);
    imagettftext($im, $size, 0, $x, 190 * $s, $white, CARD_FONT_BOLD, $line);
    imagettftext($im, 24 * $s, 0, $x, 246 * $s, $amber, CARD_FONT_TEXT, 'Member #' . number_format($memberNumber));

    // Member number as bits, most significant first: 4 per row, 8 or 16 bits
    $bits = $memberNumber > 255 ? 16 : 8;
    $cell = 26 * $s;
    $gap = 8 * $s;
    $rows = intdiv($bits, 4);
    $left = 840 * $s;
    $top = intdiv($h - ($rows * $cell + ($rows - 1) * $gap), 2);
    for ($i = 0; $i < $bits; $i++) {
        $on = ($memberNumber >> ($bits - 1 - $i)) & 1;
        $px = $left + ($i % 4) * ($cell + $gap);
        $py = $top + intdiv($i, 4) * ($cell + $gap);
        imagefilledrectangle($im, $px, $py, $px + $cell, $py + $cell, $on ? $amber : $off);
    }

    $out = imagecreatetruecolor(1000, 340);
    imagecopyresampled($out, $im, 0, 0, 0, 0, 1000, 340, $w, $h);
    ob_start();
    imagepng($out, null, 7);
    return (string) ob_get_clean();
}
