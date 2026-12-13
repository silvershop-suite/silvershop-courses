<?php

declare(strict_types=1);

namespace SilverShop\Courses\Extension;

use Psr\Log\LoggerInterface;
use SilverShop\Courses\Service\BookingConfirmationSender;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Extension;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Model\List\ArrayList;

/**
 * Applied to {@link \SilverShop\Model\Order}. On payment it:
 *
 *  1. Fires the LMS integration seam — `onCourseAccessGranted($member, $courseProduct, $session, $orderItem)` — once
 *     per course line, so any bridge (a dedicated LMS, a future silvershop/courses-lms companion, Shopify-Flow-style
 *     "grant access on purchase") can enrol the buyer. This module ships no LMS; this is its single, documented
 *     content-delivery boundary.
 *  2. Sends the self-contained booking-confirmation email with the .ics calendar invite (config-gated). Reminders
 *     (T-24h) are deliberately left to silvershop-suite/order-notifications as a v2 integration and are not sent here.
 *
 * @extends Extension<\SilverShop\Model\Order>
 */
class OrderCoursesExtension extends Extension
{
    use Configurable;

    /**
     * Send the built-in booking-confirmation email (with .ics) when an order with course lines is paid. Turn off
     * to let silvershop-suite/order-notifications own the booking email instead.
     */
    private static bool $send_booking_confirmation = true;

    /**
     * React to a paid order: fire the access-granted seam per course line, then send the booking confirmation.
     */
    public function onPaid(): void
    {
        $order = $this->getOwner();

        $courseItems = $this->getCourseItems();
        if (!$courseItems->exists()) {
            return;
        }

        $member = $order->Member();
        $member = ($member && $member->exists()) ? $member : null;

        foreach ($courseItems as $item) {
            $session = $item->hasMethod('getCourseSession') ? $item->getCourseSession() : null;
            $product = $item->Product();
            // The seam: implemented by an LMS bridge as an Order extension method; a no-op when none is installed.
            $order->extend('onCourseAccessGranted', $member, $product, $session, $item);
        }

        if ((bool) static::config()->get('send_booking_confirmation')) {
            try {
                Injector::inst()->get(BookingConfirmationSender::class)->send($order);
            } catch (\Throwable $e) {
                // A failed booking email must never roll back a settled payment: log it, so staff can send it again.
                Injector::inst()->get(LoggerInterface::class)->error(
                    sprintf('Courses, order %d: the booking confirmation could not be sent', $order->ID),
                    ['exception' => $e]
                );
            }
        }
    }

    /**
     * The order lines that are course bookings.
     */
    public function getCourseItems(): ArrayList
    {
        $list = ArrayList::create();
        foreach ($this->getOwner()->Items() as $item) {
            if ($item->hasMethod('getIsCourseLine') && $item->getIsCourseLine()) {
                $list->push($item);
            }
        }

        return $list;
    }

    public function hasCourseItems(): bool
    {
        return $this->getCourseItems()->exists();
    }
}
