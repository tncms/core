<?php

declare(strict_types=1);

/*
 * Regenerate tests/Fixtures/PackageTrust/interop-r1 (TEST ONLY).
 *
 * The signing side is the Marketplace offline/isolated-signer tool, run as a
 * separate process (it is NOT loaded into Core). This script only builds the
 * package ZIPs, drives a throwaway TEST ceremony and copies the PUBLIC outputs:
 * bootstrap, root metadata, revocations, package bytes and signed attestations.
 *
 * Secrets live only in a random directory under the system temp dir (outside
 * any Git tree), are never printed, and are overwritten + deleted on exit.
 *
 * Usage (PHP 8.3+ with sodium + zip):
 *   php tests/Support/PackageTrust/generate_interop_fixtures.php \
 *       --tool=<marketplace>/tools/trust/tncms-trust.php
 */

$opts = getopt('', ['tool:']);
$tool = realpath((string) ($opts['tool'] ?? ''));
if ($tool === false || ! is_file($tool)) {
    fwrite(STDERR, "--tool=<path to tncms-trust.php> is required\n");
    exit(2);
}
$out = __DIR__.'/../../Fixtures/PackageTrust/interop-r1';
$work = sys_get_temp_dir().DIRECTORY_SEPARATOR.'tncms-c3-interop-'.bin2hex(random_bytes(8));
$sec = $work.DIRECTORY_SEPARATOR.'sec';
$pub = $work.DIRECTORY_SEPARATOR.'pub';
mkdir($sec, 0700, true);
mkdir($pub, 0700, true);

$wipe = static function () use ($work): void {
    if (! is_dir($work)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        if ($f->isFile()) {
            file_put_contents($f->getPathname(), random_bytes(max(64, (int) $f->getSize())));
            unlink($f->getPathname());
        } else {
            rmdir($f->getPathname());
        }
    }
    rmdir($work);
};
register_shutdown_function($wipe);

$t = static function (string ...$args) use ($tool): void {
    $cmd = array_merge([PHP_BINARY, $tool], $args);
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $o = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($p) !== 0) {
        fwrite(STDERR, 'tool failed: '.$args[0].': '.$o."\n"); // the tool prints kids and public data only
        exit(1);
    }
};

$keys = ['root-a' => 'root', 'root-b' => 'root', 'core' => 'core-package', 'pkg' => 'package', 'release' => 'release', 'grant' => 'grant', 'vendor-acme' => 'vendor'];
foreach ($keys as $name => $role) {
    $t('keygen', '--role='.$role, '--env=test', '--secret-out='.$sec.'/'.$name.'.secret.json', '--public-out='.$pub.'/'.$name.'.pub.json');
}

$issued = gmdate('Y-m-d\TH:i:s\Z', time() - 3600);
$t('root-new', '--env=test', '--root='.$pub.'/root-a.pub.json,'.$pub.'/root-b.pub.json', '--root-threshold=1',
    '--core-package='.$pub.'/core.pub.json', '--package='.$pub.'/pkg.pub.json', '--release='.$pub.'/release.pub.json',
    '--grant='.$pub.'/grant.pub.json', '--reserved=tn-sample,tn-sample-theme,tn-yanked', '--issued-at='.$issued, '--out='.$work.'/root-1.payload.json');
$t('sign', '--in='.$work.'/root-1.payload.json', '--secret='.$sec.'/root-a.secret.json', '--state='.$work.'/state.json', '--out='.$work.'/root-1.json');
$t('export-bootstrap', '--root='.$work.'/root-1.json', '--out='.$work.'/bootstrap.json');

file_put_contents($work.'/acme.delegation.json', json_encode(['vendor' => 'acme', 'threshold' => 1, 'keys' => [$pub.'/vendor-acme.pub.json'],
    'scope' => ['types' => ['plugin', 'theme'], 'slugs' => ['acme-*'], 'channels' => ['stable', 'beta']],
    'valid_from' => $issued, 'valid_until' => gmdate('Y-m-d\TH:i:s\Z', time() + 2 * 365 * 86400)], JSON_UNESCAPED_SLASHES));
$t('root-next', '--from='.$work.'/root-1.json', '--add-vendor='.$work.'/acme.delegation.json', '--issued-at='.$issued, '--out='.$work.'/root-2.payload.json');
$t('sign', '--in='.$work.'/root-2.payload.json', '--secret='.$sec.'/root-a.secret.json', '--prev='.$work.'/root-1.json',
    '--bootstrap='.$work.'/bootstrap.json', '--state='.$work.'/state.json', '--out='.$work.'/root-2.json');

