<?php

class FuzzyMatcher
{
    /**
     * Compute a fuzzy match score between 0.0 (no match) and 100.0 (exact match).
     */
    public static function score(string $query, string $text): float
    {
        $q = self::normalize($query);
        if ($q === '') {
            return 100.0;
        }

        $t = self::normalize($text);
        if ($t === '') {
            return 0.0;
        }

        if ($t === $q) {
            return 100.0;
        }
        if (strpos($t, $q) === 0) {
            return 96.0;
        }
        if (strpos($t, $q) !== false) {
            return 92.0;
        }

        $tokens = preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY);
        if ($tokens === false) {
            $tokens = preg_split('/\s+/', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }
        if (empty($tokens)) {
            return 100.0;
        }

        $words = preg_split('/[^a-z0-9]+/', $t, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($words)) {
            $words = [];
        }
        $acronym = '';
        foreach ($words as $w) {
            $acronym .= $w[0];
        }

        $totalScore = 0.0;
        $positions = [];
        foreach ($tokens as $tok) {
            $tokScore = self::scoreToken($tok, $t, $words, $acronym);
            if ($tokScore <= 0.0) {
                return 0.0;
            }
            $totalScore += $tokScore;

            $pos = strpos($t, $tok);
            if ($pos !== false) {
                $positions[] = $pos;
            }
        }

        $avgScore = $totalScore / count($tokens);

        if (count($tokens) > 1 && count($positions) === count($tokens)) {
            $ordered = true;
            for ($i = 1; $i < count($positions); $i++) {
                if ($positions[$i] < $positions[$i - 1]) {
                    $ordered = false;
                    break;
                }
            }
            if ($ordered) {
                $avgScore += 3.0;
            }
        }

        return min(100.0, $avgScore);
    }

    /**
     * Score a normalized query against an event record across name, tags, and asset filename.
     */
    public static function scoreEvent(string $query, array $event): float
    {
        $name = (string) ($event['event_name'] ?? '');
        $tags = (string) ($event['tag_names'] ?? ($event['tag_name'] ?? ''));
        $asset = (string) ($event['filename_original'] ?? '');

        $candidates = [
            [$name, 1.0],
            [$tags, 0.75],
            [$asset, 0.70],
            [trim("$name $tags $asset"), 0.85],
        ];

        $best = 0.0;
        foreach ($candidates as [$field, $weight]) {
            if ($field === '') {
                continue;
            }
            $s = self::score($query, $field) * $weight;
            if ($s > $best) {
                $best = $s;
            }
        }

        return $best;
    }

    private static function normalize(string $s): string
    {
        $lower = function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
        return trim($lower);
    }

    private static function scoreToken(string $tok, string $text, array $words, string $acronym): float
    {
        $best = 0.0;

        foreach ($words as $w) {
            if ($w === $tok) {
                return 95.0;
            }
            if (strpos($w, $tok) === 0 && 90.0 > $best) {
                $best = 90.0;
            }
        }
        if ($best >= 90.0) {
            return $best;
        }

        if (strpos($text, $tok) !== false) {
            return 82.0;
        }

        $len = strlen($tok);
        if ($len >= 2 && $acronym !== '') {
            if ($acronym === $tok) {
                return 80.0;
            }
            if (strpos($acronym, $tok) !== false) {
                $best = max($best, 76.0);
            }
        }

        // Typo tolerance via Damerau-Levenshtein (optimal string alignment)
        if ($len <= 2) {
            $maxDist = 0;
        } elseif ($len <= 4) {
            $maxDist = 1;
        } elseif ($len <= 7) {
            $maxDist = 2;
        } else {
            $maxDist = min(3, (int) floor($len / 3));
        }

        if ($maxDist > 0) {
            foreach ($words as $w) {
                $wLen = strlen($w);
                if (abs($wLen - $len) <= $maxDist) {
                    $dist = self::damerauDistance($tok, $w);
                    if ($dist <= $maxDist) {
                        $score = max(50.0, 78.0 - ($dist * 12.0));
                        if ($score > $best) {
                            $best = $score;
                        }
                    }
                }
                if ($len >= 4 && $wLen > $len) {
                    $prefixes = [substr($w, 0, $len)];
                    if ($wLen >= $len + 1) {
                        $prefixes[] = substr($w, 0, $len + 1);
                    }
                    foreach ($prefixes as $prefix) {
                        $dist = self::damerauDistance($tok, $prefix);
                        if ($dist <= $maxDist) {
                            $score = max(50.0, 78.0 - ($dist * 12.0)) - 3.0;
                            if ($score > $best) {
                                $best = $score;
                            }
                        }
                    }
                }
            }
        }

        // Ordered subsequence match within a single word
        if ($len >= 2) {
            foreach ($words as $w) {
                $wLen = strlen($w);
                if ($wLen < $len) {
                    continue;
                }
                if (self::isSubsequence($tok, $w)) {
                    $ratio = $len / $wLen;
                    $sameFirst = ($tok[0] === $w[0]);
                    if ($ratio >= 0.4 || ($sameFirst && $ratio >= 0.35)) {
                        $score = min(72.0, 45.0 + (25.0 * $ratio) + ($sameFirst ? 5.0 : 0.0));
                        if ($score > $best) {
                            $best = $score;
                        }
                    }
                }
            }
        }

        // Ordered subsequence match across the full text
        if ($len >= 3) {
            $subseqScore = self::scoreTextSubsequence($tok, $text);
            if ($subseqScore > $best) {
                $best = $subseqScore;
            }
        }

        return $best;
    }

