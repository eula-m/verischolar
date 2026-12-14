<?php
declare(strict_types=1);

/**
 * "Send Update" (staff/applicants/applicants.php): finds the applicants of one scholarship from a list of names
 * typed or pasted by OSAS.
 *
 *  - One name per line (semicolons also separate names).
 *  - Word order and punctuation do not matter: "Dela Cruz, Juan P." = "Juan P. Dela Cruz".
 *  - A name without the middle name/initial still matches when only one applicant fits ("Juan Dela Cruz").
 *  - An email address can be typed instead of a name.
 *  - A line like "Juan Dela Cruz, Maria Santos" that matches nobody as a whole is tried as separate names.
 * Only applicants of THIS scholarship can ever be matched.
 */

const SEND_UPDATE_RESULTS = [
    'qualified'     => 'Qualified',
    'not_qualified' => 'Not Qualified',
];

/** Lower-case words of a name, sorted, punctuation removed. */
function name_tokens(string $name): array
{
    $clean = preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($name)) ?? '';
    $words = array_values(array_filter(explode(' ', $clean), fn($w) => $w !== ''));
    sort($words);
    return $words;
}

/** Splits the "List of Applicants" field into separate entries. */
function split_name_list(string $raw): array
{
    $out = [];
    foreach (preg_split('/[\r\n;]+/u', $raw) ?: [] as $line) {
        $line = trim(preg_replace('/\s+/u', ' ', $line) ?? '', " \t,.-•*");
        $line = preg_replace('/^\d+[.)]\s*/u', '', $line) ?? $line;   // "1. Juan Dela Cruz" -> "Juan Dela Cruz"
        if ($line !== '') {
            $out[] = mb_substr($line, 0, 200);
        }
    }
    return array_slice(array_values(array_unique($out)), 0, 500);
}

/**
 * @return array{matched: array<int, array>, unmatched: string[], ambiguous: array<string, string[]>}
 *   matched is keyed by application id: [id, student_id, full_name, email, status]
 */
function match_applicant_names(int $scholarshipId, string $raw): array
{
    $q = db()->prepare(
        'SELECT a.id, a.student_id, a.full_name, a.status, s.email, s.full_name AS account_name
         FROM applications a JOIN students s ON s.id = a.student_id
         WHERE a.scholarship_id = ? ORDER BY a.full_name, a.id'
    );
    $q->execute([$scholarshipId]);
    $apps = [];
    foreach ($q->fetchAll() as $a) {
        $a['keys'] = array_unique([
            implode(' ', name_tokens((string)$a['full_name'])),
            implode(' ', name_tokens((string)$a['account_name'])),
        ]);
        $a['words'] = array_unique(array_merge(name_tokens((string)$a['full_name']), name_tokens((string)$a['account_name'])));
        $apps[(int)$a['id']] = $a;
    }

    $find = static function (string $entry) use ($apps): array {
        if (str_contains($entry, '@')) {                                   // email address
            $mail = mb_strtolower($entry);
            return array_keys(array_filter($apps, fn($a) => mb_strtolower((string)$a['email']) === $mail));
        }
        $tokens = name_tokens($entry);
        if (!$tokens) {
            return [];
        }
        $key  = implode(' ', $tokens);
        $hits = array_keys(array_filter($apps, fn($a) => in_array($key, $a['keys'], true)));
        if (!$hits && count($tokens) >= 2) {                               // e.g. middle name left out
            $hits = array_keys(array_filter($apps, fn($a) => !array_diff($tokens, $a['words'])));
        }
        return $hits;
    };

    $result = ['matched' => [], 'unmatched' => [], 'ambiguous' => []];
    $take = static function (string $entry, array $hits) use (&$result, $apps): void {
        if (count($hits) === 1) {
            $a = $apps[$hits[0]];
            $result['matched'][(int)$a['id']] = [
                'id' => (int)$a['id'], 'student_id' => (int)$a['student_id'],
                'full_name' => $a['full_name'], 'email' => $a['email'], 'status' => $a['status'], 'input' => $entry,
            ];
        } elseif (count($hits) > 1) {
            $result['ambiguous'][$entry] = array_map(fn($id) => $apps[$id]['full_name'] . ' (' . $apps[$id]['email'] . ')', $hits);
        } else {
            $result['unmatched'][] = $entry;
        }
    };

    foreach (split_name_list($raw) as $entry) {
        $hits = $find($entry);
        if (!$hits && str_contains($entry, ',')) {                         // "Name One, Name Two"
            $parts = array_filter(array_map('trim', explode(',', $entry)), fn($p) => $p !== '');
            if (count($parts) > 1) {
                foreach ($parts as $p) { $take($p, $find($p)); }
                continue;
            }
        }
        $take($entry, $hits);
    }
    return $result;
}

/** Accepts only https links to Messenger / Facebook (group chat invites look like https://m.me/j/AbC...). */
function valid_group_chat_link(string $link): bool
{
    if (mb_strlen($link) > 500 || !filter_var($link, FILTER_VALIDATE_URL)) {
        return false;
    }
    $p = parse_url($link);
    if (strtolower($p['scheme'] ?? '') !== 'https') {
        return false;
    }
    $host = strtolower($p['host'] ?? '');
    foreach (['m.me', 'messenger.com', 'facebook.com', 'fb.me', 'fb.com'] as $ok) {
        if ($host === $ok || str_ends_with($host, '.' . $ok)) {
            return true;
        }
    }
    return false;
}

/** Student-facing text of each result. */
function result_notification(string $result, string $title): string
{
    return $result === 'qualified'
        ? "Congratulations! You have qualified for the \"$title\" scholarship. Please wait for further instructions from OSAS."
        : "Thank you for applying. We regret to inform you that you did not qualify for the \"$title\" scholarship.";
}

/** False when sql/update_send_update.sql has not been run on this database yet. */
function send_update_installed(): bool
{
    return (int)db()->query(
        "SELECT COUNT(*) FROM information_schema.columns WHERE table_name = 'notifications' AND column_name = 'link_url'"
    )->fetchColumn() === 1;
}
