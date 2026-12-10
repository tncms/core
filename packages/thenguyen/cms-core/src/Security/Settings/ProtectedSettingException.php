<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security\Settings;

use TheNguyen\CMS\Security\SecurityInvariantViolation;

/**
 * A write to a protected setting outside its owning
 * service. The message names the key class, never a value.
 */
final class ProtectedSettingException extends SecurityInvariantViolation {}
