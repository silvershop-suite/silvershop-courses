<?php

declare(strict_types=1);

namespace SilverShop\Courses\Service;

use Psr\Log\LoggerInterface;
use SilverShop\Courses\Model\ClassSession;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;

/**
 * The waitlist of a full session: silvershop-suite/stock-alerts keeps the list and sends the emails. It watches the
 * stock of silvershop/stock, but a session has seats of its own, so this tells it when one is free again: a booking is
 * cancelled ({@link \SilverShop\Courses\Extension\OrderCoursesExtension}), or the shop adds seats ({@link
 * ClassSession}). What this misses (an order that is deleted, for example), the repeating scan of stock-alerts finds.
 *
 * Does nothing without stock-alerts.
 */
class Waitlist
{
    use Injectable;

    private const SERVICE = 'SilverShop\StockAlerts\Service\StockAlertService';

    /**
     * A seat may be free: when the session can be booked, whoever is waiting for it gets an email. Never throws, so it
     * can't stop the cancelling of an order. Returns whether the customers who wait were told.
     */
    public function seatsFreed(ClassSession $session): bool
    {
        $service = self::SERVICE;
        if (!class_exists($service)) {
            return false;
        }

        try {
            if (!$session->canPurchase()) {
                return false;
            }
            Injector::inst()->create($service)->enqueueBackInStock($session);

            return true;
        } catch (\Throwable $e) {
            Injector::inst()->get(LoggerInterface::class)->error(
                sprintf('Courses, session %d: the waitlist could not be told about a free seat', $session->ID),
                ['exception' => $e]
            );

            return false;
        }
    }
}
