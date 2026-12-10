<?php

declare(strict_types=1);

namespace App\Filament\Admin\Components;

use Filament\Tables\Columns\ImageColumn;

/**
 * An image column whose state is already a public URL, as Core stores media (`/uploads/Y/m/file`, an
 * absolute or a protocol-relative URL). Filament's ImageColumn reads anything that does not pass
 * FILTER_VALIDATE_URL (root-relative, spaces, non-ASCII, `//host`) as a path on the default disk and,
 * on the private `local` disk, signs `/storage/{path}`. This column never re-resolves the value
 * — Filament still escapes it into `src`.
 *
 * No Core producer stores another scheme (data:, javascript:, file:, blob:, ...): such a value shows the
 * placeholder instead of a malformed `{APP_URL}/data:...` link.
 */
final class PublicImageColumn extends ImageColumn
{
    public function getImageUrl(?string $state = null): ?string
    {
        if (! filled($state)) {
            return null;
        }
        // Browsers ignore leading whitespace and control characters before a scheme.
        if (preg_match('/^[\x00-\x20]*([a-z][a-z0-9+.\-]*):/i', $state, $m) === 1 && ! \in_array(strtolower($m[1]), ['http', 'https'], true)) {
            return null;
        }

        return url($state);
    }
}
