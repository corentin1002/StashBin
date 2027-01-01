<?php
// The documents that exist in two languages, which must not drift apart, and the
// links between all of them.
declare(strict_types=1);

group('Documentation — two languages, several files');

// Two versions always end up diverging if nothing watches them. What can be
// checked mechanically is the structure: a section added on one side and not
// the other is the real case, and it is caught here. The content itself
// remains the reviewer's responsibility.
function headings(string $file): array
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

$pairs = ['README', 'DEPLOYMENT', 'docs/ADMINISTRATION', 'docs/API', 'docs/STRUCTURE'];

test('each document in two languages exists in both, and points at the other', function () use ($pairs) {
    foreach (glob(ROOT . '/docs/*.md') as $file) {
        assert_true(in_array('docs/' . preg_replace('/(\.fr)?\.md$/', '', basename($file)), $pairs, true), basename($file) . ' is checked here');
    }
    foreach ($pairs as $name) {
        assert_contains('(' . basename($name) . '.fr.md)', (string) file_get_contents(ROOT . "/$name.md"), "$name.md points at the French");
        assert_contains('(' . basename($name) . '.md)', (string) file_get_contents(ROOT . "/$name.fr.md"), "$name.fr.md points at the English");
        assert_contains(basename($name) . '.md', (string) file_get_contents(ROOT . '/README.md'), "$name.md can be found from the README");
        assert_contains(basename($name) . '.fr.md', (string) file_get_contents(ROOT . '/README.fr.md') . 'README.fr.md', "$name.fr.md too");
    }
});

test('both languages have the same section structure', function () use ($pairs) {
    foreach ($pairs as $name) {
        $en = headings(ROOT . "/$name.md");
        assert_true($en !== [], 'headings were actually found');
        assert_eq(
            headings(ROOT . "/$name.fr.md"),
            $en,
            "structure diverges between $name.md and $name.fr.md\n"
            . "(level:emoji, in order — a section was added, removed or moved on one side only)"
        );
    }
});

test('both languages give the same commands', function () use ($pairs) {
    // Without the comments, nor what is between < and >: both are translated.
    $commands = static function (string $file): array {
        preg_match_all('/^ *```(?:bash|sh|cron|ini|apache|nginx|powershell|sql|php)\n(.*?)^ *```/ms', (string) file_get_contents($file), $m);
        $lines = explode("\n", (string) preg_replace(['~(^|\s)(#|//).*$~m', '/<[^>\n]*>/', '/"[^"\n]*"/'], ['', '<>', '""'], implode('', $m[1])));
        return array_values(array_filter(array_map('trim', $lines)));
    };
    foreach ($pairs as $name) {
        assert_eq($commands(ROOT . "/$name.md"), $commands(ROOT . "/$name.fr.md"), "$name.md and $name.fr.md");
    }
    assert_true(count($commands(ROOT . '/DEPLOYMENT.md')) > 50, 'commands were actually found');
});

test('every link between the documents leads somewhere', function () {
    // As GitHub makes them: lower case, no punctuation, dashes for spaces.
    $anchor = static fn (string $title): string => str_replace(
        ' ', '-', (string) preg_replace('/[^\p{L}\p{N}\p{M} _-]/u', '', strtolower(trim($title)))
    );
    $anchors = static function (string $file) use ($anchor): array {
        $text = (string) preg_replace('/^```.*?^```/ms', '', (string) file_get_contents($file));
        preg_match_all('/^#{1,6} (.+)$/m', $text, $m);
        return array_map($anchor, $m[1]);
    };
    $checked = 0;
    foreach ([...glob(ROOT . '/*.md'), ...glob(ROOT . '/*/*.md')] as $file) {
        $text = (string) preg_replace('/^```.*?^```/ms', '', (string) file_get_contents($file));
        preg_match_all('/\]\((?!https?:|mailto:)([^)#\s]*)(?:#([^)\s]*))?\)/', $text, $links, PREG_SET_ORDER);
        foreach ($links as $link) {
            $target = $link[1] === '' ? $file : dirname($file) . '/' . $link[1];
            $said = substr($file, strlen(ROOT) + 1) . ": $link[0]";
            assert_true(file_exists($target), "$said: no such file");
            assert_true(!isset($link[2]) || in_array(rawurldecode($link[2]), $anchors($target), true), "$said: no such section");
            $checked++;
        }
    }
    assert_true($checked > 40, "links were actually found: $checked");
});

