<?php

declare(strict_types=1);

namespace SilverShop\Courses\Extension;

use SilverShop\Model\Order;
use SilverStripe\Core\Extension;

/**
 * Applied to {@link \SilverStripe\Omnipay\Model\Payment}. A new payment for a cart with courses holds its seats
 * ({@see OrderCoursesExtension::holdCourseSeats()}): while the customer pays online, nobody else can take them.
 *
 * @extends Extension<\SilverStripe\Omnipay\Model\Payment>
 */
class PaymentSeatHoldExtension extends Extension
{
    private bool $isNew = false;

    protected function onBeforeWrite(): void
    {
        $this->isNew = !$this->getOwner()->isInDB();
    }

    protected function onAfterWrite(): void
    {
        if (!$this->isNew) {
            return;
        }
        $this->isNew = false;

        $orderID = (int) $this->getOwner()->getField('OrderID');
        $order = $orderID > 0 ? Order::get()->byID($orderID) : null;
        if ($order && $order->hasMethod('holdCourseSeats')) {
            $order->holdCourseSeats();
        }
    }
}
