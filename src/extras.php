<?php
declare(strict_types=1);

/** Birthdays and random picks. Everyone in the server can use these commands. */

/** Words for the member commands. Set LANGUAGE=ar in .env for Arabic. */
function words(string $language): array
{
    $en = [
        'birthday' => 'birthday', 'birthday.about' => 'Birthdays in this server',
        'set' => 'set', 'set.about' => 'Save your birthday', 'day' => 'day', 'month' => 'month',
        'remove' => 'remove', 'remove.about' => 'Forget your birthday',
        'list' => 'list', 'list.about' => 'Show the next birthdays',
        'pick' => 'pick', 'pick.about' => 'Pick someone or something at random',
        'question' => 'question', 'question.about' => 'What are we deciding? For example: Who pays?',
        'choices' => 'choices', 'choices.about' => 'Separate with commas. Empty picks a member',
        'saved' => '🎂 Saved: **%s**.', 'removed' => '✅ Your birthday is forgotten.', 'bad date' => '❌ That date does not exist.',
        'none' => 'Nobody has saved a birthday yet. Start with `/birthday set`.', 'next' => '🎂 **Next birthdays**',
        'too few' => '❌ I need at least two to pick from.',
        'greeting' => '🎂 Today is {user}\'s birthday! Happy birthday 🎉', 'card' => 'Happy birthday',
        'months' => ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
    ];
    return $language !== 'ar' ? $en : array_merge($en, [
        'birthday' => 'عيد-ميلاد', 'birthday.about' => 'أعياد ميلاد السيرفر',
        'set' => 'سجل', 'set.about' => 'سجّل عيد ميلادك', 'day' => 'اليوم', 'month' => 'الشهر',
        'remove' => 'امسح', 'remove.about' => 'امسح عيد ميلادك',
        'list' => 'القائمة', 'list.about' => 'أعياد الميلاد الجاية',
        'pick' => 'اختار', 'pick.about' => 'اختيار عشوائي لحد أو لحاجة',
        'question' => 'السؤال', 'question.about' => 'بنختار إيه؟ مثلًا: مين هيدفع؟',
        'choices' => 'الاختيارات', 'choices.about' => 'افصل بينهم بفاصلة. لو فاضي هختار حد من الموجودين',
        'saved' => '🎂 اتسجّل: **%s**.', 'removed' => '✅ عيد ميلادك اتمسح.', 'bad date' => '❌ التاريخ ده مش موجود.',
        'none' => 'محدش سجّل عيد ميلاده لسه. ابدأ بـ `/عيد-ميلاد سجل`.', 'next' => '🎂 **أعياد الميلاد الجاية**',
        'too few' => '❌ محتاج اتنين على الأقل عشان أختار.',
        'greeting' => '🎂 النهارده عيد ميلاد {user}! عيد ميلاد سعيد 🎉', 'card' => 'عيد ميلاد سعيد',
        'months' => ['يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'],
    ]);
}

function birthdayCommand(array $w): array
{
    $months = array_map(fn (string $name, int $i): array => ['name' => $name, 'value' => $i + 1], $w['months'], array_keys($w['months']));
    return [
        'name' => $w['birthday'], 'description' => $w['birthday.about'], 'type' => 1, 'contexts' => [0], 'integration_types' => [0],
        'options' => [
            ['name' => $w['set'], 'description' => $w['set.about'], 'type' => 1, 'options' => [
                ['name' => $w['day'], 'description' => '1 - 31', 'type' => 4, 'min_value' => 1, 'max_value' => 31, 'required' => true],
                ['name' => $w['month'], 'description' => '1 - 12', 'type' => 4, 'choices' => $months, 'required' => true],
            ]],
            ['name' => $w['remove'], 'description' => $w['remove.about'], 'type' => 1, 'options' => []],
            ['name' => $w['list'], 'description' => $w['list.about'], 'type' => 1, 'options' => []],
        ],
    ];
}

function pickCommand(array $w): array
{
    return [
        'name' => $w['pick'], 'description' => $w['pick.about'], 'type' => 1, 'contexts' => [0], 'integration_types' => [0],
        'options' => [
            ['name' => $w['question'], 'description' => $w['question.about'], 'type' => 3, 'max_length' => 200],
            ['name' => $w['choices'], 'description' => $w['choices.about'], 'type' => 3, 'max_length' => 1000],
        ],
    ];
}

/** "a, b، c" => ['a', 'b', 'c'] */
function splitChoices(string $text): array
{
    $parts = array_map('trim', (array) preg_split('/[,،\n]+/u', $text));
    return array_values(array_unique(array_filter($parts, fn (string $p): bool => $p !== '')));
}

/** The day a birthday is celebrated in a year: 29 February moves to the 28th when needed. */
function birthdayIn(int $year, int $month, int $day): string
{
    if ($month === 2 && $day === 29 && !checkdate(2, 29, $year)) {
        $day = 28;
    }
    return sprintf('%04d-%02d-%02d', $year, $month, $day);
}

/** Birthdays to announce now: today, after the chosen hour, not announced this year. */
function birthdaysDue(array $rows, DateTimeImmutable $now, int $hour): array
{
    if ((int) $now->format('G') < $hour) {
        return [];
    }
    $year = (int) $now->format('Y');
    return array_values(array_filter($rows, fn (array $r): bool => (int) $r['last_year'] < $year
        && birthdayIn($year, (int) $r['month'], (int) $r['day']) === $now->format('Y-m-d')));
}

/** Soonest first, starting today. */
function upcomingBirthdays(array $rows, DateTimeImmutable $now): array
{
    $today = $now->format('Y-m-d');
    $next = function (array $r) use ($now, $today): string {
        $year = (int) $now->format('Y');
        $date = birthdayIn($year, (int) $r['month'], (int) $r['day']);
        return $date >= $today ? $date : birthdayIn($year + 1, (int) $r['month'], (int) $r['day']);
    };
    usort($rows, fn (array $a, array $b): int => $next($a) <=> $next($b));
    return $rows;
}

function dayAndMonth(array $w, int $day, int $month): string
{
    return $day . ' ' . $w['months'][$month - 1];
}

/** Reply to the birthday command. $options is what readOptions() returned. */
function handleBirthday(Settings $settings, array $w, string $guildId, string $userId, array $options, DateTimeImmutable $now): string
{
    switch ($options['subcommand']) {
        case $w['set']:
            [$day, $month] = [(int) $options[$w['day']], (int) $options[$w['month']]];
            if (!checkdate($month, $day, 2024)) { // a leap year, so 29 February is allowed
                return $w['bad date'];
            }
            $settings->saveBirthday($guildId, $userId, $day, $month);
            return sprintf($w['saved'], dayAndMonth($w, $day, $month));

        case $w['remove']:
            $settings->removeBirthday($guildId, $userId);
            return $w['removed'];

        default:
            $rows = array_slice(upcomingBirthdays($settings->birthdays($guildId), $now), 0, 20);
            return $rows === [] ? $w['none'] : $w['next'] . "\n" . implode("\n", array_map(
                fn (array $r): string => "<@{$r['user_id']}> · " . dayAndMonth($w, (int) $r['day'], (int) $r['month']),
                $rows
            ));
    }
}
