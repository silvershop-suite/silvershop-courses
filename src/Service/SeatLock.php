<?php

declare(strict_types=1);

namespace SilverShop\Courses\Service;

use SilverStripe\ORM\DB;

/**
 * A database lock per session, so two customers can't both take the last seat: the second waits until the first one's
 * order is placed or its seats are held, and is then checked again. Taken in a fixed order (by ID), so two carts with
 * the same sessions can't wait for each other. Released when the request ends.
 *
 * Only where the database can lock (MySQL; Silverstripe's `Database::getLock()`); elsewhere it does nothing.
 */
class SeatLock
{
    /**
     * How long a request waits for another one's lock, in seconds.
     */
    public const WAIT = 10;

    /** @var array<string, true> */
    private static array $held = [];

    private static bool $releaseOnShutdown = false;

    /**
     * @param array<int, int> $sessionIDs
     */
    public static function lock(array $sessionIDs): void
    {
        $connection = DB::get_conn();
        $ids = array_values(array_unique(array_filter(array_map('intval', $sessionIDs))));
        sort($ids);
        foreach ($ids as $id) {
            $name = self::name($id);
            if (isset(self::$held[$name])) {
                continue;
            }
            // Not canLock(): on MySQL that says whether the lock is free, not whether locks work. A database without
            // locks answers false here, and then nothing waits.
            if ($connection->getLock($name, self::WAIT)) {
                self::$held[$name] = true;
            }
        }
        if (self::$held !== [] && !self::$releaseOnShutdown) {
            self::$releaseOnShutdown = true;
            register_shutdown_function([self::class, 'releaseAll']);
        }
    }

    public static function releaseAll(): void
    {
        foreach (array_keys(self::$held) as $name) {
            try {
                DB::get_conn()->releaseLock($name);
            } catch (\Throwable) {
                // The connection may be gone already; a lock ends with it.
            }
        }
        self::$held = [];
    }

    private static function name(int $sessionID): string
    {
        return 'silvershop-courses-session-' . $sessionID;
    }
}
