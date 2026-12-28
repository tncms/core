<?php

declare(strict_types=1);

namespace Tests\Support;

use PDO;
use PDOException;
use RuntimeException;

/**
 * The only MySQL/MariaDB server a test that creates and drops its own schemas (or probes a server at all) may use:
 * one the run explicitly declared disposable. There is no default endpoint and no fallback.
 *
 * Declaration (environment, `<P>` = TNCMS_TEST_MYSQL by default, TNCMS_TEST_MARIADB for the MariaDB engine cases):
 *  - <P>_DISPOSABLE = the name of a `tncms_disposable_*` marker schema that exists on that server;
 *  - <P>_DISPOSABLE_TOKEN = the token the harness wrote into `<marker>`.`tncms_disposable_owner` (its only row);
 *  - <P>_HOST, <P>_PORT, <P>_USER (required), <P>_PASSWORD (optional);
 *  - <P>_ALLOW_SCHEMAS = other schemas the run owns there, comma-separated exact names (optional).
 *
 * {@see configured()} decides from the environment alone, before any connection: no marker means no server, and any
 * spelling of a loopback/this-host endpoint on port 3306 (the shared development database server) is refused.
 * {@see connect()} then refuses a server whose marker schema or owner row is not the declared one, or that holds
 * schemas the run does not own. Only after that may the caller write.
 */
final class DisposableMySql
{
    public const MARKER = 'TNCMS_TEST_MYSQL_DISPOSABLE';

    public const OWNER_TABLE = 'tncms_disposable_owner';

    /** Appended to every refusal: what the harness must create and declare (OD-H2-3). */
    public const HARNESS_HINT = 'The harness must create the marker schema and its owner row on the disposable server '
        .'(CREATE DATABASE tncms_disposable_<run>; CREATE TABLE tncms_disposable_<run>.tncms_disposable_owner (token VARCHAR(128) NOT NULL); '
        .'INSERT the token) and declare TNCMS_TEST_MYSQL_DISPOSABLE, _DISPOSABLE_TOKEN, _HOST, _PORT, _USER '
        .'(TNCMS_TEST_MARIADB_* for the MariaDB engine cases). See tests/README.md.';

    /** Schema prefixes created (and dropped) by the tests that use a disposable server. */
    public const TEST_PREFIXES = ['cdq_scr1_', 'tncms_c19_', 'tncms_dbsnap_', 'tncms_mgrst_', 'tncms_upgtx_', 'tncms_upgwin_'];

    private const SHARED_PORT = 3306;

    private const SYSTEM_SCHEMAS = ['information_schema', 'mysql', 'performance_schema', 'sys'];

    /** Names that reach this host (or, from a container, the Docker host) without being a loopback literal. */
    private const HOST_ALIASES = ['localhost', 'ip6-localhost', 'ip6-loopback', 'host.docker.internal', 'gateway.docker.internal', 'docker.for.win.localhost', 'docker.for.mac.localhost', 'kubernetes.docker.internal'];

