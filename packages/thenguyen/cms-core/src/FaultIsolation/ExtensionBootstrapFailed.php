<?php

declare(strict_types=1);

namespace TheNguyen\CMS\FaultIsolation;

use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Extension code threw while this process bootstrapped or ran a lifecycle hook
 * or the activation probe. Taints the process ({@see ExtensionTaint}) and renders
 * only the Core self-contained 503: no theme view, no exception message, whatever
 * APP_DEBUG says. The original exception stays reachable as `previous` for the
 * operator's log and the console.
 */
final class ExtensionBootstrapFailed extends RuntimeException
{
    private function __construct(
        public readonly string $source,
        public readonly string $stage,
        Throwable $previous,
    ) {
        parent::__construct('Extension '.json_encode(mb_substr($source, 0, 80)).' failed during '.$stage.' ('.$previous::class.'). The process is tainted; start a new process.', 0, $previous);
    }

    /** Taint the process and build the exception. Never wraps itself twice. */
    public static function during(string $source, string $stage, Throwable $e): self
    {
        if ($e instanceof self) {
            return $e;
        }

        ExtensionTaint::mark($source, $stage, $e);

        return new self($source, $stage, $e);
    }

    /** Logged once (rate-limited, class only) by ExtensionTaint::mark(). */
    public function report(): bool
    {
        return true;
    }

    public function render(Request $request): Response
    {
        return CoreFailurePage::response(503, $request);
    }
}
