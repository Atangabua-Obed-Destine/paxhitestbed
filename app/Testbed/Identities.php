<?php

namespace App\Testbed;

use Illuminate\Support\Str;

/**
 * The real people in the copied data, and the made-up person each becomes.
 *
 * One real person is one made-up person everywhere: the applicant, the
 * student, the name typed into a receipt note. People are matched on email
 * address first and on the words of their name otherwise, in any order.
 */
class Identities
{
    private const FEMALE = ['Ama', 'Belinda', 'Carine', 'Dorothy', 'Edith', 'Flora', 'Gladys', 'Hilda', 'Irene', 'Josephine', 'Kelly', 'Lydia', 'Miriam', 'Nadege', 'Odette', 'Pamela', 'Queenta', 'Rosaline', 'Sandrine', 'Theresia', 'Ursula', 'Viviane', 'Winifred', 'Yvonne', 'Zita', 'Adeline', 'Bridget', 'Clarisse', 'Delphine', 'Estelle'];
    private const MALE = ['Alain', 'Bertrand', 'Cedric', 'Desmond', 'Elvis', 'Fidelis', 'Gilbert', 'Humphrey', 'Isidore', 'Julius', 'Kingsley', 'Leonard', 'Marcel', 'Nestor', 'Oscar', 'Patrice', 'Quentin', 'Rodrigue', 'Sylvester', 'Terence', 'Ulrich', 'Valery', 'Wilfred', 'Xavier', 'Yannick', 'Zacharie', 'Armand', 'Boris', 'Clovis', 'Denis'];
    private const LAST = ['Abanda', 'Bekolo', 'Chefor', 'Dibango', 'Ebolowa', 'Fomban', 'Gwanyama', 'Hamadou', 'Ilunga', 'Jembe', 'Kamdoum', 'Lobe', 'Mbella', 'Njoya', 'Ondoua', 'Penda', 'Quansah', 'Roumain', 'Sendze', 'Tabot', 'Umaru', 'Voundi', 'Wandji', 'Yembe', 'Zambo', 'Atemkeng', 'Bissek', 'Chumbow', 'Doumbia', 'Essomba', 'Foncham', 'Galabe', 'Hiobi', 'Issoufa', 'Jumbam', 'Kouam', 'Longla', 'Makoge', 'Ndoumbe', 'Okalla', 'Pokam', 'Rengou', 'Sadjo', 'Tchoupo', 'Unjuh', 'Vesoh', 'Wirnkar', 'Yuyun', 'Zeh', 'Ayissi'];

    /** Words that are not evidence of a person. */
    private const ORDINARY = ['admin', 'super', 'test', 'student', 'staff', 'user', 'system', 'office', 'the', 'and', 'of', 'mr', 'mrs', 'miss', 'dr', 'prof', 'rev', 'sr', 'fr', 'late', 'none', 'nil', 'null', 'unknown', 'higher', 'institute', 'pax', 'paxhi', 'father', 'mother', 'sister', 'brother', 'teacher', 'farmer', 'trader'];

    /** @var array<int, array{tokens: array<string, true>, first: string, last: string, n: int}> */
    private array $people = [];
    private array $byEmail = [];
    private array $byName = [];
    /** @var array<string, array<int, true>> word => the real people who have it */
    private array $index = [];
    private array $usedPairs = [];
    private array $usedEmails = [];

    public function __construct(private string $domain)
    {
    }

    public static function words(?string $text): array
    {
        preg_match_all("/[\p{L}][\p{L}'’]*/u", (string) $text, $m);

        return array_values(array_filter(array_map([self::class, 'word'], $m[0]), fn ($w) => strlen($w) > 1));
    }

    private static function word(string $word): string
    {
        return strtolower(str_replace("'", '', Str::ascii(str_replace('’', "'", $word))));
    }

    /** Learn a real person; every real person first, before any becomes() call. */
    public function learn(?string $name, ?string $email = null): void
    {
        $tokens = array_values(array_unique(array_diff(self::words($name), self::ORDINARY)));
        $email = $this->address($email);
        $key = $this->key($tokens);

        $id = ($email !== '' ? $this->byEmail[$email] ?? null : null) ?? ($key !== '' ? $this->byName[$key] ?? null : null);
        if ($id === null) {
            if ($email === '' && count($tokens) < 1) {
                return;
            }
            $id = count($this->people);
            $this->people[$id] = ['tokens' => [], 'first' => '', 'last' => '', 'n' => $id + 1];
        }
        if ($email !== '') {
            $this->byEmail[$email] ??= $id;
        }
        if ($key !== '') {
            $this->byName[$key] ??= $id;
        }
        foreach ($tokens as $t) {
            $this->people[$id]['tokens'][$t] = true;
            $this->index[$t][$id] = true;
        }
    }

