<?php

declare(strict_types=1);

namespace TheNguyen\CMS\FaultIsolation;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The Core self-contained error response (Fault Isolation contract §9, AR-2 L7)
 * for tainted processes and every recovery-context denial: `errors.cms-{status}`
 * or `errors.cms-error`, never the `theme::` namespace, never exception detail.
 * If even the Core view fails, a static page is returned.
 */
final class CoreFailurePage
{
    public const HARDENING_HEADERS = [
        'Cache-Control' => 'no-store, private',
        'Content-Security-Policy' => "frame-ancestors 'none'",
        'X-Content-Type-Options' => 'nosniff',
    ];

    public static function response(int $status = 503, ?Request $request = null, array $headers = []): Response
    {
        $headers = self::HARDENING_HEADERS + $headers + ($status === 503 ? ['Retry-After' => '60'] : []);
        $title = $status === 503 ? 'Service unavailable' : 'Error';
        $message = $status === 503
            ? 'The site is temporarily unavailable. Please try again later.'
            : 'The request could not be completed.';

        if ($request !== null && $request->expectsJson()) {
            return response()->json(['message' => $title], $status, $headers);
        }

        try {
            $view = View::exists('errors.cms-'.$status) ? 'errors.cms-'.$status : 'errors.cms-error';
            $html = View::make($view, [
                'status' => $status,
                'title' => $title,
                'message' => $message,
                'brand' => 'TN CMS',
                'homeUrl' => '/',
                'searchUrl' => null,
                'homeLabel' => 'Home',
                'searchLabel' => 'Search',
            ])->render();
        } catch (Throwable) {
            $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="robots" content="noindex"><title>'.$status.' '.$title.'</title></head><body><h1>'.$status.' '.$title.'</h1><p>'.$message.'</p></body></html>';
        }

        return response($html, $status, $headers + ['Content-Type' => 'text/html; charset=UTF-8']);
    }
}
