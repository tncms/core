<?php

declare(strict_types=1);

namespace TheNguyen\CMS\Support\Database;

use Illuminate\Database\Connectors\MySqlConnector;

/** Laravel's MySqlConnector that remembers a failed connect briefly ({@see RemembersFailedConnects}, P09-NEW-002). */
final class FailFastMySqlConnector extends MySqlConnector
{
    use RemembersFailedConnects;
}
