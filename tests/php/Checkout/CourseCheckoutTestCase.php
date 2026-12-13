<?php

declare(strict_types=1);

namespace SilverShop\Courses\Tests\Checkout;

use SilverShop\Cart\ShoppingCart;
use SilverShop\Checkout\CheckoutConfig;
use SilverShop\Courses\Model\Attendee;
use SilverShop\Courses\Model\ClassSession;
use SilverShop\Courses\Page\CourseProduct;
use SilverShop\Extension\ShopConfigExtension;
use SilverShop\Model\Address;
use SilverShop\Model\Order;
use SilverShop\Model\OrderItem;
use SilverShop\Page\CheckoutPage;
use SilverShop\Page\Product;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Control\Email\Email;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Validation\ValidationResult;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\Omnipay\GatewayInfo;
use SilverStripe\Omnipay\Model\Payment;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\Security\Member;
use SilverStripe\SiteConfig\SiteConfig;
use SilverStripe\View\SSViewer;

/**
 * A shop with core's checkout page and a free course (so an order is placed without a payment gateway), one manual
 * gateway, no shipping.
 */
abstract class CourseCheckoutTestCase extends FunctionalTest
{
    protected $usesDatabase = true;

    // OrderProcessor::placeOrder() runs its own transaction
    protected $usesTransactions = false;

    protected $autoFollowRedirection = false;

    /**
     * The namespace of the attendee fields in a namespaced form (one-page, contact details, delivery address).
     */
    public const NS = 'SilverShop-Courses-Checkout-CourseAttendeesCheckoutComponent_';

    protected CheckoutPage $checkoutPage;

    protected function setUp(): void
    {
        parent::setUp();
        // a guest unless a test logs in (SapphireTest logs in as an administrator)
        $this->logOut();
        DBDatetime::set_mock_now('2026-12-13 12:00:00');
        Config::modify()->set(Order::class, 'log_status', []);
        Config::modify()->set(Order::class, 'modifiers', []);
        Config::modify()->set(Order::class, 'allow_zero_order_total', true);
        Config::modify()->set(Product::class, 'allow_zero_price', true);
        Config::modify()->set(Product::class, 'global_allow_purchase', true);
        Config::modify()->set(CheckoutConfig::class, 'member_creation_enabled', false);
        Config::modify()->set(Payment::class, 'allowed_gateways', ['Manual']);
        Config::modify()->merge(GatewayInfo::class, 'Manual', ['is_offsite' => false]);
        Config::modify()->set(Email::class, 'admin_email', 'shop@example.com');
        Config::modify()->set(ShopConfigExtension::class, 'email_from', 'shop@example.com');
        // a page around core's checkout layout
        SSViewer::set_themes(['/tests/php/themes/coursetest', SSViewer::DEFAULT_THEME]);
        ShoppingCart::singleton()->clear();

        $this->checkoutPage = CheckoutPage::create();
        $this->checkoutPage->Title = 'Checkout';
        $this->checkoutPage->URLSegment = 'checkout';
        $this->checkoutPage->write();
        $this->checkoutPage->publishSingle();
        $this->terms();
    }

    protected function tearDown(): void
    {
        ShoppingCart::singleton()->clear();
        DBDatetime::clear_mock_now();
        parent::tearDown();
    }

    /**
     * A free course with one upcoming session of ten seats.
     */
    protected function classSession(int $seats = 10, string $start = '2027-01-20 19:00:00'): ClassSession
    {
        $course = CourseProduct::create();
        $course->Title = 'Pottery';
        $course->BasePrice = 0;
        $course->write();
        $course->publishSingle();

        $session = ClassSession::create();
        $session->ProductID = $course->ID;
        $session->StartDateTime = $start;
        $session->Price = 0;
        $session->Seats = $seats;
        $session->write();
        $session->publishSingle();

        return $session;
    }

    /**
     * A cart with seats of the session; returns the cart and its course line.
     *
     * @return array{0: Order, 1: OrderItem}
     */
    protected function cart(ClassSession $session, int $seats = 1): array
    {
        $this->assertTrue((bool) ShoppingCart::singleton()->add($session, $seats), 'the seats go in the cart');
        $order = ShoppingCart::curr();
        $this->assertInstanceOf(Order::class, $order);
        $item = $order->Items()->first();
        $this->assertInstanceOf(OrderItem::class, $item);

        return [$order, $item];
    }

    /**
     * The contact details and addresses filled in (the stepped checkout's steps before the summary).
     */
    protected function withDetails(Order $order): Order
    {
        $address = Address::create();
        $address->Country = 'NL';
        $address->State = 'NH';
        $address->City = 'Amsterdam';
        $address->Address = 'Damrak 1';
        $address->PostalCode = '1012 LG';
        $address->write();
        $order->FirstName = 'Mila';
        $order->Surname = 'Jansen';
        $order->Email = 'mila@example.com';
        $order->ShippingAddressID = $address->ID;
        $order->BillingAddressID = $address->ID;
        $order->write();

        return $order;
    }