    private static function isSubsequence(string $needle, string $haystack): bool
    {
        $nLen = strlen($needle);
        $hLen = strlen($haystack);
        $j = 0;
        for ($i = 0; $i < $hLen && $j < $nLen; $i++) {
            if ($haystack[$i] === $needle[$j]) {
                $j++;
            }
        }
        return $j === $nLen;
    }

    private static function scoreTextSubsequence(string $tok, string $text): float
    {
        $tLen = strlen($tok);
        $xLen = strlen($text);
        if ($xLen < $tLen) {
            return 0.0;
        }

        $ti = 0;
        $firstIdx = -1;
        $lastIdx = -1;
        $prevMatchIdx = -2;
        $consecutive = 0;
        $boundaryHits = 0;

        for ($xi = 0; $xi < $xLen && $ti < $tLen; $xi++) {
            if ($text[$xi] === $tok[$ti]) {
                if ($firstIdx === -1) {
                    $firstIdx = $xi;
                }
                if ($prevMatchIdx === $xi - 1) {
                    $consecutive++;
                }
                if ($xi === 0 || !self::isAlnumChar($text[$xi - 1])) {
                    $boundaryHits++;
                }
                $prevMatchIdx = $xi;
                $lastIdx = $xi;
                $ti++;
            }
        }

        if ($ti !== $tLen) {
            return 0.0;
        }

        $span = $lastIdx - $firstIdx + 1;
        if ($span <= ($tLen * 2.5) || $boundaryHits >= 2) {
            return min(62.0, 35.0 + ($boundaryHits * 6.0) + ($consecutive * 2.5));
        }

        return 0.0;
    }

    private static function isAlnumChar(string $ch): bool
    {
        if ($ch === '') {
            return false;
        }
        $code = ord($ch[0]);
        return ($code >= 48 && $code <= 57)
            || ($code >= 65 && $code <= 90)
            || ($code >= 97 && $code <= 122);
    }

    /**
     * Optimal string alignment (Damerau-Levenshtein) distance with 64-char cap.
     */
    private static function damerauDistance(string $a, string $b): int
    {
        $lenA = strlen($a);
        $lenB = strlen($b);
        if ($lenA > 64) {
            $a = substr($a, 0, 64);
            $lenA = 64;
        }
        if ($lenB > 64) {
            $b = substr($b, 0, 64);
            $lenB = 64;
        }

        if ($lenA === 0) {
            return $lenB;
        }
        if ($lenB === 0) {
            return $lenA;
        }

        $d = [];
        for ($i = 0; $i <= $lenA; $i++) {
            $d[$i] = array_fill(0, $lenB + 1, 0);
            $d[$i][0] = $i;
        }
        for ($j = 0; $j <= $lenB; $j++) {
            $d[0][$j] = $j;
        }

        for ($i = 1; $i <= $lenA; $i++) {
            for ($j = 1; $j <= $lenB; $j++) {
                $cost = ($a[$i - 1] === $b[$j - 1]) ? 0 : 1;
                $val = min(
                    $d[$i - 1][$j] + 1,
                    $d[$i][$j - 1] + 1,
                    $d[$i - 1][$j - 1] + $cost
                );
                if ($i > 1 && $j > 1 && $a[$i - 1] === $b[$j - 2] && $a[$i - 2] === $b[$j - 1]) {
                    $val = min($val, $d[$i - 2][$j - 2] + $cost);
                }
                $d[$i][$j] = $val;
            }
        }

        return $d[$lenA][$lenB];
    }
}
