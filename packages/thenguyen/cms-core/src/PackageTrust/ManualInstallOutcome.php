<?php

declare(strict_types=1);

namespace TheNguyen\CMS\PackageTrust;

/** Manual-install policy outcome (does not replace the C-3 classification). */
enum ManualInstallOutcome: string
{
    case Allow = 'allow';
    case RequireOverride = 'require_override';
    case Deny = 'deny';
}
