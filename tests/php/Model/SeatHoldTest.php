<?php

declare(strict_types=1);

namespace SilverShop\Courses\Tests\Model;

use SilverShop\Courses\Extension\OrderCoursesExtension;
use SilverShop\Courses\Model\ClassSession;
use SilverShop\Courses\Page\CourseProduct;
use SilverShop\Courses\Service\SeatLock;
use SilverShop\Model\Order;
use SilverShop\Model\Variation\OrderItem;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Omnipay\Model\Payment;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDatetime;

/**
 * The last seat can't be taken twice: while a customer pays, the seats of the cart are held.
 */
class SeatHoldTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        DBDatetime::set_mock_now('2030-01-01 12:00:00');
        OrderCoursesExtension::config()->set('seat_hold_minutes', 15);
    }

    protected function tearDown(): void
    {
        DBDatetime::clear_mock_now();
        parent::tearDown();
    }

    private function session(int $seats): ClassSession
    {
        $course = CourseProduct::create(['Title' => 'Pottery']);
        $course->write();
        $session = ClassSession::create([
            'ProductID' => $course->ID,
            'StartDateTime' => '2099-01-01 10:00:00',
            'Price' => 45,
            'Seats' => $seats,
        ]);
        $session->write();

        return $session;
    }

    private function cart(ClassSession $session, int $quantity, string $status = 'Cart'): Order
    {
        $order = Order::create();
        $order->write();
        OrderItem::create([
            'ProductID' => $session->ProductID,
            'ProductVariationID' => $session->ID,
            'Quantity' => $quantity,
            'OrderID' => $order->ID,
        ])->write();
        DB::prepared_query('UPDATE "SilverShop_Order" SET "Status" = ? WHERE "ID" = ?', [$status, $order->ID]);

        return Order::get()->byID($order->ID);
    }

    private function pay(Order $order): void
    {
        $payment = Payment::create();
        $payment->Gateway = 'Mollie';
        $payment->setField('OrderID', $order->ID);
        $payment->write();
    }

    public function testAPaymentHoldsTheSeatsOfTheCart(): void
    {
        $session = $this->session(3);
        $cart = $this->cart($session, 2);
        $this->assertSame(0, $session->bookedSeats(), 'a cart alone holds nothing');

        $this->pay($cart);
        $this->assertSame('2030-01-01 12:15:00', Order::get()->byID($cart->ID)->CourseSeatsHeldUntil);
        $this->assertSame(2, $session->bookedSeats(), 'held while paying');
        $this->assertSame(1, $session->seatsLeft());
        $this->assertFalse($session->canPurchase(null, 2), 'someone else can\'t take them');
        $this->assertSame(0, $session->bookedSeats($cart->ID), 'not against its own cart');
    }

    public function testAHoldRunsOut(): void
    {
        $session = $this->session(3);
        $this->pay($this->cart($session, 3));
        $this->assertSame(0, $session->seatsLeft());

        DBDatetime::set_mock_now('2030-01-01 12:15:01');
        $this->assertSame(3, $session->seatsLeft());
    }

    public function testHeldSeatsAreNotBookingsForTheMinimum(): void
    {
        $session = $this->session(10);
        $session->MinSeats = 2;
        $session->write();
        $this->pay($this->cart($session, 2));

        $this->assertSame(0, $session->placedSeats());
        $this->assertFalse($session->getGoesAhead());
        $this->assertSame('0 of 10', $session->getBookedLabel());
    }

    public function testOnlyACartWithCoursesIsHeld(): void
    {
        $session = $this->session(3);
        $placed = $this->cart($session, 1, 'Unpaid');
        $this->pay($placed);
        $this->assertEmpty(Order::get()->byID($placed->ID)->CourseSeatsHeldUntil, 'placed orders count anyway');

        $empty = Order::create();
        $empty->write();
        $this->pay($empty);
        $this->assertEmpty(Order::get()->byID($empty->ID)->CourseSeatsHeldUntil, 'no courses in it');

        OrderCoursesExtension::config()->set('seat_hold_minutes', 0);
        $cart = $this->cart($session, 1);
        $this->pay($cart);
        $this->assertEmpty(Order::get()->byID($cart->ID)->CourseSeatsHeldUntil, 'switched off');
    }

    /**
     * SQLite can't lock: nothing waits, nothing breaks.
     */
    public function testWithoutLocksNothingWaits(): void
    {
        $session = $this->session(3);
        SeatLock::lock([$session->ID, $session->ID, 0]);
        SeatLock::releaseAll();
        $this->assertSame(3, $session->seatsLeft());
    }
}