    /** The made-up person a real one becomes. @return array{first: string, last: string, full: string, n: int} */
    public function becomes(?string $name, ?string $email = null, $gender = null): array
    {
        $tokens = array_values(array_unique(array_diff(self::words($name), self::ORDINARY)));
        $id = $this->byEmail[$this->address($email)] ?? $this->byName[$this->key($tokens)] ?? null;
        if ($id === null) {
            $this->learn($name ?: 'x' . count($this->people) . 'x', $email);
            $id = $this->byEmail[$this->address($email)] ?? $this->byName[$this->key($tokens)] ?? array_key_last($this->people);
        }
        if ($this->people[$id]['first'] === '') {
            $this->invent($id, (int) $gender);
        }
        $p = $this->people[$id];

        return ['first' => $p['first'], 'last' => $p['last'], 'full' => $p['first'] . ' ' . $p['last'], 'n' => $p['n']];
    }

    /** An address for a made-up person, unique within the table it is for. */
    public function email(array $person, string $table): string
    {
        $base = strtolower($person['first'] . '.' . $person['last']);
        $email = $base . '@' . $this->domain;
        for ($i = 2; isset($this->usedEmails[$table][$email]); $i++) {
            $email = $base . $i . '@' . $this->domain;
        }
        $this->usedEmails[$table][$email] = true;

        return $email;
    }

    /** Replace any run of two or more words that name one real person. */
    public function rewrite(string $text): string
    {
        if (!preg_match_all("/[\p{L}][\p{L}'’]*/u", $text, $m, PREG_OFFSET_CAPTURE)) {
            return $text;
        }
        $words = $m[0];
        $out = '';
        $from = 0;
        for ($i = 0, $n = count($words); $i < $n; $i++) {
            $ids = $this->index[self::word($words[$i][0])] ?? [];
            if (!$ids) {
                continue;
            }
            $used = [self::word($words[$i][0]) => true];
            $end = $i;
            $owner = $ids;
            for ($j = $i + 1; $j < $n; $j++) {
                $gap = substr($text, $words[$j - 1][1] + strlen($words[$j - 1][0]), $words[$j][1] - $words[$j - 1][1] - strlen($words[$j - 1][0]));
                $w = self::word($words[$j][0]);
                $both = array_intersect_key($owner, $this->index[$w] ?? []);
                if (!$both || isset($used[$w]) || !preg_match('/^[\s,.\-]{1,3}$/', $gap)) {
                    break;
                }
                $owner = $both;
                $used[$w] = true;
                $end = $j;
            }
            if ($end === $i) {
                continue;
            }
            $id = array_key_first($owner);
            if ($this->people[$id]['first'] === '') {
                $this->invent($id, 0);
            }
            $fake = $this->people[$id]['first'] . ' ' . $this->people[$id]['last'];
            if (mb_strtoupper($words[$i][0]) === $words[$i][0]) {
                $fake = mb_strtoupper($fake);
            }
            $out .= substr($text, $from, $words[$i][1] - $from) . $fake;
            $from = $words[$end][1] + strlen($words[$end][0]);
            $i = $end;
        }

        return $out . substr($text, $from);
    }

    /** Does this text still name a real person (two of their words together)? */
    public function names(string $text): bool
    {
        return $this->rewrite($text) !== $text;
    }

    public function count(): int
    {
        return count($this->people);
    }

    private function invent(int $id, int $gender): void
    {
        $firsts = $gender === 2 ? self::FEMALE : ($gender === 1 ? self::MALE : array_merge(self::FEMALE, self::MALE));
        do {
            $first = $firsts[array_rand($firsts)];
            $last = self::LAST[array_rand(self::LAST)];
            // Never a real person's own two names, and never two people alike.
            $real = array_intersect_key($this->index[self::word($first)] ?? [], $this->index[self::word($last)] ?? []);
        } while ($real || isset($this->usedPairs["$first $last"]));
        $this->usedPairs["$first $last"] = true;
        $this->people[$id]['first'] = $first;
        $this->people[$id]['last'] = $last;
    }

    private function address(?string $email): string
    {
        return strtolower(trim((string) $email));
    }

    private function key(array $tokens): string
    {
        sort($tokens);

        return count($tokens) > 1 ? implode(' ', $tokens) : '';
    }
}
