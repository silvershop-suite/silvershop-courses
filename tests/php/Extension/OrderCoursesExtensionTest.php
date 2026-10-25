<?php

declare(strict_types=1);

namespace SilverShop\Courses\Tests\Extension;

use SilverShop\Courses\Extension\OrderCoursesExtension;
use SilverShop\Courses\Model\ClassSession;
use SilverShop\Courses\Page\CourseProduct;
use SilverShop\Model\Order;
use SilverShop\Model\Product\OrderItem as ProductOrderItem;
use SilverShop\Model\Variation\OrderItem as VariationOrderItem;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Extension;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Dev\TestOnly;

/**
 * Captures calls to the LMS access-granted seam so the test can assert it fired.
 *
 * @extends Extension<Order>
 */
class CourseSeamSpy extends Extension implements TestOnly
{
    /** @var array<int, int> */
    public static array $granted = [];

    public function onCourseAccessGranted($member, $product, $session, $item): void
    {
        self::$granted[] = ($item && $item->exists()) ? (int) $item->ID : 0;
    }
}

class OrderCoursesExtensionTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static $required_extensions = [
        Order::class => [CourseSeamSpy::class],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        CourseSeamSpy::$granted = [];
        // Keep the test to the seam; the email path is covered by not sending without a recipient anyway.
        Config::modify()->set(OrderCoursesExtension::class, 'send_booking_confirmation', false);
    }

    private function courseOrder(): array
    {
        $course = CourseProduct::create();
        $course->Title = 'Pottery';
        $course->write();

        $session = ClassSession::create();
        $session->ProductID = $course->ID;
        $session->StartDateTime = '2099-11-12 19:00:00';
        $session->Price = 45;
        $session->write();

        $order = Order::create();
        $order->write();

        $item = VariationOrderItem::create();
        $item->ProductID = $course->ID;
        $item->ProductVariationID = $session->ID;
        $item->Quantity = 1;
        $item->OrderID = $order->ID;
        $item->write();

        return [$order, $item];
    }

    public function testGetCourseItems(): void
    {
        [$order, $item] = $this->courseOrder();

        $plain = ProductOrderItem::create();
        $plain->Quantity = 1;
        $plain->OrderID = $order->ID;
        $plain->write();

        $this->assertTrue($order->hasCourseItems());
        $this->assertCount(1, $order->getCourseItems());
        $this->assertSame((int) $item->ID, (int) $order->getCourseItems()->first()->ID);
    }

    public function testNoCourseItemsOnPlainOrder(): void
    {
        $order = Order::create();
        $order->write();
        $plain = ProductOrderItem::create();
        $plain->Quantity = 1;
        $plain->OrderID = $order->ID;
        $plain->write();

        $this->assertFalse($order->hasCourseItems());
    }

    public function testOnPaidFiresAccessGrantedSeam(): void
    {
        [$order, $item] = $this->courseOrder();

        $order->extend('onPaid');

        $this->assertSame([(int) $item->ID], CourseSeamSpy::$granted);
    }

    public function testOnPaidDoesNothingWithoutCourseLines(): void
    {
        $order = Order::create();
        $order->write();

        $order->extend('onPaid');

        $this->assertSame([], CourseSeamSpy::$granted);
    }
}
