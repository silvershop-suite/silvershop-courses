<?php

declare(strict_types=1);

namespace SilverShop\Courses\Tests\Extension;

use SilverShop\Courses\Extension\OrderCoursesExtension;
use SilverShop\Courses\Extension\PayOnTheDayExtension;
use SilverShop\Courses\Model\Attendee;
use SilverShop\Courses\Model\ClassSession;
use SilverShop\Courses\Page\CourseProduct;
use SilverShop\Model\Order;
use SilverShop\Model\Product\OrderItem as ProductOrderItem;
use SilverShop\Model\Variation\OrderItem;
use SilverShop\Page\Product;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\Omnipay\Model\Payment;

/**
 * The booking email goes once: when a booking paid on the day is placed, or else when the order is paid. And paying on
 * the day is only for a cart with nothing but courses.
 */
class BookingEmailTest extends SapphireTest
{
    protected $usesDatabase = true;

    private const BOOKER = 'booker@example.com';

    protected function setUp(): void
    {
        parent::setUp();
        Order::config()->set('send_receipt', false);
        OrderCoursesExtension::config()->set('send_booking_confirmation', true);
        OrderCoursesExtension::config()->set('pay_on_the_day', true);
    }

    private function booking(?string $gateway = null): Order
    {
        $course = CourseProduct::create(['Title' => 'Pottery']);
        $course->write();
        $session = ClassSession::create([
            'ProductID' => $course->ID,
            'StartDateTime' => '2099-01-01 10:00:00',
            'Price' => 45,
            'Seats' => 10,
        ]);
        $session->write();

        $order = Order::create(['Email' => self::BOOKER]);
        $order->write();
        OrderItem::create([
            'ProductID' => $course->ID,
            'ProductVariationID' => $session->ID,
            'Quantity' => 2,
            'OrderID' => $order->ID,
        ])->write();

        if ($gateway !== null) {
            $payment = Payment::create();
            $payment->Gateway = $gateway;
            $payment->setField('OrderID', $order->ID);
            $payment->write();
        }

        return Order::get()->byID($order->ID);
    }

    public function testPaidOnTheDayItGoesWhenPlacedAndNotAgainWhenPaid(): void
    {
        $order = $this->booking(OrderCoursesExtension::PAY_ON_THE_DAY);
        $this->assertTrue($order->getPaysOnTheDay());

        $order->extend('onPlaceOrder');
        $this->assertEmailSent(self::BOOKER);
        $this->assertNotEmpty(Order::get()->byID($order->ID)->CourseBookingEmailSent);

        $this->clearEmails();
        $order = Order::get()->byID($order->ID);
        $order->extend('onPaid');
        $this->assertNull($this->findEmail(self::BOOKER), 'not a second time when staff mark it as paid');
    }

    public function testPaidOnlineItGoesWhenPaidOnce(): void
    {
        $order = $this->booking('Mollie');
        $this->assertFalse($order->getPaysOnTheDay());

        $order->extend('onPlaceOrder');
        $this->assertNull($this->findEmail(self::BOOKER), 'not before the payment is in');

        $order->extend('onPaid');
        $this->assertEmailSent(self::BOOKER);

        $this->clearEmails();
        $order = Order::get()->byID($order->ID);
        $order->extend('onPaid');
        $this->assertNull($this->findEmail(self::BOOKER), 'once');
    }

    public function testTheEmailSaysPayOnTheDay(): void
    {
        $this->booking(OrderCoursesExtension::PAY_ON_THE_DAY)->extend('onPlaceOrder');
        $email = $this->findEmail(self::BOOKER);
        $this->assertNotNull($email);
        $this->assertStringContainsString('You pay on the day.', (string) $email['Content']);
    }

    public function testOffTheBookingEmailNeverGoes(): void
    {
        OrderCoursesExtension::config()->set('send_booking_confirmation', false);
        $order = $this->booking(OrderCoursesExtension::PAY_ON_THE_DAY);
        $order->extend('onPlaceOrder');
        $order->extend('onPaid');
        $this->assertNull($this->findEmail(self::BOOKER));
    }

    public function testPayOnTheDayOnlyForOnlyCourses(): void
    {
        $order = $this->booking();
        $this->assertTrue(PayOnTheDayExtension::offeredFor($order));

        OrderCoursesExtension::config()->set('pay_on_the_day', false);
        $this->assertFalse(PayOnTheDayExtension::offeredFor($order), 'switched off');
        OrderCoursesExtension::config()->set('pay_on_the_day', true);

        $product = Product::create(['Title' => 'Mug', 'BasePrice' => 10]);
        $product->write();
        ProductOrderItem::create(['ProductID' => $product->ID, 'Quantity' => 1, 'OrderID' => $order->ID])->write();
        $this->assertFalse(PayOnTheDayExtension::offeredFor(Order::get()->byID($order->ID)), 'with a mug in the cart');
        $this->assertFalse(PayOnTheDayExtension::offeredFor(null));
    }

    public function testTheAttendeesAreLineDetailsForTheOrderScreen(): void
    {
        $item = $this->booking()->Items()->first();
        Attendee::create(['OrderItemID' => $item->ID, 'Seat' => 2, 'Name' => 'Bram', 'Email' => 'bram@example.com'])
            ->write();
        Attendee::create(['OrderItemID' => $item->ID, 'Seat' => 1, 'Name' => 'Anna'])->write();

        $details = ArrayList::create();
        $item->extend('updateOrderAdminLineDetails', $details);

        $this->assertSame(['Attendee 1', 'Attendee 2'], $details->column('Label'));
        $this->assertSame(['Anna', 'Bram <bram@example.com>'], $details->column('Value'));
    }
}
