<?php

declare(strict_types=1);

namespace SilverShop\Courses\Tests\Extension;

use SilverShop\Checkout\CheckoutComponentConfig;
use SilverShop\Checkout\Component\CustomerDetails;
use SilverShop\Checkout\Component\Notes;
use SilverShop\Checkout\Component\ShippingAddress;
use SilverShop\Checkout\Component\Terms;
use SilverShop\Courses\Checkout\CourseAttendeesCheckoutComponent;
use SilverShop\Courses\Extension\SteppedCheckoutExtension;
use SilverShop\Courses\Model\ClassSession;
use SilverShop\Courses\Page\CourseProduct;
use SilverShop\Forms\CheckoutForm;
use SilverShop\Model\Order;
use SilverShop\Model\Variation\OrderItem as VariationOrderItem;
use SilverShop\Page\CheckoutPage;
use SilverShop\Page\CheckoutPageController;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\Session;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forms\Validation\RequiredFieldsValidator;
use SilverStripe\Model\ArrayData;

/**
 * Where the stepped checkout asks for the attendees: the contact details step, else the delivery address step, else the
 * last step; the summary sends the customer back while a seat has nobody.
 */
class SteppedCheckoutExtensionTest extends SapphireTest
{
    protected $usesDatabase = true;

    private const NS = 'SilverShop-Courses-Checkout-CourseAttendeesCheckoutComponent_';

    private CheckoutPageController $controller;

    private Order $order;

    private VariationOrderItem $item;

    private ClassSession $session;

    protected function setUp(): void
    {
        parent::setUp();
        $course = CourseProduct::create(['Title' => 'Pottery']);
        $course->write();
        $this->session = ClassSession::create();
        $this->session->ProductID = $course->ID;
        $this->session->StartDateTime = '2099-11-12 19:00:00';
        $this->session->Price = 45;
        $this->session->Seats = 10;
        $this->session->write();

        $this->order = Order::create(['Status' => 'Cart']);
        $this->order->write();
        $this->item = VariationOrderItem::create();
        $this->item->ProductID = $course->ID;
        $this->item->ProductVariationID = $this->session->ID;
        $this->item->Quantity = 2;
        $this->item->OrderID = $this->order->ID;
        $this->item->write();

        $request = new HTTPRequest('GET', '/checkout');
        $request->setSession(new Session([]));
        $this->controller = CheckoutPageController::create();
        $this->controller->setRequest($request);
    }

    public function testAutoAsksOnTheContactStep(): void
    {
        $this->steps(['membership', 'contactdetails', 'shippingaddress', 'summary']);

        $form = $this->contactForm();
        $name = self::NS . sprintf('Attendee-%d-2-Name', $this->item->ID);
        $this->assertNotNull($form->Fields()->dataFieldByName($name));
        $validator = $form->getValidator();
        $this->assertInstanceOf(RequiredFieldsValidator::class, $validator);
        $this->assertTrue($validator->fieldIsRequired($name), 'required, so the input says so');
        $this->assertTrue($validator->fieldIsRequired(self::NS . sprintf('Attendee-%d-2-Email', $this->item->ID)));

        $this->assertNull($this->addressForm()->Fields()->dataFieldByName($name), 'asked once');
        $this->assertNull($this->confirmationConfig()->getComponentByType(CourseAttendeesCheckoutComponent::class));
    }

    public function testWithoutAContactStepTheAddressStepAsks(): void
    {
        $this->steps(['shippingaddress', 'summary']);

        $name = self::NS . sprintf('Attendee-%d-1-Name', $this->item->ID);
        $this->assertNotNull($this->addressForm()->Fields()->dataFieldByName($name));
        $this->assertNull($this->confirmationConfig()->getComponentByType(CourseAttendeesCheckoutComponent::class));
    }

    public function testWithNeitherTheLastStepAsksBeforeTheNotes(): void
    {
        $this->steps(['summary']);

        $classes = [];
        foreach ($this->confirmationConfig()->getComponents() as $component) {
            $classes[] = get_class($component);
        }
        $this->assertSame([CourseAttendeesCheckoutComponent::class, Notes::class, Terms::class], $classes);
    }

    public function testAStepTheCheckoutLacksMeansTheLastStep(): void
    {
        $this->steps(['shippingaddress', 'summary']);
        Config::modify()->set(SteppedCheckoutExtension::class, 'step', 'contactdetails');

        $this->assertNotNull($this->confirmationConfig()->getComponentByType(CourseAttendeesCheckoutComponent::class));
    }

    public function testNoStepLeavesTheCheckoutAlone(): void
    {
        $this->steps(['contactdetails', 'shippingaddress', 'summary']);
        Config::modify()->set(SteppedCheckoutExtension::class, 'step', '');

        $contact = $this->contactForm()->getConfig();
        $this->assertNull($contact->getComponentByType(CourseAttendeesCheckoutComponent::class));
        $this->assertNull($this->confirmationConfig()->getComponentByType(CourseAttendeesCheckoutComponent::class));
        $this->assertNull($this->firstIncompleteStep(null));
    }

