<?php
// What the administrator asks of every new secret, whoever creates it and by
// whatever way. Those already there are left as they are.
declare(strict_types=1);

// The rules in force, and what they leave of the lifetimes on offer. One that
// cannot be understood stops creation rather than being left out: whoever wrote
// it believes it applies.
//
// @return array{longest:?int,reads:?int,lifetimes:array<string,?int>,default:string}
function creation_rules(array $config): array
{
    $longest = $config['max_lifetime'] ?? null;
    // Less than the date and time fields can express would leave them useless.
    if ($longest !== null && (!is_int($longest) || $longest < 300)) {
        throw new InvalidArgumentException('max_lifetime, in config.php, is a whole number of seconds, 300 or more, or null.');
    }
    $reads = $config['max_reads'] ?? null;
    if ($reads !== null && (!is_int($reads) || $reads < 1 || $reads > 100)) {
        throw new InvalidArgumentException('max_reads, in config.php, is a whole number from 1 to 100, or null.');
    }

    $lifetimes = $config['expirations'];
    $default = (string) $config['default_expiration'];
    if ($longest !== null) {
        $lifetimes = array_filter($lifetimes, static fn (?int $seconds): bool => $seconds !== null && $seconds <= $longest);
        if ($lifetimes === []) {
            throw new InvalidArgumentException('No lifetime of "expirations", in config.php, is within max_lifetime.');
        }
        // The nearest to what was meant to be offered first.
        if (!array_key_exists($default, $lifetimes)) {
            $default = (string) array_search(max($lifetimes), $lifetimes, true);
        }
    }
    return ['longest' => $longest, 'reads' => $reads, 'lifetimes' => $lifetimes, 'default' => $default];
}

// The numbers of reads the form lists, the highest allowed among them.
//
// @return list<int>
function reads_on_offer(?int $most): array
{
    $usual = [1, 2, 3, 5, 10, 20];
    if ($most === null) {
        return $usual;
    }
    return [...array_filter($usual, static fn (int $count): bool => $count < $most), $most];
}

// The rule a new secret breaks, as the message to answer with and what goes in
// it, or null. Nothing is brought back within the rules on its own: a secret
// destroyed sooner than its author was told is lost for the reader.
//
// Only what we can see for ourselves makes a rule. A password does not: its author
// would have to be taken at their word.
//
// @return array{string,array<string,string>}|null
function broken_rule(array $rules, ?int $reads, ?int $expires, int $now): ?array
{
    if ($rules['longest'] !== null && ($expires === null || $expires > $now + $rules['longest'])) {
        return ['rule_lifetime', [
            'choices' => implode(', ', array_keys($rules['lifetimes'])),
            'latest' => gmdate('Y-m-d H:i', $now + $rules['longest']),
        ]];
    }
    if ($rules['reads'] !== null && ($reads === null || $reads > $rules['reads'])) {
        return ['rule_reads', ['max' => (string) $rules['reads']]];
    }
    return null;
}
