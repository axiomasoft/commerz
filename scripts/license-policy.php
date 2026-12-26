<?php

declare(strict_types=1);

/**
 * Verifies every locked non-dev dependency license matches `.github/license-policy.json`.
 */
$root = dirname(__DIR__);
$policyRaw = file_get_contents($root.'/.github/license-policy.json');
$lockRaw = file_get_contents($root.'/composer.lock');

if (! is_string($policyRaw) || ! is_string($lockRaw)) {
    fwrite(STDERR, "[license-policy] Missing policy or composer.lock\n");
    exit(1);
}

/** @var array{allowed: list<string>, exceptions: array<string, string>} $policy */
$policy = json_decode($policyRaw, true, flags: JSON_THROW_ON_ERROR);
/** @var array{packages: list<array{name: string, license?: list<string>}>} $lock */
$lock = json_decode($lockRaw, true, flags: JSON_THROW_ON_ERROR);

$allowed = array_fill_keys($policy['allowed'], true);
$exceptions = $policy['exceptions'];
$violations = [];

foreach ($lock['packages'] as $package) {
    $name = $package['name'];
    if (isset($exceptions[$name])) {
        continue;
    }

    $licenses = $package['license'] ?? [];
    $ok = false;

    foreach ($licenses as $license) {
        if (isset($allowed[$license])) {
            $ok = true;
            break;
        }
    }

    if (! $ok) {
        $violations[] = $name.': '.($licenses === [] ? 'UNKNOWN' : implode(' OR ', $licenses));
    }
}

if ($violations !== []) {
    fwrite(STDERR, "[license-policy] FAIL — disallowed production dependency licenses:\n");
    foreach ($violations as $violation) {
        fwrite(STDERR, "  - {$violation}\n");
    }
    exit(1);
}

fwrite(STDOUT, sprintf("[license-policy] OK — %d production packages verified.\n", count($lock['packages'])));