    public function testACartWithoutCoursesIsLeftAlone(): void
    {
        $this->steps(['contactdetails', 'summary']);
        $this->item->delete();

        $this->assertCount(1, $this->contactForm()->getConfig()->getComponents(), 'only the contact details');
    }

    public function testTheStepSavesAndRefusesASessionThatFilledUp(): void
    {
        $this->steps(['contactdetails', 'summary']);
        $form = $this->contactForm();
        $data = [];
        foreach ([1 => 'Alice', 2 => 'Bob'] as $seat => $name) {
            $data[self::NS . sprintf('Attendee-%d-%d-Name', $this->item->ID, $seat)] = $name;
            $email = self::NS . sprintf('Attendee-%d-%d-Email', $this->item->ID, $seat);
            $data[$email] = strtolower($name) . '@example.com';
        }
        $form->loadDataFrom($data + [
            'SilverShop-Checkout-Component-CustomerDetails_FirstName' => 'Mila',
            'SilverShop-Checkout-Component-CustomerDetails_Surname' => 'Jansen',
            'SilverShop-Checkout-Component-CustomerDetails_Email' => 'mila@example.com',
        ]);
        $this->assertTrue($form->getValidator()->validate()->isValid());

        // as core saves the step: with the form's own config
        $form->getConfig()->setData($form->getData());
        $this->assertSame(['Alice', 'Bob'], $this->item->Attendees()->sort('Seat')->column('Name'));

        $this->session->Seats = 1;
        $this->session->write();
        $result = $form->getValidator()->validate();
        $this->assertFalse($result->isValid(), 'the seat check runs with the step');
        $messages = implode(' ', array_column($result->getMessages(), 'message'));
        $this->assertStringContainsString('1 seat(s) left', $messages);
    }

    public function testTheSummarySendsBackWhileASeatHasNobody(): void
    {
        $this->steps(['contactdetails', 'shippingaddress', 'summary']);

        $this->assertSame('contactdetails', $this->firstIncompleteStep(null));
        $this->assertSame('contactdetails', $this->firstIncompleteStep('shippingaddress'), 'the earlier step first');

        CourseAttendeesCheckoutComponent::create()->setData($this->order, [
            sprintf('Attendee-%d-1-Name', $this->item->ID) => 'Alice',
            sprintf('Attendee-%d-1-Email', $this->item->ID) => 'alice@example.com',
            sprintf('Attendee-%d-2-Name', $this->item->ID) => 'Bob',
            sprintf('Attendee-%d-2-Email', $this->item->ID) => 'bob@example.com',
        ]);
        $this->assertNull($this->firstIncompleteStep(null), 'every seat has someone');
        $this->assertSame('shippingaddress', $this->firstIncompleteStep('shippingaddress'));

        $this->item->Quantity = 3;
        $this->item->write();
        $this->assertSame('contactdetails', $this->firstIncompleteStep(null), 'a seat was added in the cart');
    }

    public function testTheSummaryDoesNotSendBackWhenItAsksItself(): void
    {
        $this->steps(['shippingaddress', 'summary']);
        Config::modify()->set(SteppedCheckoutExtension::class, 'step', 'summary');

        $this->assertNull($this->firstIncompleteStep(null));
    }

    /**
     * @param array<int, string> $steps
     */
    private function steps(array $steps): void
    {
        Config::modify()->set(CheckoutPage::class, 'steps', array_fill_keys($steps, 'unused'));
    }

    private function contactForm(): CheckoutForm
    {
        $config = CheckoutComponentConfig::create($this->order);
        $config->addComponent(CustomerDetails::create());
        $form = CheckoutForm::create($this->controller, 'ContactDetailsForm', $config);
        $this->controller->extend('updateContactDetailsForm', $form);

        return $form;
    }

    private function addressForm(): CheckoutForm
    {
        $config = CheckoutComponentConfig::create($this->order);
        $config->addComponent(ShippingAddress::create());
        $form = CheckoutForm::create($this->controller, 'ShippingAddressForm', $config);
        $this->controller->extend('updateShippingAddressForm', $form);

        return $form;
    }

    /**
     * The summary's confirmation config, as core builds it before the form.
     */
    private function confirmationConfig(): CheckoutComponentConfig
    {
        $config = CheckoutComponentConfig::create($this->order, false);
        $config->addComponent(Notes::create());
        $config->addComponent(Terms::create());
        $this->controller->extend('updateConfirmationComponentConfig', $config);

        return $config;
    }

    /**
     * The step the summary sends the customer to, after core found $core.
     */
    private function firstIncompleteStep(?string $core): ?string
    {
        $result = ArrayData::create(['Step' => $core]);
        $steps = (array) CheckoutPage::config()->get('steps');
        $this->controller->extend('updateFirstIncompleteCheckoutStep', $result, $this->order, $steps);

        return $result->getField('Step');
    }
}
