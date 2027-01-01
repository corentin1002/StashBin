<?php
// src/rules.php
declare(strict_types=1);

group('Rules for new secrets — creation_rules() / broken_rule()');

$ruled = static fn (array $rules): array => creation_rules($rules + [
    'expirations' => ['1h' => 3600, '1d' => 86400, '1w' => 604800, 'never' => null], 'default_expiration' => '1w',
]);

test('nothing is imposed as delivered, nor by a config.php from before the rules', function () use ($ruled) {
    foreach (['as delivered' => creation_rules(config()), 'older file' => $ruled([])] as $what => $rules) {
        assert_eq([null, null, '1w'], [$rules['longest'], $rules['reads'], $rules['default']], $what);
        assert_eq($what === 'older file', array_key_exists('never', $rules['lifetimes']), "$what: never only where the file has it");
        assert_eq(null, broken_rule($rules, null, null, 1000), "$what: anything goes");
    }
});

test('a longest lifetime takes the longer ones off the list, "never" first', function () use ($ruled) {
    $rules = $ruled(['max_lifetime' => 86400]);
    assert_eq(['1h' => 3600, '1d' => 86400], $rules['lifetimes'], 'the limit itself stays');
    assert_eq('1d', $rules['default'], 'the usual one is too long: the longest left');
    assert_eq('1w', $ruled(['max_lifetime' => 604800])['default'], 'kept when it fits');
});

test('a rule that makes no sense stops everything rather than being left out', function () use ($ruled) {
    foreach ([
        ['max_lifetime' => '7 days'], ['max_lifetime' => 0], ['max_lifetime' => -1], ['max_lifetime' => 86400.0], ['max_lifetime' => false],
        ['max_lifetime' => 600],
        ['max_reads' => 0], ['max_reads' => 101], ['max_reads' => '3'], ['max_reads' => true],
        ['default_reads' => 0], ['default_reads' => 101], ['default_reads' => '1'],
    ] as $wrong) {
        $said = '';
        try {
            $ruled($wrong);
        } catch (InvalidArgumentException $e) {
            $said = $e->getMessage();
        }
        assert_contains((string) key($wrong), $said, json_encode($wrong));
        assert_eq('invalid', rules_state($wrong + config()), 'and the health page knows');
    }
});

test('each rule is held to the second and to the unit', function () use ($ruled) {
    $broken = static fn (array $rule, ?int $reads, ?int $expires): ?string
        => broken_rule($ruled($rule), $reads, $expires, 1000)[0] ?? null;
    assert_eq(null, $broken(['max_lifetime' => 3600], null, 4600), 'the last second allowed');
    assert_eq('rule_lifetime', $broken(['max_lifetime' => 3600], null, 4601), 'one more');
    assert_eq('rule_lifetime', $broken(['max_lifetime' => 3600], null, null), 'never');
    assert_eq(null, $broken(['max_reads' => 3], 3, null), 'the last read allowed');
    assert_eq('rule_reads', $broken(['max_reads' => 3], 4, null), 'one more');
    assert_eq('rule_reads', $broken(['max_reads' => 3], null, null), 'no limit');
});

test('the form starts with a single read, unless the settings say otherwise, and never past the rule', function () use ($ruled) {
    foreach ([
        'a file written before the setting' => [[], 1],
        'no limit, chosen' => [['default_reads' => null], null],
        'another number' => [['default_reads' => 4], 4],
        'more than the rule allows' => [['default_reads' => 10, 'max_reads' => 3], 3],
        'no limit where there is a rule' => [['default_reads' => null, 'max_reads' => 3], 3],
    ] as $what => [$set, $first]) {
        $rules = $ruled($set);
        assert_eq($first, $rules['usual_reads'], $what);
        assert_true($first === null || in_array($first, reads_on_offer($rules['reads'], $first), true), "$what: on the list");
    }
});

test('the numbers of reads on offer stop at the highest allowed, and include it', function () {
    assert_eq([1, 2, 3, 5, 10, 20], reads_on_offer(null, 1), 'no rule');
    foreach ([1 => [1], 3 => [1, 2, 3], 7 => [1, 2, 3, 5, 7], 100 => [1, 2, 3, 5, 10, 20, 100]] as $most => $list) {
        assert_eq($list, reads_on_offer($most, 1), "$most at most");
    }
});

test('the environment sets the rules too, and a slip there is not taken for no rule', function () {
    $read = static function (array $variables): array {
        foreach ($variables as $name => $value) {
            putenv("$name=$value");
        }
        $config = env_overrides(['db' => 'x']);
        array_map('putenv', array_keys($variables));
        return $config;
    };
    $config = $read(['STASHBIN_MAX_LIFETIME' => '86400', 'STASHBIN_MAX_READS' => '3']);
    assert_eq([86400, 3], [$config['max_lifetime'], $config['max_reads']], 'over the file');
    assert_eq('invalid', rules_state($read(['STASHBIN_MAX_READS' => 'three']) + config()), 'a word for a number');
    assert_eq([], array_intersect_key($read([]), ['max_lifetime' => 1, 'max_reads' => 1]), 'absent, it decides nothing');
});
