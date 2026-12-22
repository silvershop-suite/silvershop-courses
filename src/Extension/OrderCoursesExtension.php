<?php

declare(strict_types=1);

namespace SilverShop\Courses\Extension;

use Psr\Log\LoggerInterface;
use SilverShop\Courses\Model\ClassSession;
use SilverShop\Courses\Page\CourseProduct;
use SilverShop\Courses\Service\BookingConfirmationSender;
use SilverShop\Courses\Service\Waitlist;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Extension;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\ORM\DataObject;

/**
 * Applied to {@link \SilverShop\Model\Order}. When a booking is cancelled it tells the waitlist ({@link Waitlist}).
 * On payment it:
 *
 *  1. Fires the LMS integration seam — `onCourseAccessGranted($member, $courseProduct, $session, $orderItem)` — once
 *     per line with a course (with a self-paced one `$session` is null), so any bridge (a dedicated LMS, a future
 *     silvershop/courses-lms companion, Shopify-Flow-style "grant access on purchase") can enrol the buyer. This module
 *     ships no LMS; this is its single, documented content-delivery boundary.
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
        $member = $order->Member();
        $member = ($member && $member->exists()) ? $member : null;

        foreach ($this->itemsWithCourse() as $item) {
            $session = $item->hasMethod('getCourseSession') ? $item->getCourseSession() : null;
            $product = $item->Product();
            // The seam: implemented by an LMS bridge as an Order extension method; a no-op when none is installed.
            $order->extend('onCourseAccessGranted', $member, $product, $session, $item);
        }

        if ($this->hasCourseItems() && (bool) static::config()->get('send_booking_confirmation')) {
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
     * A placed order is cancelled: its seats are free again. After the save, so the seats are counted without it.
     */
    public function onAfterWrite(): void
    {
        $order = $this->getOwner();
        $status = $order->getChangedFields(['Status'], DataObject::CHANGE_VALUE)['Status'] ?? null;
        $booked = ClassSession::bookedStatuses();
        if (
            $status === null
            || !in_array($status['before'], $booked, true)
            || in_array($status['after'], $booked, true)
        ) {
            return;
        }

        foreach ($this->getCourseItems() as $item) {
            // Today's: the seats and the date can have changed since the booking.
            $session = $item->currentCourseSession();
            if ($session instanceof ClassSession) {
                Waitlist::create()->seatsFreed($session);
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

    /**
     * The order lines with a course: the bookings, and self-paced courses, which have no session to book.
     */
    private function itemsWithCourse(): ArrayList
    {
        $list = $this->getCourseItems();
        foreach ($this->getOwner()->Items() as $item) {
            if (!$list->find('ID', $item->ID) && $item->Buyable() instanceof CourseProduct) {
                $list->push($item);
            }
        }

        return $list;
    }

    /**
     * Nothing to deliver: an order with only courses doesn't need a shipping method. Asked by silvershop/shipping 3.3
     * and later.
     */
    public function updateNeedsShippingMethod(bool &$needed): void
    {
        if ($this->hasOnlyCourses()) {
            $needed = false;
        }
    }

    /**
     * Whether there are lines, and every one is a course.
     */
    public function hasOnlyCourses(): bool
    {
        $lines = $this->getOwner()->Items()->count();

        return $lines > 0 && $this->itemsWithCourse()->count() === $lines;
    }

    public function hasCourseItems(): bool
    {
        return $this->getCourseItems()->exists();
    }
}
