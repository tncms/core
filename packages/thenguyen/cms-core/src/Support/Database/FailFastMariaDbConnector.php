<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Support\Database;

use Illuminate\Database\Connectors\MariaDbConnector;

/** Laravel's MariaDbConnector that remembers a failed connect briefly ({@see RemembersFailedConnects}, P09-NEW-002). */
final class FailFastMariaDbConnector extends MariaDbConnector
{
    use RemembersFailedConnects;
}
