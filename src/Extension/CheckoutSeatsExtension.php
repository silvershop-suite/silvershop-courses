<?php

declare(strict_types=1);

namespace SilverShop\Courses\Extension;

use SilverShop\Cart\ShoppingCart;
use SilverShop\Courses\Model\ClassSession;
use SilverShop\Courses\Service\SeatLock;
use SilverStripe\Core\Extension;

/**
 * Applied to the checkout ({@link \SilverShop\Page\CheckoutPageController}). When a form of the checkout is sent with
 * courses in the cart, the sessions are locked first ({@link SeatLock}) and the cart is checked again: a customer who
 * sends at the same moment as another, for the last seat, waits for the other one and then finds the seat taken (core
 * takes the line out and says the order has changed). Without a database that can lock, it only checks again.
 *
 * @extends Extension<\SilverShop\Page\CheckoutPageController>
 */
class CheckoutSeatsExtension extends Extension
{
    protected function onBeforeInit(): void
    {
        $request = $this->getOwner()->getRequest();
        if (!$request || !$request->isPOST()) {
            return;
        }
        $cart = ShoppingCart::singleton();
        $order = $cart->current();
        if (!$order || !$order->hasMethod('getCourseItems')) {
            return;
        }

        $sessions = [];
        foreach ($order->getCourseItems() as $item) {
            $session = $item->getCourseSession();
            if ($session instanceof ClassSession) {
                $sessions[] = (int) $session->ID;
            }
        }
        if ($sessions === []) {
            return;
        }

        SeatLock::lock($sessions);
        // Again, now that nobody else can place or hold these seats: takes out what was taken meanwhile.
        $cart->current();
    }
}
