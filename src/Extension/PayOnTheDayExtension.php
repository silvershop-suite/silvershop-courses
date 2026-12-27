<?php

declare(strict_types=1);

namespace SilverShop\Courses\Extension;

use SilverShop\Cart\ShoppingCart;
use SilverShop\Model\Order;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Extension;
use SilverStripe\Omnipay\Model\Payment;

/**
 * Applied to the checkout ({@link \SilverShop\Page\CheckoutPageController}). With
 * {@see OrderCoursesExtension::$pay_on_the_day} on and a cart with nothing but courses, "pay on the day" is one of the
 * payment methods, for every request of the checkout (core checks the chosen method against that list when the form is
 * sent too). With anything else in the cart it isn't offered.
 *
 * @extends Extension<\SilverShop\Page\CheckoutPageController>
 */
class PayOnTheDayExtension extends Extension
{
    protected function onBeforeInit(): void
    {
        if (self::offeredFor(ShoppingCart::curr())) {
            $gateways = (array) Payment::config()->get('allowed_gateways');
            if (!in_array(OrderCoursesExtension::PAY_ON_THE_DAY, $gateways, true)) {
                $gateways[] = OrderCoursesExtension::PAY_ON_THE_DAY;
                Config::modify()->set(Payment::class, 'allowed_gateways', $gateways);
            }
        }
    }

    /**
     * Whether paying on the day is offered for this order: switched on, and only courses in it.
     */
    public static function offeredFor(?Order $order): bool
    {
        return $order instanceof Order
            && (bool) OrderCoursesExtension::config()->get('pay_on_the_day')
            && $order->hasMethod('hasOnlyCourses')
            && $order->hasOnlyCourses();
    }
}
