<?php
declare(strict_types=1);

/** Draws the welcome picture. The squares on the right show the member number in binary. */

require_once __DIR__ . '/arabic.php';

const CARD_FONT_BOLD = __DIR__ . '/../fonts/IBMPlexSans_700Bold.ttf';
const CARD_FONT_TEXT = __DIR__ . '/../fonts/IBMPlexSans_600SemiBold.ttf';

/** Keep only what the card fonts can draw: Latin and Arabic letters, digits and punctuation. */
function cardText(string $text): string
{
    $text = strtr($text, ['ک' => 'ك', 'ی' => 'ي']);
    $text = (string) preg_replace('/[^\x{20}-\x{7E}\x{A0}-\x{17F}\x{060C}\x{061F}\x{0621}-\x{063A}\x{0640}-\x{064A}\x{0660}-\x{0669}]/u', '', $text);
    return trim((string) preg_replace('/\s+/u', ' ', $text));
}

/** The display name, or the username when the fonts cannot draw all of the display name's letters. */
function cardName(?string $displayName, string $username): string
{
    $letters = fn (string $t): int => (int) preg_match_all('/[\p{L}\p{N}]/u', $t);
    $name = cardText((string) $displayName);
    return $letters($name) > 0 && $letters($name) === $letters((string) $displayName) ? $name : $username;
}

/** Arabic text needs the Arabic cut of the same font. */
function cardFont(string $font, string $text): string
{
    return hasArabic($text) ? str_replace('IBMPlexSans_', 'IBMPlexSansArabic_', $font) : $font;
}

/** Largest size, then a shortened text if needed, that fits the width. Returns text ready to draw, size and font. */
function fitText(string $text, string $font, int $size, int $min, int $width): array
{
    $font = cardFont($font, $text);
    $measure = function (string $t, int $s) use ($font): int {
        $b = imagettfbbox($s, 0, $font, drawable($t));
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
    return [drawable($text), $size, $font];
}

/** @return string PNG bytes */
function drawCard(string $name, string $serverName, int $memberNumber, ?string $avatarBytes): string
{
    $server = cardText($serverName);
    $title = $server === '' ? 'Welcome' : "Welcome to {$server}";
    return drawPicture($title, $name, 'Member #' . number_format($memberNumber), $memberNumber, $avatarBytes);
}

/** @return string PNG bytes. $number is drawn as squares, in binary. */
function drawPicture(string $title, string $name, string $footer, int $number, ?string $avatarBytes): string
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
    $name = cardText($name) ?: 'new member';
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
        $font = cardFont(CARD_FONT_BOLD, $letter);
        $letter = drawable($letter);
        $b = imagettfbbox(72 * $s, 0, $font, $letter);
        imagettftext($im, 72 * $s, 0, $cx - intdiv($b[0] + $b[2], 2), $cy - intdiv($b[1] + $b[7], 2), $amber, $font, $letter);
    }

    // Text
    $x = 320 * $s;
    [$line, $size, $font] = fitText(cardText($title), CARD_FONT_TEXT, 24 * $s, 16 * $s, 480 * $s);
    imagettftext($im, $size, 0, $x, 118 * $s, $muted, $font, $line);
    [$line, $size, $font] = fitText($name, CARD_FONT_BOLD, 50 * $s, 26 * $s, 480 * $s);
    imagettftext($im, $size, 0, $x, 190 * $s, $white, $font, $line);
    [$line, $size, $font] = fitText(cardText($footer), CARD_FONT_TEXT, 24 * $s, 16 * $s, 480 * $s);
    imagettftext($im, $size, 0, $x, 246 * $s, $amber, $font, $line);

    // The number as bits, most significant first: 4 per row, 8 or 16 bits
    $bits = $number > 255 ? 16 : 8;
    $cell = 26 * $s;
    $gap = 8 * $s;
    $rows = intdiv($bits, 4);
    $left = 840 * $s;
    $top = intdiv($h - ($rows * $cell + ($rows - 1) * $gap), 2);
    for ($i = 0; $i < $bits; $i++) {
        $on = ($number >> ($bits - 1 - $i)) & 1;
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
