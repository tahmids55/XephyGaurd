<?php

namespace App\Services\Setup;

use InvalidArgumentException;
use PDOException;

/** Plain-English fix for an install error (DECISIONS #34): what to do, then "run the installer again". */
final class InstallFix
{
    public static function for(string $step, \Throwable $e): string
    {
        $m = $e->getMessage();
        if ($e instanceof PDOException || str_contains($m, 'SQLSTATE')) {
            $code = preg_match('/\[(\d{4})\]/', $m, $x) ? (int) $x[1] : (int) $e->getCode();

            return match ($code) {
                2002, 2003, 2006 => 'MySQL is not running or not listening on DB_HOST:DB_PORT (127.0.0.1:3306). '
                    .'Start the xephyguard-mysql service, check its log, then run the installer again.',
                1045 => 'MySQL refused the password. If this MySQL already had a root password, put it in '
                    .'DB_ROOT_PASSWORD in the data-folder .env; otherwise check DB_USERNAME / DB_PASSWORD there.',
                1044, 1142, 1227 => 'The MySQL account lacks rights. Connect as root (DB_ROOT_PASSWORD) and run the installer again.',
                1049 => 'The database does not exist yet. Run the installer again so the database step creates it.',
                default => 'A database error stopped the install. Check that MySQL is running and the DB_* values in .env, then run again.',
            };
        }
        if (preg_match('/Cannot (create|write|replace)|Permission denied|not writable/i', $m)) {
            return 'Cannot write in the data folder. Run as root (sudo) or Administrator, and check that no file sits '
                .'where a folder should be (ca/, net/), then run again.';
        }
        if ($e instanceof InvalidArgumentException) {
            return 'Fix this value in the installer options or the data-folder .env, then run again.';
        }

        return match ($step) {
            'migrate' => 'Database migration failed. Check MySQL is running and the DB user can create tables, then run again.',
            'ca' => 'Could not create the lab CA. Check XG_CA_DIR in .env points to a writable folder, then run again.',
            'interception_ca' => 'Could not create the proxy\'s interception CA. Check the ca step finished and the data folder is writable, then run again.',
            'bootstrap' => 'Could not create the first lab. Check the database step finished (see above), then run again.',
            default => 'Fix the problem shown above and run the installer again; finished steps are skipped.',
        };
    }
}
