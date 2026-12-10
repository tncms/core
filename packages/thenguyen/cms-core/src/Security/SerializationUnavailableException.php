<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security;

use RuntimeException;

/**
 * The serialization lock row is missing: protected mutations fail closed.
 */
final class SerializationUnavailableException extends RuntimeException {}
