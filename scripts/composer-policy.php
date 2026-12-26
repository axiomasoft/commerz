<?php

declare(strict_types=1);

/**
 * Verifies root and package composer.json manifests allow only approved plugins and contain no forbidden script commands.
 */
$root = dirname(__DIR__);
$policyRaw = file_get_contents($root.'/.github/composer-policy.json');

if (! is_string($policyRaw)) {
    fwrite(STDERR, "[composer-policy] Missing .github/composer-policy.json\n");
    exit(1);
}

/** @var array{plugins: array<string, string>, forbidden_script_commands: list<string>} $policy */
$policy = json_decode($policyRaw, true, flags: JSON_THROW_ON_ERROR);
$allowedPlugins = $policy['plugins'];
$forbidden = $policy['forbidden_script_commands'];

$packageManifests = glob($root.'/packages/*/composer.json');
$manifests = [$root.'/composer.json', ...(is_array($packageManifests) ? $packageManifests : [])];
$violations = [];

foreach ($manifests as $manifest) {
    $raw = file_get_contents($manifest);
    if (! is_string($raw)) {
        $violations[] = basename($manifest).': unreadable';

        continue;
    }

    $relative = substr($manifest, strlen($root) + 1);
    /** @var array{config?: array{allow-plugins?: array<string, bool>}, scripts?: array<string, string|list<string>>} $data */
    $data = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);

    foreach ($data['config']['allow-plugins'] ?? [] as $plugin => $enabled) {
        if ($enabled === true && ! isset($allowedPlugins[$plugin])) {
            $violations[] = "{$relative}: unapproved composer plugin '{$plugin}'";
        }
    }

    foreach ($data['scripts'] ?? [] as $scriptName => $definition) {
        $commands = is_array($definition) ? $definition : [$definition];
        foreach ($commands as $command) {
            foreach ($forbidden as $token) {
                if (preg_match('/\b'.preg_quote($token, '/').'\b/i', $command) === 1) {
                    $violations[] = "{$relative}: script '{$scriptName}' uses forbidden command '{$token}'";
                }
            }
        }
    }
}

if ($violations !== []) {
    fwrite(STDERR, "[composer-policy] FAIL:\n");
    foreach ($violations as $violation) {
        fwrite(STDERR, "  - {$violation}\n");
    }
    exit(1);
}

fwrite(STDOUT, sprintf("[composer-policy] OK — %d composer manifests verified.\n", count($manifests)));