    /**
     * The field of a seat, e.g. "Attendee-12-1-Name", with the namespace of a namespaced form.
     */
    protected function field(OrderItem $item, int $seat, string $suffix, string $namespace = self::NS): string
    {
        return $namespace . sprintf('Attendee-%d-%d-%s', $item->ID, $seat, $suffix);
    }

    /**
     * Names and emails for the seats of a line.
     *
     * @param array<int, string> $names seat number => name
     * @return array<string, string>
     */
    protected function attendees(OrderItem $item, array $names, string $namespace = self::NS): array
    {
        $data = [];
        foreach ($names as $seat => $name) {
            $data[$this->field($item, $seat, 'Name', $namespace)] = $name;
            $data[$this->field($item, $seat, 'Email', $namespace)] = strtolower($name) . '@example.com';
        }

        return $data;
    }

    /**
     * @return array<string, string>
     */
    protected function customer(): array
    {
        return [
            'SilverShop-Checkout-Component-CustomerDetails_FirstName' => 'Mila',
            'SilverShop-Checkout-Component-CustomerDetails_Surname' => 'Jansen',
            'SilverShop-Checkout-Component-CustomerDetails_Email' => 'mila@example.com',
        ];
    }

    /**
     * The one-page form as a guest sends it, plus the given fields.
     *
     * @param array<string, mixed> $extra
     */
    protected function sendOnePage(array $extra = []): HTTPResponse
    {
        $data = [];
        foreach (['ShippingAddress', 'BillingAddress'] as $component) {
            $prefix = 'SilverShop-Checkout-Component-' . $component . '_';
            $data += [
                $prefix . 'Address' => 'Damrak 1',
                $prefix . 'City' => 'Amsterdam',
                $prefix . 'State' => 'NH',
                $prefix . 'PostalCode' => '1012 LG',
                $prefix . 'Country' => 'NL',
            ];
        }
        $data += $this->customer() + ['SilverShop-Checkout-Component-Terms_ReadTermsAndConditions' => 1];

        return $this->post('checkout/OrderForm', $extra + $data + ['action_checkoutSubmit' => 1]);
    }

    protected function reload(Order $order): Order
    {
        $fresh = Order::get()->byID($order->ID);
        $this->assertInstanceOf(Order::class, $fresh);

        return $fresh;
    }

    /**
     * The saved attendees of a line, seat => name.
     *
     * @return array<int, string>
     */
    protected function names(OrderItem $item): array
    {
        return Attendee::get()->filter('OrderItemID', $item->ID)->sort('Seat')->map('Seat', 'Name')->toArray();
    }

    protected function member(): Member
    {
        $member = Member::create();
        $member->FirstName = 'Mila';
        $member->Surname = 'Jansen';
        $member->Email = 'mila' . uniqid() . '@example.com';
        $member->write();

        return $member;
    }

    protected function terms(): void
    {
        $page = SiteTree::create();
        $page->Title = 'Terms';
        $page->URLSegment = 'terms';
        $page->write();
        $page->publishSingle();
        $config = SiteConfig::current_site_config();
        $config->TermsPageID = $page->ID;
        $config->write();
    }

    /**
     * The messages of the refused forms, from the session.
     */
    protected function refusal(): string
    {
        $messages = [];
        foreach ((array) $this->session()->get('FormInfo') as $info) {
            $result = is_array($info) && is_string($info['result'] ?? null) ? unserialize($info['result']) : null;
            if ($result instanceof ValidationResult) {
                foreach ($result->getMessages() as $message) {
                    $messages[] = $message['message'];
                }
            }
        }

        return implode(' | ', $messages);
    }

    /**
     * The attributes of the inputs with that name on the last page. An attribute that isn't there is missing from the
     * array.
     *
     * @return list<array<string, string>>
     */
    protected function inputs(string $name): array
    {
        $found = [];
        foreach ($this->xpath('//input[@name="' . $name . '"]') as $input) {
            $attributes = [];
            foreach ($input->attributes ?? [] as $attribute) {
                $attributes[$attribute->name] = (string) $attribute->value;
            }
            $found[] = $attributes;
        }

        return $found;
    }

    /**
     * The message shown in the holder of the input with that name on the last page ('' for none).
     */
    protected function fieldMessage(string $name): string
    {
        $nodes = $this->xpath(
            '//input[@name="' . $name . '"]/ancestor::div[contains(concat(" ", @class, " "), " field ")][1]'
            . '//*[contains(concat(" ", @class, " "), " message ")]'
        );

        return $nodes === [] ? '' : trim((string) $nodes[0]->textContent);
    }

    /**
     * The legends of the fieldsets on the last page.
     *
     * @return list<string>
     */
    protected function legends(): array
    {
        return array_map(
            static fn (\DOMNode $node): string => trim((string) $node->textContent),
            $this->xpath('//legend')
        );
    }

    /**
     * @return list<\DOMElement>
     */
    private function xpath(string $query): array
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . (string) $this->content());
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $found = [];
        foreach ((new \DOMXPath($document))->query($query) ?: [] as $node) {
            if ($node instanceof \DOMElement) {
                $found[] = $node;
            }
        }

        return $found;
    }
}