    /**
     * @param  array<string, string>  $env  usually getenv()
     * @return array{host:string, port:string, user:string, password:string, marker:string, token:string, allow:list<string>}|null null when the run declared no disposable server
     *
     * @throws RuntimeException when the run declared one with an incomplete or unsafe configuration
     */
    public static function configured(array $env, string $prefix = 'TNCMS_TEST_MYSQL'): ?array
    {
        $marker = (string) ($env["{$prefix}_DISPOSABLE"] ?? '');

        if ($marker === '') {
            return null;
        }

        if (preg_match('/^tncms_disposable_[a-z0-9_]{1,40}$/', $marker) !== 1) {
            throw new RuntimeException("{$prefix}_DISPOSABLE must name a tncms_disposable_* marker schema, got '{$marker}'.");
        }

        foreach (['HOST', 'PORT', 'USER', 'DISPOSABLE_TOKEN'] as $key) {
            if ((string) ($env["{$prefix}_{$key}"] ?? '') === '') {
                throw new RuntimeException("{$prefix}_{$key} must be set for a disposable server; there is no default. ".self::HARNESS_HINT);
            }
        }

        [$host, $port, $token] = [$env["{$prefix}_HOST"], $env["{$prefix}_PORT"], $env["{$prefix}_DISPOSABLE_TOKEN"]];

        if (preg_match('/^[A-Za-z0-9._:\[\]-]{1,253}$/', $host) !== 1) {
            throw new RuntimeException("{$prefix}_HOST must be a host name or address, got '{$host}'.");
        }

        if (preg_match('/^0*[0-9]{1,5}$/', $port) !== 1 || (int) $port < 1 || (int) $port > 65535) {
            throw new RuntimeException("{$prefix}_PORT must be a port number, got '{$port}'.");
        }

        if (preg_match('/^[A-Za-z0-9_-]{16,128}$/', $token) !== 1) {
            throw new RuntimeException("{$prefix}_DISPOSABLE_TOKEN must be 16-128 characters [A-Za-z0-9_-].");
        }

        if (self::isSharedEndpoint($host, (int) $port)) {
            throw new RuntimeException("Refusing {$host}:{$port}: it reaches this host's port 3306, the shared server, never a disposable one.");
        }

        return [
            'host' => $host,
            'port' => (string) (int) $port,
            'user' => $env["{$prefix}_USER"],
            'password' => (string) ($env["{$prefix}_PASSWORD"] ?? ''),
            'marker' => $marker,
            'token' => $token,
            'allow' => array_values(array_filter(array_map('trim', explode(',', (string) ($env["{$prefix}_ALLOW_SCHEMAS"] ?? ''))))),
        ];
    }