/** Build a package ZIP from name => contents. */
$zip = static function (string $path, array $files): array {
    $z = new ZipArchive;
    $z->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($files as $name => $body) {
        $z->addFromString($name, $body);
    }
    $z->close();

    return ['sha256' => hash_file('sha256', $path), 'size' => filesize($path)];
};
$plugin = static fn (string $slug, string $version): array => [
    $slug.'/plugin.json' => json_encode(['name' => $slug, 'slug' => $slug, 'version' => $version, 'author' => 'TEST'], JSON_PRETTY_PRINT),
    $slug.'/src/Provider.php' => "<?php\n// TEST fixture for CORE-C3 R1\n",
];
$packages = [
    'tn-sample-1.0.0' => ['plugin', 'tn-sample', '1.0.0', 'pkg', $plugin('tn-sample', '1.0.0')],
    'tn-sample-theme-1.0.0' => ['theme', 'tn-sample-theme', '1.0.0', 'pkg', [
        'tn-sample-theme/theme.json' => json_encode(['name' => 'TN Sample Theme', 'slug' => 'tn-sample-theme', 'version' => '1.0.0', 'author' => 'TEST']),
        'tn-sample-theme/views/layouts/app.blade.php' => "<!doctype html>\n",
    ]],
    'tncms-core-1.0.0-beta.7.1.99' => ['core', 'tncms', '1.0.0-beta.7.1.99', 'core', [
        'tncms-upgrade.json' => json_encode(['product' => 'TNCMS', 'package_type' => 'core-upgrade', 'target_version' => '1.0.0-beta.7.1.99']),
        'payload/README.txt' => "TEST core upgrade fixture (never applied)\n",
    ]],
    'acme-widget-2.0.0' => ['plugin', 'acme-widget', '2.0.0', 'vendor-acme', $plugin('acme-widget', '2.0.0')],
    'tn-yanked-1.0.0' => ['plugin', 'tn-yanked', '1.0.0', 'pkg', $plugin('tn-yanked', '1.0.0')],
];

@mkdir($out.'/packages', 0777, true);
$manifest = ['schema' => 'tncms.core.c3-interop-fixtures/v1', 'warning' => 'TEST ONLY. Public outputs of a throwaway TEST ceremony run with the Marketplace R6 tool; no secret exists anywhere.', 'packages' => []];
$typeMap = ['core' => 'core-upgrade', 'plugin' => 'plugin', 'theme' => 'theme'];
foreach ($packages as $file => [$type, $slug, $version, $signer, $files]) {
    $digest = $zip($out.'/packages/'.$file.'.zip', $files);
    file_put_contents($work.'/req.json', json_encode(['schema' => 'tncms.trust.package-signing-request/v1', 'environment' => 'test',
        'attestation_schema' => 'tncms.tum.package-attestation/v1',
        'fields' => ['type' => $type, 'slug' => $slug, 'version' => $version, 'package_type' => $typeMap[$type], 'sha256' => $digest['sha256'], 'size' => $digest['size']]], JSON_UNESCAPED_SLASHES));
    $t('sign-package', '--request='.$work.'/req.json', '--secret='.$sec.'/'.$signer.'.secret.json', '--bootstrap='.$work.'/bootstrap.json',
        '--chain='.$work.'/root-2.json', '--certified-at='.$issued, '--out='.$out.'/packages/'.$file.'.attestation.json');
    $manifest['packages'][$file] = ['type' => $type, 'slug' => $slug, 'version' => $version, 'signer_role' => $signer === 'vendor-acme' ? 'vendor' : ($signer === 'core' ? 'core-package' : 'package')] + $digest;
}

$y = $manifest['packages']['tn-yanked-1.0.0'];
file_put_contents($work.'/revocations-1.payload.json', json_encode(['schema' => 'tncms.trust.revocations/v1', 'issuer' => 'tncms', 'environment' => 'test',
    'sequence' => 1, 'issued_at' => $issued, 'expires_at' => gmdate('Y-m-d\TH:i:s\Z', strtotime($issued) + 30 * 86400),
    'entries' => [['kind' => 'package', 'type' => 'plugin', 'slug' => 'tn-yanked', 'version' => '1.0.0', 'sha256' => $y['sha256'], 'revoked_at' => $issued, 'reason' => 'TEST yank']]], JSON_UNESCAPED_SLASHES));
$t('sign', '--in='.$work.'/revocations-1.payload.json', '--secret='.$sec.'/release.secret.json', '--bootstrap='.$work.'/bootstrap.json',
    '--chain='.$work.'/root-2.json', '--out='.$out.'/revocations-1.json');

foreach (['bootstrap.json', 'root-2.json'] as $f) {
    copy($work.'/'.$f, $out.'/'.$f);
}
$manifest['issued_at'] = $issued;
$manifest['files'] = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($out, FilesystemIterator::SKIP_DOTS)) as $f) {
    if ($f->getFilename() !== 'MANIFEST.json') {
        $manifest['files'][str_replace('\\', '/', substr($f->getPathname(), strlen($out) + 1))] = hash_file('sha256', $f->getPathname());
    }
}
ksort($manifest['files']);
file_put_contents($out.'/MANIFEST.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
echo 'interop fixtures written: '.count($manifest['files'])." public files\n";
