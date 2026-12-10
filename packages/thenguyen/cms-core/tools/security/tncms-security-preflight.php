<?php

declare(strict_types=1);

/*
 * TN CMS security identity preflight — standalone operator tool.
 *
 * Run it from the NEW release package against an installed site that still runs
 * the OLD release, before replacing any source file:
 *
 *   php tncms-security-preflight.php --site=/path/to/site            (read-only report)
 *   php tncms-security-preflight.php --site=/path/to/site --approve=TNSEC1-...
 *
 * It boots the target site's own Laravel application (its vendor, .env and
 * database) and evaluates the SAME preflight code the cutover migration
 * re-evaluates (G-0B), so both compute the same fingerprint. Without --approve it
 * changes nothing. With --approve it only writes storage/app/security/identity-approval
 * when the fingerprint matches the current state; it never grants a role.
 *
 * Command line only. Do not copy this file into a web-accessible directory.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

$options = getopt('', ['site:', 'approve::', 'json']);
$site = isset($options['site']) ? rtrim((string) $options['site'], '/\\') : '';

if ($site === '' || ! is_file($site.'/bootstrap/app.php') || ! is_file($site.'/vendor/autoload.php')) {
    fwrite(STDERR, "Usage: php tncms-security-preflight.php --site=/path/to/installed/site [--approve=FINGERPRINT] [--json]\n");
    exit(2);
}

$src = dirname(__DIR__, 2).'/src/Security/Identity';

require $site.'/vendor/autoload.php';

foreach (['CanonicalEmail', 'PrivilegedIdentityPreflight', 'SecurityUpgradeBlocked', 'IdentityCutoverGate'] as $class) {
    if (! class_exists('TheNguyen\\CMS\\Security\\Identity\\'.$class, true)) {
        require $src.'/'.$class.'.php';
    }
}

$app = require $site.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use TheNguyen\CMS\Security\Identity\IdentityCutoverGate;
use TheNguyen\CMS\Security\Identity\PrivilegedIdentityPreflight;

$report = (new PrivilegedIdentityPreflight)->run();

if (isset($options['json'])) {
    fwrite(STDOUT, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
} else {
    fwrite(STDOUT, 'Status: '.$report['status'].($report['blocking'] !== [] ? ' ('.implode(', ', $report['blocking']).')' : '')."\n");
    fwrite(STDOUT, "Super Admin role holders (membership alone does not prove legitimate ownership):\n");

    foreach ($report['role_holders'] as $r) {
        fwrite(STDOUT, sprintf("  #%d  %s  <%s>  assigned=%s  usable_password=%s  verified=%s\n",
            $r['id'], $r['name'], $r['email'], $r['assigned_at'] ?? '-', $r['usable_password'] ? 'yes' : 'NO', $r['verified'] ? 'yes' : 'no'));
    }

    foreach ($report['email_only'] as $e) {
        fwrite(STDOUT, sprintf("  legacy configured e-mail without the role: #%d <%s> (gets NO authority after the upgrade)\n", $e['id'], $e['email']));
    }

    if ($report['missing_configured'] > 0) {
        fwrite(STDOUT, '  '.$report['missing_configured']." configured legacy e-mail(s) have no account\n");
    }

    foreach ($report['collisions'] as $c) {
        fwrite(STDOUT, '  BLOCKER canonical e-mail collision: accounts #'.implode(', #', $c['ids'])."\n");
    }

    if ($report['non_ascii'] !== []) {
        fwrite(STDOUT, '  BLOCKER non-ASCII identity e-mail: accounts #'.implode(', #', $report['non_ascii'])."\n");
    }

    fwrite(STDOUT, 'Fingerprint: '.$report['fingerprint']."\n");
}

if (! array_key_exists('approve', $options)) {
    exit($report['status'] === 'blocked' ? 3 : 0);
}

$given = trim((string) $options['approve']);

if ($report['status'] !== 'ready_for_approval') {
    fwrite(STDERR, "Not approvable in state '{$report['status']}'.\n");
    exit(3);
}

if (! hash_equals($report['fingerprint'], $given)) {
    fwrite(STDERR, "The fingerprint does not match the current privileged identity state; review again.\n");
    exit(4);
}

$file = IdentityCutoverGate::writeApprovalFile($report['fingerprint']);
fwrite(STDOUT, "Approved: written to {$file}. Upgrade now; any identity change before the upgrade invalidates the approval.\n");
exit(0);
