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
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forms\CompositeField;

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
        $this->assertNotNull($fields->dataFieldByName(sprintf('Attendee-%d-1-Name', $item->ID)));
        $this->assertNotNull($fields->dataFieldByName(sprintf('Attendee-%d-1-Email', $item->ID)));
        $this->assertNotNull($fields->dataFieldByName(sprintf('Attendee-%d-2-Name', $item->ID)));
        $this->assertNotNull($fields->dataFieldByName(sprintf('Attendee-%d-2-Email', $item->ID)));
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
            sprintf('Attendee-%d-1-Name', $item->ID) => '',
            sprintf('Attendee-%d-1-Email', $item->ID) => '',
        ]);
    }

    public function testValidateRejectsInvalidEmail(): void
    {
        [$order, $item] = $this->courseOrder(1);
        $component = new CourseAttendeesCheckoutComponent();

        $this->expectException(ValidationException::class);
        $component->validateData($order, [
            sprintf('Attendee-%d-1-Name', $item->ID) => 'Alice',
            sprintf('Attendee-%d-1-Email', $item->ID) => 'not-an-email',
        ]);
    }

    public function testValidatePassesWithGoodData(): void
    {
        [$order, $item] = $this->courseOrder(1);
        $component = new CourseAttendeesCheckoutComponent();

        $this->assertTrue($component->validateData($order, [
            sprintf('Attendee-%d-1-Name', $item->ID) => 'Alice',
            sprintf('Attendee-%d-1-Email', $item->ID) => 'alice@example.com',
        ]));
    }

    public function testSetDataCreatesAttendees(): void
    {
        [$order, $item] = $this->courseOrder(2);
        $component = new CourseAttendeesCheckoutComponent();

        $component->setData($order, [
            sprintf('Attendee-%d-1-Name', $item->ID) => 'Alice',
            sprintf('Attendee-%d-1-Email', $item->ID) => 'alice@example.com',
            sprintf('Attendee-%d-2-Name', $item->ID) => 'Bob',
            sprintf('Attendee-%d-2-Email', $item->ID) => 'bob@example.com',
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

        $component->setData($order, [sprintf('Attendee-%d-1-Name', $item->ID) => 'Alice']);
        $component->setData($order, [sprintf('Attendee-%d-1-Name', $item->ID) => 'Alice Smith']);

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
        $this->assertSame('Alice', $data[sprintf('Attendee-%d-1-Name', $item->ID)] ?? null);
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
            $data[sprintf('Attendee-%d-%d-Name', $item->ID, $seat)] = 'Person ' . $seat;
            $data[sprintf('Attendee-%d-%d-Email', $item->ID, $seat)] = 'person' . $seat . '@example.com';
        }

        try {
            $component->validateData($order, $data);
            $this->fail('A session with one seat left takes two');
        } catch (\SilverStripe\Core\Validation\ValidationException $e) {
            $this->assertStringContainsString('1 seat(s) left', $e->getMessage());
        }
    }

    public function testEverySeatIsAFieldsetInOneBlock(): void
    {
        [$order, $item] = $this->courseOrder(2);

        $fields = (new CourseAttendeesCheckoutComponent())->getFormFields($order);

        $this->assertCount(1, $fields, 'one block, so a layout that sorts fields keeps it together');
        $block = $fields->first();
        $this->assertInstanceOf(CompositeField::class, $block);
        $this->assertSame(CourseAttendeesCheckoutComponent::BLOCK, $block->getName());
        $seats = array_values(array_filter(
            $block->getChildren()->toArray(),
            static fn ($field): bool => $field instanceof CompositeField
        ));
        $this->assertCount(2, $seats);
        $this->assertSame('fieldset', $seats[0]->getTag());
        $this->assertStringContainsString('12 Nov 2099', $seats[0]->getLegend(), 'the session');
        $this->assertStringContainsString('attendee 1 of 2', $seats[0]->getLegend());
        $this->assertNotNull($seats[1]->getChildren()->dataFieldByName(sprintf('Attendee-%d-2-Email', $item->ID)));
    }

    public function testRequiredFieldsFollowTheConfig(): void
    {
        [$order, $item] = $this->courseOrder(2);
        $component = new CourseAttendeesCheckoutComponent();

        $this->assertSame([
            sprintf('Attendee-%d-1-Name', $item->ID),
            sprintf('Attendee-%d-1-Email', $item->ID),
            sprintf('Attendee-%d-2-Name', $item->ID),
            sprintf('Attendee-%d-2-Email', $item->ID),
        ], $component->getRequiredFields($order));

        Config::modify()->set(CourseAttendeesCheckoutComponent::class, 'require_email', false);
        $this->assertSame([
            sprintf('Attendee-%d-1-Name', $item->ID),
            sprintf('Attendee-%d-2-Name', $item->ID),
        ], $component->getRequiredFields($order));

        $field = $component->getFormFields($order)->dataFieldByName(sprintf('Attendee-%d-2-Name', $item->ID));
        $this->assertNotNull($field);
        $message = (string) $field->getCustomValidationMessage();
        $this->assertStringContainsString('attendee 2 of Thu 12 Nov 2099', $message, 'names the seat');
    }

    public function testEachErrorIsAboutItsField(): void
    {
        [$order, $item] = $this->courseOrder(2);
        $component = new CourseAttendeesCheckoutComponent();

        try {
            $component->validateData($order, [
                sprintf('Attendee-%d-1-Name', $item->ID) => '',
                sprintf('Attendee-%d-1-Email', $item->ID) => 'alice@example.com',
                sprintf('Attendee-%d-2-Name', $item->ID) => 'Bob',
                sprintf('Attendee-%d-2-Email', $item->ID) => 'not-an-email',
            ]);
            $this->fail('a missing name and a wrong email are refused');
        } catch (ValidationException $e) {
            $messages = $e->getResult()->getMessages();
            $this->assertSame([
                sprintf('Attendee-%d-1-Name', $item->ID),
                sprintf('Attendee-%d-2-Email', $item->ID),
            ], array_column($messages, 'fieldName'));
            $this->assertStringContainsString('name for attendee 1 of Thu 12 Nov 2099', $messages[0]['message']);
            $this->assertStringContainsString('valid email for attendee 2 of Thu 12 Nov 2099', $messages[1]['message']);
        }
    }

    public function testGetDataHasEverySeat(): void
    {
        [$order, $item] = $this->courseOrder(2);
        $component = new CourseAttendeesCheckoutComponent();
        $component->setData($order, [
            sprintf('Attendee-%d-1-Name', $item->ID) => 'Alice',
            sprintf('Attendee-%d-1-Email', $item->ID) => 'alice@example.com',
        ]);

        $this->assertSame([
            sprintf('Attendee-%d-1-Name', $item->ID) => 'Alice',
            sprintf('Attendee-%d-1-Email', $item->ID) => 'alice@example.com',
            sprintf('Attendee-%d-2-Name', $item->ID) => '',
            sprintf('Attendee-%d-2-Email', $item->ID) => '',
        ], $component->getData($order));
    }

    public function testASeatTheCartNoLongerHasLosesItsAttendee(): void
    {
        [$order, $item] = $this->courseOrder(2);
        $component = new CourseAttendeesCheckoutComponent();
        $component->setData($order, [
            sprintf('Attendee-%d-1-Name', $item->ID) => 'Alice',
            sprintf('Attendee-%d-2-Name', $item->ID) => 'Bob',
        ]);

        $item->Quantity = 1;
        $item->write();
        $component->setData($order, [sprintf('Attendee-%d-1-Name', $item->ID) => 'Alice']);

        $this->assertSame(['Alice'], Attendee::get()->filter('OrderItemID', $item->ID)->column('Name'));
    }

    public function testIsCompleteWhenEverySeatHasSomeone(): void
    {
        [$order, $item] = $this->courseOrder(1);
        $component = new CourseAttendeesCheckoutComponent();
        $this->assertFalse($component->isComplete($order));

        $component->setData($order, [
            sprintf('Attendee-%d-1-Name', $item->ID) => 'Alice',
            sprintf('Attendee-%d-1-Email', $item->ID) => 'alice@example.com',
        ]);
        $this->assertTrue($component->isComplete($order));

        $item->Quantity = 2;
        $item->write();
        $this->assertFalse($component->isComplete($order), 'a seat added in the cart');
    }
}
