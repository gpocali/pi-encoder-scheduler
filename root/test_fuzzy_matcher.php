<?php
/**
 * Unit tests for FuzzyMatcher.
 * Run with: php root/test_fuzzy_matcher.php
 * Or without extensions: php -n root/test_fuzzy_matcher.php
 */

declare(strict_types=1);

require_once __DIR__ . '/admin/includes/FuzzyMatcher.php';

function assertTrue(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }
}

function assertSame($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        fwrite(
            STDERR,
            "FAIL: $message\n  Expected: " . var_export($expected, true) . "\n  Actual:   " . var_export($actual, true) . "\n"
        );
        exit(1);
    }
}

// 1. Exact, prefix, and substring scoring
assertSame(100.0, FuzzyMatcher::score('', 'Anything'), 'Empty query returns 100.0');
assertSame(0.0, FuzzyMatcher::score('hofs', ''), 'Empty text returns 0.0');
assertSame(100.0, FuzzyMatcher::score('Hofstra', 'hofstra'), 'Case-insensitive exact match');
assertSame(96.0, FuzzyMatcher::score('hofs', 'Hofstra Basketball'), 'Prefix match returns 96.0');
assertSame(92.0, FuzzyMatcher::score('ball', 'Hofstra Basketball'), 'Substring match returns 92.0');

// 2. Regression test for scoreEvent("hofs", ...) across realistic WRHU/HAWC events
// Including events where 'hofs' triggers scoreTextSubsequence with $xi > 0 (e.g. 'WRHU ...' or 'Morning Show ...')
$hofstraEvent = [
    'event_name' => 'Hofstra Men\'s Basketball vs Delaware',
    'tag_names' => 'WRHU',
    'filename_original' => 'hofstra_mens_basketball.png',
];
$nonHofstraSubseqEvent = [
    'event_name' => 'The Other Afternoon Show',
    'tag_names' => 'WRHU, HAWC',
    'filename_original' => 'afternoon_show_graphic.png',
];
$unrelatedEvent = [
    'event_name' => 'Late Night Jazz',
    'tag_names' => 'WRHU',
    'filename_original' => 'jazz_cover.png',
];

$hofstraScore = FuzzyMatcher::scoreEvent('hofs', $hofstraEvent);
$subseqScore = FuzzyMatcher::scoreEvent('hofs', $nonHofstraSubseqEvent);
$unrelatedScore = FuzzyMatcher::scoreEvent('hofs', $unrelatedEvent);

assertTrue($hofstraScore >= 90.0, "Hofstra event should score highly for 'hofs', got $hofstraScore");
assertTrue($subseqScore >= 0.0, "Non-matching subsequence event should return numeric score without error, got $subseqScore");
assertSame(0.0, $unrelatedScore, "Unrelated event should score 0.0 for 'hofs'");

// 3. Direct scoreTextSubsequence boundary check ($xi > 0 non-alnum vs alnum)
$boundarySubseq = FuzzyMatcher::score('abc', 'xx alpha beta charlie');
$nonBoundarySubseq = FuzzyMatcher::score('abc', 'xx xaxbxc');
assertTrue($boundarySubseq > 0.0, "Word-boundary subsequence 'abc' should match 'xx alpha beta charlie', got $boundarySubseq");
assertSame(0.0, $nonBoundarySubseq, "Non-boundary non-compact subsequence 'abc' should not match 'xx xaxbxc'");

// 4. Multi-token queries and typo tolerance
$multiToken = FuzzyMatcher::score('wrhu jazz', 'Late Night Jazz on WRHU FM');
$typoMatch = FuzzyMatcher::score('hofsra', 'Hofstra Pride');
assertTrue($multiToken > 70.0, "Multi-token query should match out-of-order words, got $multiToken");
assertTrue($typoMatch > 50.0, "Typo query 'hofsra' should match 'Hofstra Pride', got $typoMatch");

// 5. Malformed UTF-8 input should not cause TypeError or false from preg_split
$badUtf8Event = [
    'event_name' => "\xFF\xFE Hofstra Special",
    'tag_names' => "\x80WRHU",
    'filename_original' => "graphic_\xFF.png",
];
$badUtf8Score = FuzzyMatcher::scoreEvent("hofs", $badUtf8Event);
assertTrue($badUtf8Score > 0.0, "Malformed UTF-8 event text should still match 'hofs' safely, got $badUtf8Score");

$badUtf8QueryScore = FuzzyMatcher::score("\xFF\xFE hofs", "Hofstra Special");
assertTrue($badUtf8QueryScore >= 0.0, "Malformed UTF-8 query should not throw TypeError, got $badUtf8QueryScore");

echo "All FuzzyMatcher tests passed.\n";