test('the pages link to documents that exist', function () {
    foreach (glob(ROOT . '/public/*.php') as $page) {
        $source = (string) file_get_contents($page);
        preg_match_all("/documentation_url\\('([^']+)'\\)/", $source, $m);
        foreach ($m[1] as $name) {
            foreach (['', '.fr'] as $language) {
                assert_true(file_exists(ROOT . "/docs/$name$language.md"), basename($page) . ": docs/$name$language.md");
            }
        }
        // A section is renamed without anybody thinking of the pages.
        assert_not_contains("PROJECT_URL) . '#", $source, basename($page) . ' names a document, not a section of the README');
    }
    assert_contains('/docs/API.fr.md', documentation_url('API', 'fr'), 'in French for a French reader');
    assert_contains('/' . STASHBIN_VERSION . '/docs/API.md', documentation_url('API', 'de'), 'in English for the others, and for this version');
});

test('config.php lists every environment variable it accepts', function () {
    preg_match_all("/'(STASHBIN_[A-Z_]+)'/", (string) file_get_contents(ROOT . '/src/config.php'), $m);
    assert_true(count($m[1]) > 25, 'variables were actually found');
    // The comment shortens a family to its endings: STASHBIN_LDAP_URI, _TYPE.
    $comment = strstr((string) file_get_contents(ROOT . '/config.php'), "\nreturn [", true);
    foreach ($m[1] as $variable) {
        $ending = (string) preg_replace('/^STASHBIN_(DB|LDAP|SSO)(?=_)/', '', $variable);
        assert_matches("/(?<![A-Z_])($variable|$ending)(?![A-Z_])/", $comment, $variable);
    }
});

test('the version shown is the latest one in the changelog', function () {
    preg_match('/^## \\[(\\d[^\\]]*)\\]/m', file_get_contents(ROOT . '/CHANGELOG.md'), $m);
    assert_eq($m[1], STASHBIN_VERSION, 'STASHBIN_VERSION in src/html.php follows each release');
});

test('the guide installs the version it describes', function () {
    foreach (['DEPLOYMENT.md', 'DEPLOYMENT.fr.md'] as $guide) {
        preg_match_all('/(?:^version=|--branch )(\d+\.\d+\.\d+)/m', (string) file_get_contents(ROOT . "/$guide"), $m);
        assert_eq(3, count($m[1]), "$guide: to install, to update, and on shared hosting");
        assert_eq([STASHBIN_VERSION], array_values(array_unique($m[1])), $guide);
    }
});

test('the backup script of the guide refuses to back up a database that is not there', function () {
    $dir = sys_get_temp_dir() . '/stashbin-backup-' . getmypid();
    mkdir($dir);
    foreach (['DEPLOYMENT.md', 'DEPLOYMENT.fr.md'] as $guide) {
        assert_eq(1, preg_match('/```sh\n(#!\/bin\/sh\n(?:(?!```).)*?sqlite3.*?)```/s', (string) file_get_contents(ROOT . "/$guide"), $m), "$guide: the script");
        $script = str_replace(['/var/www/StashBin/data', '/var/backups/stashbin'], [$dir, $dir], $m[1]);
        exec('sh -c ' . escapeshellarg($script) . ' 2>&1', $said, $code);
        assert_eq(1, $code, "$guide: it fails");
        assert_contains($dir, implode("\n", $said), 'and says where it looked');
        assert_eq([], glob("$dir/*"), 'leaving no empty copy behind');
    }
    rmdir($dir);
});

test('the API reference lists every code the API answers with', function () {
    $codes = [];
    foreach ([...glob(ROOT . '/src/*.php'), ROOT . '/public/api.php'] as $file) {
        preg_match_all("/(?:json_error|new Refusal)\\(\\d+, '([a-z_]+)'|'code' => '([a-z_]+)'/", (string) file_get_contents($file), $m);
        array_push($codes, ...array_filter([...$m[1], ...$m[2]]));
    }
    $codes = array_unique($codes);
    assert_true(count($codes) > 20 && in_array('internal_error', $codes, true), 'codes were actually found: ' . implode(' ', $codes));
    foreach (['API.md', 'API.fr.md'] as $name) {
        $table = implode("\n", preg_grep('/^\\| \\d{3} \\|/', file(ROOT . "/docs/$name")));
        foreach ($codes as $code) {
            assert_contains("`$code`", $table, "$name: $code");
        }
    }
});

test('the map of the project names every file of the code', function () {
    foreach (['STRUCTURE.md', 'STRUCTURE.fr.md'] as $name) {
        $map = (string) file_get_contents(ROOT . "/docs/$name");
        foreach (['src/*.php', 'public/*.php', 'bin/*.php', 'clients/stash.*'] as $files) {
            foreach (glob(ROOT . "/$files") as $file) {
                assert_matches('/(?<![a-z-])' . preg_quote(basename($file), '/') . '/', $map, "$name: " . basename($file));
            }
        }
    }
});
