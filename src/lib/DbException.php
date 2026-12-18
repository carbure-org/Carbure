<?php

/**
 * DbException.php
 *
 * An error of the database
 *
 * @author     Ludovic Toinel
 * @copyright  2026 Carbure App
 */

namespace Carbure\Lib;

use Exception;

/**
 * Error raised by Db: its message may hold the SQL query or the answer of the database
 * (names of tables and keys, values), so it is written in the log and never sent to the
 * client (Webservice::isInternal()). Still an Exception: answered with a 500.
 */
final class DbException extends Exception
{
}
