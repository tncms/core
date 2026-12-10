<?php

declare(strict_types=1);

namespace Tests\Unit\PackageTrust;

use PHPUnit\Framework\TestCase;

/**
 * Brief §34: with ext-sodium unavailable the verifier must fail explicitly and
 * never treat verification as successful. A child PHP is started with the
 * parent's php.ini minus every sodium extension line; Core has no sodium
 * polyfill, so nothing may silently substitute for Ed25519.
 */
final class SodiumUnavailableTest extends TestCase
{
    public function test_verification_fails_closed_as_invalid_crypto_unavailable(): void
    {
        $ini = php_ini_loaded_file();
        if ($ini === false) {
            $this->markTestSkipped('No php.ini loaded: sodium cannot be removed for the child process.');
        }
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'tncms-c3-nosodium-'.bin2hex(random_bytes(4));
        mkdir($dir);
        $childIni = $dir.DIRECTORY_SEPARATOR.'php.ini';
        $lines = array_filter(file($ini, FILE_IGNORE_NEW_LINES) ?: [], fn (string $l): bool => preg_match('/^\s*extension\s*=\s*"?(php_)?sodium/i', $l) !== 1);
        file_put_contents($childIni, implode(PHP_EOL, $lines).PHP_EOL);
        $root = dirname(__DIR__, 3);
        $script = $dir.DIRECTORY_SEPARATOR.'probe.php';
        file_put_contents($script, '<?php
require '.var_export($root.'/vendor/autoload.php', true).';
use TheNguyen\CMS\PackageTrust\{PackageTrustVerifier, TrustContext, TrustVocabulary, AttestationVerifier, TrustState};
$fx = '.var_export($root.'/tests/Fixtures/PackageTrust/interop-r1/', true).';
$r = (new PackageTrustVerifier)->verify($fx."packages/tn-sample-1.0.0.zip", file_get_contents($fx."packages/tn-sample-1.0.0.attestation.json"), null, TrustContext::nonProduction());
echo json_encode(["sodium" => extension_loaded("sodium"), "fn" => function_exists("sodium_crypto_sign_verify_detached"), "available" => TrustVocabulary::cryptoAvailable(),
  "classification" => $r->classification->value, "reason" => $r->reason, "trusted" => $r->isTrusted()]);
');
        try {
            $p = proc_open([PHP_BINARY, '-c', $childIni, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($p);
        } finally {
            @unlink($childIni);
            @unlink($script);
            @rmdir($dir);
        }
        $this->assertSame(0, $code, $err.$out);
        $r = json_decode((string) $out, true);
        if (($r['sodium'] ?? true) === true) {
            $this->markTestSkipped('sodium is compiled into this PHP build and cannot be disabled.');
        }
        $this->assertSame(['sodium' => false, 'fn' => false, 'available' => false, 'classification' => 'INVALID', 'reason' => 'crypto_unavailable', 'trusted' => false], $r);
    }
}
