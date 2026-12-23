<?php
declare(strict_types=1);

/**
 * GD draws letters one by one, left to right. Arabic needs joined letter shapes and
 * right-to-left order, so text is converted to that form before it is drawn.
 */

/** Letter => first presentation form and how many follow it: alone, end, start, middle. */
const ARABIC_FORMS = [
    0x621 => [0xFE80, 1], 0x622 => [0xFE81, 2], 0x623 => [0xFE83, 2], 0x624 => [0xFE85, 2], 0x625 => [0xFE87, 2],
    0x626 => [0xFE89, 4], 0x627 => [0xFE8D, 2], 0x628 => [0xFE8F, 4], 0x629 => [0xFE93, 2], 0x62A => [0xFE95, 4],
    0x62B => [0xFE99, 4], 0x62C => [0xFE9D, 4], 0x62D => [0xFEA1, 4], 0x62E => [0xFEA5, 4], 0x62F => [0xFEA9, 2],
    0x630 => [0xFEAB, 2], 0x631 => [0xFEAD, 2], 0x632 => [0xFEAF, 2], 0x633 => [0xFEB1, 4], 0x634 => [0xFEB5, 4],
    0x635 => [0xFEB9, 4], 0x636 => [0xFEBD, 4], 0x637 => [0xFEC1, 4], 0x638 => [0xFEC5, 4], 0x639 => [0xFEC9, 4],
    0x63A => [0xFECD, 4], 0x641 => [0xFED1, 4], 0x642 => [0xFED5, 4], 0x643 => [0xFED9, 4], 0x644 => [0xFEDD, 4],
    0x645 => [0xFEE1, 4], 0x646 => [0xFEE5, 4], 0x647 => [0xFEE9, 4], 0x648 => [0xFEED, 2], 0x649 => [0xFEEF, 2],
    0x64A => [0xFEF1, 4],
];
const LAM_ALEF = [0x622 => 0xFEF5, 0x623 => 0xFEF7, 0x625 => 0xFEF9, 0x627 => 0xFEFB];
const TATWEEL = 0x640;

function hasArabic(string $text): bool
{
    return (bool) preg_match('/[\x{0621}-\x{064A}]/u', $text);
}

/** Replace letters with their joined shapes, still in reading order. */
function shapeArabic(array $codes): array
{
    $joinsNext = fn (?int $c): bool => $c === TATWEEL || (ARABIC_FORMS[$c ?? 0][1] ?? 0) === 4;
    $joinsPrevious = fn (?int $c): bool => $c === TATWEEL || (ARABIC_FORMS[$c ?? 0][1] ?? 0) >= 2;
    $out = [];
    for ($i = 0, $n = count($codes); $i < $n; $i++) {
        $c = $codes[$i];
        if (!isset(ARABIC_FORMS[$c])) {
            $out[] = $c;
            continue;
        }
        $before = $joinsNext($codes[$i - 1] ?? null) && $joinsPrevious($c);
        if ($c === 0x644 && isset(LAM_ALEF[$codes[$i + 1] ?? 0])) {
            $out[] = LAM_ALEF[$codes[++$i]] + ($before ? 1 : 0);
            continue;
        }
        $after = $joinsNext($c) && $joinsPrevious($codes[$i + 1] ?? null);
        $out[] = ARABIC_FORMS[$c][0] + ($after ? ($before ? 3 : 2) : ($before ? 1 : 0));
    }
    return $out;
}

/** The text as it must be handed to GD: joined and in left-to-right drawing order. */
function drawable(string $text): string
{
    if (!hasArabic($text)) {
        return $text;
    }
    $codes = shapeArabic(array_map('mb_ord', mb_str_split($text)));
    $side = array_map(fn (int $c): string => match (true) {
        $c >= 0xFE80 || $c === TATWEEL => 'R',
        ($c >= 0x660 && $c <= 0x669) || preg_match('/[\p{L}\p{N}]/u', mb_chr($c)) === 1 => 'L',
        default => '',
    }, $codes);
    // The first letter sets the direction of the line. Digits do not.
    preg_match('/\p{L}/u', $text, $first);
    $base = hasArabic($first[0]) ? 'R' : 'L';

    // Spaces and punctuation follow their neighbours when both agree, else the whole line.
    $n = count($codes);
    for ($i = 0; $i < $n; $i++) {
        if ($side[$i] !== '') {
            continue;
        }
        for ($end = $i; $end < $n && $side[$end] === ''; $end++);
        $left = $i > 0 ? $side[$i - 1] : $base;
        $right = $end < $n ? $side[$end] : $base;
        for (; $i < $end; $i++) {
            $side[$i] = $left === $right ? $left : $base;
        }
    }

    $runs = [];
    foreach ($codes as $i => $c) {
        if ($i === 0 || $side[$i] !== $side[$i - 1]) {
            $runs[] = [$side[$i], []];
        }
        $runs[count($runs) - 1][1][] = $c;
    }
    $mirror = ['(' => ')', ')' => '(', '[' => ']', ']' => '[', '<' => '>', '>' => '<', '{' => '}', '}' => '{'];
    $parts = array_map(fn (array $run): string => $run[0] === 'L'
        ? implode('', array_map('mb_chr', $run[1]))
        : implode('', array_map(fn (int $c): string => $mirror[mb_chr($c)] ?? mb_chr($c), array_reverse($run[1]))), $runs);
    return implode('', $base === 'R' ? array_reverse($parts) : $parts);
}
