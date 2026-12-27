<?php

declare(strict_types=1);

namespace SilverShop\Courses\Extension;

use Psr\Log\LoggerInterface;
use SilverShop\Cart\CartItemModificationContext;
use SilverShop\Cart\CartItemModificationOutcome;
use SilverShop\Courses\Model\ClassSession;
use SilverShop\Courses\Page\CourseProduct;
use SilverShop\Courses\Service\BookingConfirmationSender;
use SilverShop\Courses\Service\Waitlist;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Extension;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\ORM\Queries\SQLUpdate;

/**
 * Applied to {@link \SilverShop\Model\Order}. When a booking is cancelled it tells the waitlist ({@link Waitlist}).
 * On payment it:
 *
 *  1. Fires the LMS integration seam — `onCourseAccessGranted($member, $courseProduct, $session, $orderItem)` — once
 *     per line with a course (with a self-paced one `$session` is null), so a bridge to an LMS can enrol the buyer. This
 *     module ships no LMS; this is its single, documented content-delivery boundary.
 *  2. Sends the booking-confirmation email with the .ics calendar invite (config-gated). There are no reminders.
 *
 * A booking the customer pays on the day ({@see $pay_on_the_day}) gets that email when it is placed instead. Either way
 * it goes once: marking the order as paid later doesn't send it again.
 *
 * While the customer pays, the seats of the cart are held ({@see $seat_hold_minutes}), so nobody else can take them; a
 * payment that comes back within that time finds them still free.
 *
 * @property ?string $CourseBookingEmailSent
 * @property ?string $CourseSeatsHeldUntil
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
     * Let the customer choose to pay on the day, for a cart with nothing but courses: the payment method
     * {@see self::PAY_ON_THE_DAY} (omnipay's Manual gateway, so `omnipay/manual` must be installed). The booking is
     * placed unpaid and holds its seats; staff mark it as paid when the money is in.
     */
    private static bool $pay_on_the_day = false;

    /**
     * The payment method for paying on the day, as it is stored on the payment. Its label: `Gateway.PayOnTheDay`.
     */
    public const PAY_ON_THE_DAY = 'PayOnTheDay';

    /**
     * How long the seats of a cart stay held once its payment has started, in minutes. 0: not held.
     */
    private static int $seat_hold_minutes = 15;

    private static array $db = [
        'CourseBookingEmailSent' => 'Datetime',
        'CourseSeatsHeldUntil' => 'Datetime',
    ];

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

        $this->sendBookingConfirmation();
    }

    /**
     * Placed to pay on the day: the booking is confirmed now, not when the money is in.
     */
    public function onPlaceOrder(): void
    {
        if ($this->getPaysOnTheDay()) {
            $this->sendBookingConfirmation();
        }
    }

    /**
     * Whether the customer chose to pay on the day (the latest payment is {@see self::PAY_ON_THE_DAY}).
     */
    public function getPaysOnTheDay(): bool
    {
        $payment = $this->getOwner()->Payments()->sort('ID', 'DESC')->first();

        return $payment && (string) $payment->Gateway === self::PAY_ON_THE_DAY;
    }

    /**
     * Hold the seats of this cart from now on ({@see $seat_hold_minutes}): its payment has started. Called when a
     * payment is written for the order ({@see PaymentSeatHoldExtension}).
     */
    public function holdCourseSeats(): void
    {
        $order = $this->getOwner();
        $minutes = (int) static::config()->get('seat_hold_minutes');
        if ($minutes < 1 || !$order->IsCart() || !$this->hasCourseItems()) {
            return;
        }

        $until = date('Y-m-d H:i:s', DBDatetime::now()->getTimestamp() + $minutes * 60);
        $table = DataObject::getSchema()->tableForField($order::class, 'CourseSeatsHeldUntil');
        SQLUpdate::create('"' . $table . '"', ['"CourseSeatsHeldUntil"' => $until], ['"ID"' => $order->ID])->execute();
        $order->setField('CourseSeatsHeldUntil', $until);
    }

    /**
     * Send the booking email, once per order. A failure is logged and never thrown: it must not roll back a payment
     * or the placing of an order.
     */
    private function sendBookingConfirmation(): void
    {
        $order = $this->getOwner();
        if (
            !$this->hasCourseItems()
            || !(bool) static::config()->get('send_booking_confirmation')
            || $order->getField('CourseBookingEmailSent')
        ) {
            return;
        }

        try {
            if (!Injector::inst()->get(BookingConfirmationSender::class)->send($order)) {
                return;
            }
            // Straight to the database: this runs inside core's placing and paying, which write the order themselves.
            $now = DBDatetime::now()->getValue();
            $table = DataObject::getSchema()->tableForField($order::class, 'CourseBookingEmailSent');
            SQLUpdate::create('"' . $table . '"', ['"CourseBookingEmailSent"' => $now], ['"ID"' => $order->ID])
                ->execute();
            $order->setField('CourseBookingEmailSent', $now);
        } catch (\Throwable $e) {
            Injector::inst()->get(LoggerInterface::class)->error(
                sprintf('Courses, order %d: the booking confirmation could not be sent', $order->ID),
                ['exception' => $e]
            );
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
     * A date that is full, has passed, or has fewer seats left than asked: the cart says so, on the course page and in
     * the cart, instead of core's "This Session cannot be purchased". A module that already refused it has the last
     * word.
     */
    public function updateCartItemModification(
        CartItemModificationContext $context,
        CartItemModificationOutcome $outcome
    ): void {
        $session = $context->buyable;
        if (
            $outcome->abort
            || $context->operation === CartItemModificationContext::OP_REMOVE
            || !$session instanceof ClassSession
        ) {
            return;
        }

        $message = $session->refusal($outcome->lineQuantityAfter ?? $context->proposedLineTotalQuantity);
        if ($message !== null) {
            $outcome->abort = true;
            $outcome->message = $message;
            $outcome->messageType = 'bad';
        }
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
