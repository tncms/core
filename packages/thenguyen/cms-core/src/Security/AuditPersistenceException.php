<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Security;

use RuntimeException;

/**
 * A required security audit row could not be written. Thrown inside the protected
 * transaction so the associated mutation rolls back.
 */
final class AuditPersistenceException extends RuntimeException {}
