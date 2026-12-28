<?php
// The two READMEs, which must not drift apart.
declare(strict_types=1);

group('Documentation — bilingual README');

// Two READMEs always end up diverging if nothing watches them. What can be
// checked mechanically is the structure: a section added on one side and not
// the other is the real case, and it is caught here. The content itself
// remains the reviewer's responsibility.
function readme_headings(string $file): array
{
    $headings = [];
    $inFence = false;
    foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
        // Lines inside a code block may start with "#" without being
        // headings: the shell comments in the examples are full of them.
        if (str_starts_with($line, '```')) {
            $inFence = !$inFence;
            continue;
        }
        if ($inFence || !preg_match('/^(#{1,6})\s+(.*)$/', $line, $m)) {
            continue;
        }
        // The level and the emoji identify the section without depending on
        // the language: the heading text is precisely what gets translated.
        preg_match('/^([^\p{L}\p{N}]*)/u', trim($m[2]), $icon);
        $headings[] = strlen($m[1]) . ':' . trim($icon[1]);
    }
    return $headings;
}

test('both READMEs exist and point at each other', function () {
    $root = ROOT;
    assert_true(is_file("$root/README.md"), 'README.md (English) present');
    assert_true(is_file("$root/README.fr.md"), 'README.fr.md (French) present');
    assert_contains('README.fr.md', file_get_contents("$root/README.md"), 'the English one points at the French');
    assert_contains('README.md', file_get_contents("$root/README.fr.md"), 'the French one points at the English');
});

test('both READMEs have the same section structure', function () {
    $root = ROOT;
    $en = readme_headings("$root/README.md");
    $fr = readme_headings("$root/README.fr.md");
    assert_true($en !== [], 'headings were actually found');
    assert_eq(
        $fr,
        $en,
        "structure diverges between README.md and README.fr.md\n"
        . "(level:emoji, in order — a section was added, removed or moved on one side only)"
    );
});

test('both READMEs announce the same test count', function () {
    // A figure updated on one side only is the easiest drift to commit, and
    // the most visible to a reader.
    $root = ROOT;
    $count = static function (string $file): array {
        preg_match_all('/(\d+)\s+tests/', file_get_contents($file), $m);
        // And the table under it adds up to the same.
        preg_match_all('/^\| [^|]+ \| (\d+) \| /m', file_get_contents($file), $rows);
        assert_eq((int) $m[1][0], array_sum($rows[1]), basename($file) . ': the suites add up to the total');
        return array_unique($m[1]);
    };
    assert_eq($count("$root/README.fr.md"), $count("$root/README.md"), 'same counts announced');
});

test('the version shown is the latest one in the changelog', function () {
    preg_match('/^## \\[(\\d[^\\]]*)\\]/m', file_get_contents(ROOT . '/CHANGELOG.md'), $m);
    assert_eq($m[1], STASHBIN_VERSION, 'STASHBIN_VERSION in src/html.php follows each release');
});
