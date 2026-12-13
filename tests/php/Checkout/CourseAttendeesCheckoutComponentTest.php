<?php

declare(strict_types=1);

namespace SilverShop\Courses\Tests\Checkout;

use SilverShop\Courses\Checkout\CourseAttendeesCheckoutComponent;
use SilverShop\Courses\Model\Attendee;
use SilverShop\Courses\Model\ClassSession;
use SilverShop\Courses\Page\CourseProduct;
use SilverShop\Model\Order;
use SilverShop\Model\Product\OrderItem as ProductOrderItem;
use SilverShop\Model\Variation\OrderItem as VariationOrderItem;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Dev\SapphireTest;

class CourseAttendeesCheckoutComponentTest extends SapphireTest
{
    protected $usesDatabase = true;

    private function courseOrder(int $qty = 2): array
    {
        $course = CourseProduct::create();
        $course->Title = 'Pottery';
        $course->write();

        $session = ClassSession::create();
        $session->ProductID = $course->ID;
        $session->StartDateTime = '2099-11-12 19:00:00';
        $session->Price = 45;
        $session->Seats = 10;
        $session->write();

        $order = Order::create();
        $order->write();

        $item = VariationOrderItem::create();
        $item->ProductID = $course->ID;
        $item->ProductVariationID = $session->ID;
        $item->Quantity = $qty;
        $item->OrderID = $order->ID;
        $item->write();

        return [$order, $item];
    }

    public function testFieldsPerSeat(): void
    {
        [$order, $item] = $this->courseOrder(2);
        $component = new CourseAttendeesCheckoutComponent();

        $fields = $component->getFormFields($order);
        $this->assertNotNull($fields->dataFieldByName(sprintf('Attendee_%d_1_Name', $item->ID)));
        $this->assertNotNull($fields->dataFieldByName(sprintf('Attendee_%d_1_Email', $item->ID)));
        $this->assertNotNull($fields->dataFieldByName(sprintf('Attendee_%d_2_Name', $item->ID)));
        $this->assertNotNull($fields->dataFieldByName(sprintf('Attendee_%d_2_Email', $item->ID)));
    }

    public function testNoOpWithoutCourseLines(): void
    {
        $order = Order::create();
        $order->write();

        $item = ProductOrderItem::create();
        $item->Quantity = 1;
        $item->OrderID = $order->ID;
        $item->write();

        $component = new CourseAttendeesCheckoutComponent();
        $this->assertCount(0, $component->getFormFields($order)->toArray());
    }

    public function testValidateRejectsMissingData(): void
    {
        [$order, $item] = $this->courseOrder(1);
        $component = new CourseAttendeesCheckoutComponent();

        $this->expectException(ValidationException::class);
        $component->validateData($order, [
            sprintf('Attendee_%d_1_Name', $item->ID) => '',
            sprintf('Attendee_%d_1_Email', $item->ID) => '',
        ]);
    }

    public function testValidateRejectsInvalidEmail(): void
    {
        [$order, $item] = $this->courseOrder(1);
        $component = new CourseAttendeesCheckoutComponent();

        $this->expectException(ValidationException::class);
        $component->validateData($order, [
            sprintf('Attendee_%d_1_Name', $item->ID) => 'Alice',
            sprintf('Attendee_%d_1_Email', $item->ID) => 'not-an-email',
        ]);
    }

    public function testValidatePassesWithGoodData(): void
    {
        [$order, $item] = $this->courseOrder(1);
        $component = new CourseAttendeesCheckoutComponent();

        $this->assertTrue($component->validateData($order, [
            sprintf('Attendee_%d_1_Name', $item->ID) => 'Alice',
            sprintf('Attendee_%d_1_Email', $item->ID) => 'alice@example.com',
        ]));
    }

    public function testSetDataCreatesAttendees(): void
    {
        [$order, $item] = $this->courseOrder(2);
        $component = new CourseAttendeesCheckoutComponent();

        $component->setData($order, [
            sprintf('Attendee_%d_1_Name', $item->ID) => 'Alice',
            sprintf('Attendee_%d_1_Email', $item->ID) => 'alice@example.com',
            sprintf('Attendee_%d_2_Name', $item->ID) => 'Bob',
            sprintf('Attendee_%d_2_Email', $item->ID) => 'bob@example.com',
        ]);

        $attendees = Attendee::get()->filter('OrderItemID', $item->ID)->sort('Seat');
        $this->assertCount(2, $attendees);
        $this->assertSame('Alice', $attendees->first()->Name);
        $this->assertSame('Bob', $attendees->last()->Name);
    }

    public function testSetDataIsIdempotentPerSeat(): void
    {
        [$order, $item] = $this->courseOrder(1);
        $component = new CourseAttendeesCheckoutComponent();

        $component->setData($order, [sprintf('Attendee_%d_1_Name', $item->ID) => 'Alice']);
        $component->setData($order, [sprintf('Attendee_%d_1_Name', $item->ID) => 'Alice Smith']);

        $attendees = Attendee::get()->filter('OrderItemID', $item->ID);
        $this->assertCount(1, $attendees);
        $this->assertSame('Alice Smith', $attendees->first()->Name);
    }

    public function testGetDataPrefillsFromExisting(): void
    {
        [$order, $item] = $this->courseOrder(1);
        $attendee = Attendee::create();
        $attendee->OrderItemID = $item->ID;
        $attendee->Seat = 1;
        $attendee->Name = 'Alice';
        $attendee->write();

        $component = new CourseAttendeesCheckoutComponent();
        $data = $component->getData($order);
        $this->assertSame('Alice', $data[sprintf('Attendee_%d_1_Name', $item->ID)] ?? null);
    }

    /**
     * Seats can go to someone else between the cart and the checkout: the checkout says how many are left.
     */
    public function testFullSessionIsRefusedAtCheckout(): void
    {
        [$order, $item] = $this->courseOrder(2);
        $session = \SilverShop\Courses\Model\ClassSession::get()->byID($item->ProductVariationID);
        $session->Seats = 1;
        $session->write();
        $component = new CourseAttendeesCheckoutComponent();
        $data = [];
        for ($seat = 1; $seat <= 2; $seat++) {
            $data[sprintf('Attendee_%d_%d_Name', $item->ID, $seat)] = 'Person ' . $seat;
            $data[sprintf('Attendee_%d_%d_Email', $item->ID, $seat)] = 'person' . $seat . '@example.com';
        }

        try {
            $component->validateData($order, $data);
            $this->fail('A session with one seat left takes two');
        } catch (\SilverStripe\Core\Validation\ValidationException $e) {
            $this->assertStringContainsString('1 seat(s) left', $e->getMessage());
        }
    }
}
