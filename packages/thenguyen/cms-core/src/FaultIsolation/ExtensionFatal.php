<?php

declare(strict_types=1);

namespace TheNguyen\CMS\FaultIsolation;

use Illuminate\Http\Request;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Fault Isolation §3.1 for failures that never reach a Core `try` around extension code (WP-A1, NEW-02-D2-004,
 * TD-CORE-014):
 *
 * - a PHP fatal (memory exhaustion, time limit, compile error) arrives here as Symfony's FatalError from the framework's
 *   shutdown handler; it is extension failure when it happened inside a Core-marked extension stage
 *   ({@see ExtensionTaint::enter()}) or, while the framework is still booting, in a file under the plugins or themes
 *   root;
 * - a Throwable thrown by a plugin provider's boot() inside the framework's own provider boot loop (no Core frame
 *   there) is extension failure when the framework is still booting and the exception originates in extension code.
 *
 * Either way the process is tainted and answers only the Core self-contained 503: no theme view, no message, no
 * path, whatever APP_DEBUG says. Anything not attributable to an extension is left to the framework (null).
 */
final class ExtensionFatal
{
    public static function response(Throwable $e, Request $request): ?Response
    {
        if ($e instanceof ExtensionBootstrapFailed) {
            return null;
        }

        $booting = ! app()->isBooted();
        $source = self::attribute($e, $booting);

        if ($source === null) {
            return null;
        }

        $limit = self::bytes((string) ini_get('memory_limit'));

        if ($e instanceof FatalError && $limit > 0 && str_starts_with($e->getMessage(), 'Allowed memory size')) {
            // The failing allocation exhausted the limit: allow this terminal response a little room to render.
            @ini_set('memory_limit', (string) ($limit + 32 * 1024 * 1024));
        }

        return ExtensionBootstrapFailed::during($source[0], $source[1], $e)->render($request);
    }

    /** @return array{0: string, 1: string}|null [source, stage] */
    public static function attribute(Throwable $e, bool $booting): ?array
    {
        $frame = ExtensionTaint::running();

        if ($e instanceof FatalError) {
            if ($frame !== null) {
                return [$frame['source'], $frame['stage'].':fatal'];
            }

            $source = $booting ? self::sourceOfFile($e->getFile()) : null;

            return $source === null ? null : [$source, 'fatal'];
        }

        if (! $booting) {
            return null;
        }

        foreach ([$e->getFile(), ...array_column($e->getTrace(), 'file')] as $file) {
            if (is_string($file) && ($source = self::sourceOfFile($file)) !== null) {
                return [$source, 'boot'];
            }
        }

        return null;
    }

    /** 'plugin:<slug>' or 'theme:<slug>' when the file lies inside the plugins or themes root, else null. */
    public static function sourceOfFile(string $file): ?string
    {
        $files = self::spellings($file);

        foreach (['plugin' => 'cms.paths.plugins', 'theme' => 'cms.paths.themes'] as $kind => $key) {
            try {
                $root = (string) config($key, base_path($kind.'s'));
            } catch (Throwable) {
                continue;
            }

            // An empty root would resolve to the working directory and claim Core files.
            if (trim($root) === '') {
                continue;
            }

            // As written and as resolved, so a plugin folder reached through a symlink or junction still counts.
            foreach (self::spellings($root) as $prefix) {
                $prefix = rtrim($prefix, '/').'/';

                foreach ($files as $candidate) {
                    if ($prefix !== '/' && str_starts_with($candidate, $prefix)) {
                        $slug = strtok(substr($candidate, strlen($prefix)), '/');

                        return is_string($slug) && $slug !== '' ? $kind.':'.$slug : null;
                    }
                }
            }
        }

        return null;
    }

    /** @return list<string> the path as given and as resolved, '/'-separated, case-folded on Windows */
    private static function spellings(string $path): array
    {
        $real = @realpath($path);
        $fold = static fn (string $p): string => DIRECTORY_SEPARATOR === '\\' ? strtolower(str_replace('\\', '/', $p)) : $p;

        return array_values(array_unique(array_filter([$fold($path), $real === false ? null : $fold($real)])));
    }

    private static function bytes(string $limit): int
    {
        $value = (int) $limit;

        return match (strtolower(substr(trim($limit), -1))) {
            'g' => $value * 1024 ** 3,
            'm' => $value * 1024 ** 2,
            'k' => $value * 1024,
            default => $value,
        };
    }
}