    /**
     * Whether host:port is this machine's port 3306 however it is spelled: loopback/unspecified literals in any
     * notation (127.1, 0x7f.1, 2130706433, [::1], ::ffff:127.0.0.1, 0.0.0.0), localhost names, Docker host aliases,
     * this machine's name, or a name/address that resolves to a loopback or local-interface address.
     *
     * @param  list<string>|null  $resolved  the host's addresses (null: resolve now; given by pure tests)
     * @param  list<string>|null  $local  this machine's interface addresses (null: read now; given by pure tests)
     */
    public static function isSharedEndpoint(string $host, int $port, ?array $resolved = null, ?array $local = null): bool
    {
        if ($port !== self::SHARED_PORT) {
            return false;
        }

        $name = rtrim(strtolower(trim($host, " []")), '.');

        if ($name === '' || in_array($name, self::HOST_ALIASES, true) || str_ends_with($name, '.localhost') || $name === strtolower((string) gethostname())) {
            return true;
        }

        $local ??= self::localAddresses();

        foreach (self::addressesOf($name, $resolved) as $address) {
            if (self::isLoopbackOrUnspecified($address) || in_array(self::canonical($address), array_map(self::canonical(...), $local), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Why the server's schemas do not show a server this run owns, or null when they do.
     *
     * @param  list<string>  $schemas  SHOW DATABASES
     * @param  list<string>  $allow
     */
    public static function ownershipProblem(string $marker, array $schemas, array $allow): ?string
    {
        if (! in_array($marker, $schemas, true)) {
            return "it has no marker schema `{$marker}`, so it is not declared disposable";
        }

        $owned = [...self::SYSTEM_SCHEMAS, $marker, ...$allow];
        $foreign = array_values(array_filter($schemas, static function (string $s) use ($owned): bool {
            foreach (self::TEST_PREFIXES as $prefix) {
                if (str_starts_with($s, $prefix)) {
                    return false;
                }
            }

            return ! in_array($s, $owned, true);
        }));

        return $foreign === [] ? null : 'it holds schemas this run does not own: '.implode(', ', $foreign);
    }

    /**
     * Why the marker's owner rows do not prove this run's harness created it, or null when they do.
     *
     * @param  list<string>|null  $tokens  rows of `<marker>`.tncms_disposable_owner, null when the table is absent
     */
    public static function tokenProblem(string $marker, string $token, ?array $tokens): ?string
    {
        if ($tokens === null) {
            return "its marker schema `{$marker}` has no ".self::OWNER_TABLE.' table, so no harness claimed it';
        }

        return $tokens === [$token] ? null : "the owner row of `{$marker}` is not this run's token";
    }

    /**
     * Connect and verify ownership before anything is written. The only statements are SHOW DATABASES and a SELECT
     * of the owner row.
     *
     * @param  array{host:string, port:string, user:string, password:string, marker:string, token:string, allow:list<string>}  $config
     *
     * @throws RuntimeException when the server is not the declared disposable one
     */
    public static function connect(array $config): PDO
    {
        $pdo = new PDO("mysql:host={$config['host']};port={$config['port']};charset=utf8mb4", $config['user'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3]);
        $problem = self::ownershipProblem($config['marker'], $pdo->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN), $config['allow']);

        if ($problem === null) {
            try {
                $tokens = $pdo->query("SELECT token FROM `{$config['marker']}`.`".self::OWNER_TABLE.'`')->fetchAll(PDO::FETCH_COLUMN);
            } catch (PDOException) {
                $tokens = null;
            }
            $problem = self::tokenProblem($config['marker'], $config['token'], $tokens === null ? null : array_map('strval', $tokens));
        }

        if ($problem !== null) {
            throw new RuntimeException("Refusing MySQL at {$config['host']}:{$config['port']}: {$problem}. ".self::HARNESS_HINT);
        }

        return $pdo;
    }

    /** @return list<string> */
    /** @param  list<string>|null  $resolved  DNS answer to use instead of a lookup (pure tests); literals are always parsed */
    private static function addressesOf(string $name, ?array $resolved): array
    {
        if (filter_var($name, FILTER_VALIDATE_IP) !== false) {
            return [$name];
        }

        $v4 = self::inetAton($name);

        if ($v4 !== null) {
            return [long2ip($v4)];
        }

        // shortcut: IPv4 (A) resolution only; a name that resolves to IPv6 only is not followed. The marker/token
        // check in connect() still refuses such a server unless a harness claimed it.
        return $resolved ?? (gethostbynamel($name) ?: []);
    }

    /** inet_aton() semantics: 1-4 parts, each decimal, 0x hex or 0-leading octal; the last part fills the rest. */
    private static function inetAton(string $name): ?int
    {
        $parts = explode('.', $name);

        if (count($parts) > 4) {
            return null;
        }

        $values = [];

        foreach ($parts as $part) {
            $values[] = match (true) {
                preg_match('/^0x[0-9a-f]{0,8}$/', $part) === 1 => (int) hexdec(substr($part, 2) ?: '0'),
                preg_match('/^0[0-7]{0,11}$/', $part) === 1 => (int) octdec($part),
                preg_match('/^[1-9][0-9]{0,9}$/', $part) === 1 => (int) $part,
                default => null,
            };

            if (end($values) === null) {
                return null;
            }
        }

        $last = array_pop($values);

        foreach ($values as $value) {
            if ($value > 255) {
                return null;
            }
        }

        if ($last >= 256 ** (4 - count($values))) {
            return null;
        }

        foreach ($values as $i => $value) {
            $last += $value << (8 * (3 - $i));
        }

        return $last;
    }

    private static function isLoopbackOrUnspecified(string $address): bool
    {
        $canonical = self::canonical($address);

        if (str_starts_with($canonical, '::ffff:') && filter_var(substr($canonical, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $canonical = substr($canonical, 7);
        }

        return $canonical === '::1' || $canonical === '::' || $canonical === '0.0.0.0' || str_starts_with($canonical, '127.');
    }

    private static function canonical(string $address): string
    {
        $packed = @inet_pton(trim($address, '[]'));

        return $packed === false ? strtolower($address) : (string) inet_ntop($packed);
    }

    /** @return list<string> */
    private static function localAddresses(): array
    {
        $out = [];

        foreach (function_exists('net_get_interfaces') ? (net_get_interfaces() ?: []) : [] as $interface) {
            foreach ($interface['unicast'] ?? [] as $unicast) {
                if (isset($unicast['address'])) {
                    $out[] = (string) $unicast['address'];
                }
            }
        }

        return $out;
    }
}
