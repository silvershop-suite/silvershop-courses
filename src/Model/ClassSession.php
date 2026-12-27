<?php

declare(strict_types=1);

namespace SilverShop\Courses\Model;

use SilverShop\Cart\ShoppingCart;
use SilverShop\Courses\Service\Waitlist;
use SilverShop\Model\Order;
use SilverShop\Model\Variation\Variation;
use SilverStripe\Control\Controller;
use SilverStripe\Forms\CheckboxField;
use SilverStripe\Forms\DatetimeField;
use SilverStripe\Forms\DropdownField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\LiteralField;
use SilverStripe\Forms\NumericField;
use SilverStripe\Forms\TextField;
use SilverShop\Model\Variation\OrderItem;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\Security\Member;

/**
 * A scheduled, seat-limited occurrence of a {@link CourseProduct} — the Tuesday 19:00 pottery class, the
 * 12 November workshop. It is the thing the customer actually books.
 *
 * MODELLING DECISION (plan open question Q1): a session is a {@link Variation} subtype, not a dedicated child
 * buyable. This is the maximum-reuse option and it is chosen deliberately:
 *
 *  - A Variation already *is* a {@link \SilverShop\Model\Buyable}, so a session goes in the cart, is priced, taxed,
 *    invoiced and placed with no new commerce machinery.
 *  - Cart lines auto-split per session on {@link \SilverShop\Model\Variation\OrderItem::$buyable_relationship}
 *    (ProductVariationID) — two different dates are two lines with zero extra code.
 *  - SEATS are a number on the session, counted against the placed orders ({@see canPurchase()}). A shop that keeps
 *    stock for its sessions in silvershop/stock can leave them empty: then the stock is the limit.
 *  - silvershop-suite/stock-alerts already treats any Variation as something to wait for, so the WAITLIST is its list;
 *    {@see \SilverShop\Courses\Service\Waitlist} tells it when a seat is free.
 *
 * The cost of the Variation base — that it models attribute tuples (Size × Colour) and presents as a matrix — is
 * paid back here: this subclass carries real date/online/venue fields, overrides {@see getTitle()} to read as a
 * schedule, and {@link CourseProduct} replaces the attribute-matrix CMS grid with a session schedule grid.
 *
 * @property ?string $StartDateTime
 * @property ?string $EndDateTime
 * @property int $Seats
 * @property int $MinSeats
 * @property bool $IsClosed
 * @property bool $IsOnline
 * @property ?string $JoinLink
 * @property int $LocationID
 * @method CourseLocation Location()
 */
class ClassSession extends Variation
{
    private static string $table_name = 'SilverShop_ClassSession';

    private static string $singular_name = 'Session';

    private static string $plural_name = 'Sessions';

    private static array $db = [
        'StartDateTime' => 'Datetime',
        'EndDateTime' => 'Datetime',
        'Seats' => 'Int',
        'MinSeats' => 'Int',
        'IsClosed' => 'Boolean',
        'IsOnline' => 'Boolean',
        'JoinLink' => 'Varchar(512)',
    ];

    private static array $has_one = [
        'Location' => CourseLocation::class,
    ];

    private static string $default_sort = 'StartDateTime';

    private static array $summary_fields = [
        'SessionLabel' => 'When',
        'FormatLabel' => 'Format',
        'Price' => 'Price',
    ];

    private static array $casting = [
        'SessionLabel' => 'Varchar',
        'FormatLabel' => 'Varchar',
        'Title' => 'Varchar',
    ];

    /**
     * ICU pattern for human session labels (title, summary, emails). Locale-aware via DBDatetime::Format().
     */
    private static string $label_format = 'EEE d MMM y, HH:mm';

    /**
     * Customers see how many seats are left once this many or fewer are. 0: never.
     */
    private static int $few_seats_left = 3;

    /**
     * Present the session with its real date/online/venue fields instead of the attribute-tuple matrix the
     * Variation base scaffolds. Price is kept (inherited pricing); stock/materials still contribute via the
     * updateCMSFields extension pass fired at the end.
     */
    public function getCMSFields(): FieldList
    {
        $fieldList = FieldList::create(
            DatetimeField::create('StartDateTime', _t(__CLASS__ . '.StartDateTime', 'Starts')),
            DatetimeField::create('EndDateTime', _t(__CLASS__ . '.EndDateTime', 'Ends')),
            TextField::create('Price', _t('SilverShop\Page\Product.db_BasePrice', 'Price')),
            NumericField::create('Seats', _t(__CLASS__ . '.Seats', 'Seats'))
                ->setDescription(_t(
                    __CLASS__ . '.SeatsDesc',
                    'How many people can book this session. Empty: it can\'t be booked, unless silvershop/stock has '
                    . 'stock for it.'
                )),
            NumericField::create('MinSeats', _t(__CLASS__ . '.MinSeats', 'Goes ahead from'))
                ->setDescription(_t(
                    __CLASS__ . '.MinSeatsDesc',
                    'The number of people this session needs. Once that many have booked, customers see that it goes '
                    . 'ahead. Empty: no minimum. Nothing is cancelled by itself.'
                )),
            CheckboxField::create('IsClosed', _t(__CLASS__ . '.IsClosed', 'Closed for booking'))
                ->setDescription(_t(
                    __CLASS__ . '.IsClosedDesc',
                    'Nobody can book it any more, for instance when it is full through bookings made by phone. '
                    . 'Customers see it as full.'
                )),
            TextField::create('InternalItemID', _t('SilverShop\Page\Product.Code', 'Product Code'))
                ->setDescription(_t(
                    __CLASS__ . '.CodeDesc',
                    'Optional booking code for this session. Leave blank to auto-generate.'
                )),
            CheckboxField::create('IsOnline', _t(__CLASS__ . '.IsOnline', 'This session is online')),
            TextField::create('JoinLink', _t(__CLASS__ . '.JoinLink', 'Online join link'))
                ->setDescription(_t(
                    __CLASS__ . '.JoinLinkDesc',
                    'The meeting URL (Zoom/Teams/Meet) for an online session. Shared with attendees after payment.'
                )),
            DropdownField::create('LocationID', _t(__CLASS__ . '.Location', 'Venue (on-location)'))
                ->setSource(CourseLocation::get()->map('ID', 'Title')->toArray())
                ->setEmptyString(_t(__CLASS__ . '.LocationEmpty', '(none — online or TBC)')),
        );

        if (!$this->isInDB()) {
            $fieldList->unshift(LiteralField::create(
                'sessionsavefirst',
                '<p class="message notice">' . _t(
                    __CLASS__ . '.SaveFirst',
                    'Set the date, price and seats, then Save.'
                ) . '</p>'
            ));
        }

        // Let optional modules enrich the session edit form — silvershop/stock contributes a seats/stock grid,
        // silvershop-suite/downloads a per-session materials grid. A no-op when neither is installed.
        $this->extend('updateCMSFields', $fieldList);

        return $fieldList;
    }

    /**
     * A human label for this session: its start (and end time when same-day), suffixed with the format.
     * Overrides the Variation attribute-tuple title entirely — a course session has no attribute values to glue.
     */
    public function getTitle()
    {
        $label = $this->getSessionLabel();
        if ($label === '') {
            $label = _t(__CLASS__ . '.Untitled', 'Session');
        }

        $title = $label;
        $this->extend('updateTitle', $title);

        return $title;
    }

    /**
     * The date/time portion of the label, e.g. "Tue 12 Nov 2026, 19:00–21:00" or "Tue 12 Nov 2026, 19:00".
     */
    public function getSessionLabel(): string
    {
        $start = $this->getStartDateTimeObject();
        if (!$start) {
            return '';
        }

        $format = (string) static::config()->get('label_format');
        $label = (string) $start->Format($format);

        $end = $this->getEndDateTimeObject();
        if ($end && $end->getValue() > $start->getValue()) {
            // Same calendar day: show only the end time; otherwise the full end label.
            $endLabel = $start->Format('yyyy-MM-dd') === $end->Format('yyyy-MM-dd')
                ? (string) $end->Format('HH:mm')
                : (string) $end->Format($format);
            $label .= '–' . $endLabel;
        }

        return $label;
    }

    /**
     * Short format badge for grids and the storefront picker.
     */
    public function getFormatLabel(): string
    {
        if ((bool) $this->IsOnline) {
            return _t(__CLASS__ . '.FormatOnline', 'Online');
        }

        if ($this->LocationID && $this->Location()->exists()) {
            return (string) $this->Location()->Title;
        }

        return _t(__CLASS__ . '.FormatOnLocation', 'On location');
    }

    public function getStartDateTimeObject(): ?DBDatetime
    {
        if (!$this->StartDateTime) {
            return null;
        }
        /** @var DBDatetime $field */
        $field = $this->dbObject('StartDateTime');

        return $field;
    }

    public function getEndDateTimeObject(): ?DBDatetime
    {
        if (!$this->EndDateTime) {
            return null;
        }
        /** @var DBDatetime $field */
        $field = $this->dbObject('EndDateTime');

        return $field;
    }

    /**
     * Whether this session's start is in the future (registration is only meaningful for upcoming dates).
     */
    public function isUpcoming(): bool
    {
        $start = $this->getStartDateTimeObject();

        return $start !== null && $start->getValue() > DBDatetime::now()->getValue();
    }

    /**
     * A session can be booked while it is upcoming and has a seat left. Its limit is its Seats, counted against the
     * seats of placed orders that aren't cancelled; without Seats only stock of silvershop/stock can be the limit
     * (that module then decides through its own canPurchase), else nothing can be booked. Core's other rules (price,
     * the course for sale) still apply.
     */
    public function canPurchase(?Member $member = null, int $quantity = 1): bool
    {
        if (!$this->isUpcoming() || (bool) $this->IsClosed) {
            return false;
        }
        $seats = (int) $this->Seats;
        if ($seats > 0) {
            if ($this->bookedSeats() + max(1, $quantity) > $seats) {
                return false;
            }
        } elseif (!$this->hasStockRecords()) {
            return false;
        }

        return parent::canPurchase($member, $quantity);
    }

    /**
     * The seats that are taken: of placed orders that aren't cancelled, and of carts whose payment has started and whose
     * hold hasn't run out ({@see \SilverShop\Courses\Extension\OrderCoursesExtension::$seat_hold_minutes}). The
     * customer's own cart doesn't count against itself.
     */
    public function bookedSeats(?int $exceptOrderID = null): int
    {
        if (!$this->isInDB()) {
            return 0;
        }

        $placed = $this->placedSeats();

        $held = OrderItem::get()->filter([
            'ProductVariationID' => $this->ID,
            'Order.Status' => 'Cart',
            'Order.CourseSeatsHeldUntil:GreaterThan' => DBDatetime::now()->getValue(),
        ]);
        $except = $exceptOrderID ?? self::currentCartID();
        if ($except > 0) {
            $held = $held->exclude('OrderID', $except);
        }

        return $placed + (int) $held->sum('Quantity');
    }

    /**
     * The seats of placed orders that aren't cancelled: the bookings, without the seats held while paying.
     */
    public function placedSeats(): int
    {
        if (!$this->isInDB()) {
            return 0;
        }

        return (int) OrderItem::get()
            ->filter(['ProductVariationID' => $this->ID, 'Order.Status' => self::bookedStatuses()])
            ->sum('Quantity');
    }

    /**
     * The cart of the customer of this request, or 0.
     */
    private static function currentCartID(): int
    {
        try {
            $session = Controller::curr()?->getRequest()?->getSession();
        } catch (\Throwable) {
            // No request or no session (a task, the command line).
            return 0;
        }

        return $session ? (int) $session->get((string) ShoppingCart::config()->get('cartid_session_name')) : 0;
    }

    /**
     * The statuses of an order that holds seats: placed, and not cancelled.
     *
     * @return array<int, string>
     */
    public static function bookedStatuses(): array
    {
        return array_values(array_diff(
            (array) Order::config()->get('placed_status'),
            ['MemberCancelled', 'AdminCancelled']
        ));
    }

    /**
     * The seats that are left, or null when the session has no Seats of its own (stock decides, or it can't be booked).
     */
    public function seatsLeft(): ?int
    {
        $seats = (int) $this->Seats;

        return $seats > 0 ? max(0, $seats - $this->bookedSeats()) : null;
    }

    /**
     * Full: closed for booking, or no seat left.
     */
    public function getIsFull(): bool
    {
        return (bool) $this->IsClosed || $this->seatsLeft() === 0;
    }

    /**
     * Whether the minimum is reached, so the session goes ahead. False without a minimum.
     */
    public function getGoesAhead(): bool
    {
        $minimum = (int) $this->MinSeats;

        return $minimum > 0 && $this->placedSeats() >= $minimum;
    }

    /**
     * How many more people the session needs to reach its minimum; 0 when reached or without a minimum.
     */
    public function seatsToGo(): int
    {
        $minimum = (int) $this->MinSeats;

        return $minimum > 0 ? max(0, $minimum - $this->placedSeats()) : 0;
    }

    /**
     * What a customer should know when choosing this date, or '' for nothing: "full", "goes ahead", "2 seats left".
     */
    public function getAvailabilityNote(): string
    {
        if (!$this->isUpcoming()) {
            return '';
        }
        if ($this->getIsFull()) {
            return _t(__CLASS__ . '.Full', 'full');
        }

        $notes = [];
        if ($this->getGoesAhead()) {
            $notes[] = _t(__CLASS__ . '.GoesAhead', 'goes ahead');
        }
        $left = $this->seatsLeft();
        $few = (int) static::config()->get('few_seats_left');
        if ($left !== null && $few > 0 && $left <= $few) {
            $notes[] = _t(
                __CLASS__ . '.SeatsLeft',
                '{count} seat left|{count} seats left',
                ['count' => $left]
            );
        }

        return implode(' · ', $notes);
    }

    /**
     * Why this many seats can't be booked, or null when they can: "This date is full.", "Only 1 seat left on this
     * date."
     * The cart says it ({@see \SilverShop\Courses\Extension\OrderCoursesExtension::updateCartItemModification()})
     * instead of core's "This Session cannot be purchased".
     */
    public function refusal(int $seats): ?string
    {
        if ($this->canPurchase(null, max(1, $seats))) {
            return null;
        }
        if (!$this->isUpcoming()) {
            return _t(__CLASS__ . '.RefusePast', 'This date has passed.');
        }
        if ($this->getIsFull()) {
            return _t(__CLASS__ . '.RefuseFull', 'This date is full.');
        }
        $left = $this->seatsLeft();
        if ($left !== null && $left < $seats) {
            return _t(
                __CLASS__ . '.RefuseOnlyLeft',
                'Only {count} seat left on this date.|Only {count} seats left on this date.',
                ['count' => $left]
            );
        }

        return null;
    }

    /**
     * Seats booked of the seats there are, for the CMS: "5 of 12".
     */
    public function getBookedLabel(): string
    {
        $seats = (int) $this->Seats;
        $booked = $this->placedSeats();

        return $seats > 0
            ? _t(__CLASS__ . '.BookedOf', '{booked} of {seats}', ['booked' => $booked, 'seats' => $seats])
            : (string) $booked;
    }

    /**
     * Where the session stands, for the CMS: past, closed, full, goes ahead, how many it still needs, or open.
     */
    public function getBookingStatus(): string
    {
        if ($this->getStartDateTimeObject() && !$this->isUpcoming()) {
            return _t(__CLASS__ . '.StatusPast', 'Past');
        }
        if ((bool) $this->IsClosed) {
            return _t(__CLASS__ . '.StatusClosed', 'Closed');
        }
        if ($this->seatsLeft() === 0) {
            return _t(__CLASS__ . '.StatusFull', 'Full');
        }
        if ($this->getGoesAhead()) {
            return _t(__CLASS__ . '.StatusGoesAhead', 'Goes ahead');
        }
        $toGo = $this->seatsToGo();
        if ($toGo > 0) {
            return _t(__CLASS__ . '.StatusNeedsMore', 'Needs {count} more', ['count' => $toGo]);
        }

        return _t(__CLASS__ . '.StatusOpen', 'Open');
    }

    /**
     * Whether silvershop/stock keeps stock for this session.
     */
    private function hasStockRecords(): bool
    {
        return $this->hasMethod('getWarehouseStockRecords') && count($this->getWarehouseStockRecords()) > 0;
    }

    /**
     * Where it is, on one line, for the order line, the emails and the calendar file. Of an online session it says only
     * that it is online: the join link is for who has paid ({@see
     * \SilverShop\Courses\Extension\OrderItemCoursesExtension::PaidJoinLink()}).
     */
    public function getLocationSummary(): string
    {
        if ((bool) $this->IsOnline) {
            return _t(__CLASS__ . '.FormatOnline', 'Online');
        }

        if ($this->LocationID && $this->Location()->exists()) {
            return $this->Location()->getFullLocation();
        }

        return '';
    }

    protected function onBeforeWrite(): void
    {
        parent::onBeforeWrite();

        // Give the session a stable booking code if the merchant left it blank (mirrors how core auto-codes
        // generated variations: InternalItemID = product code + variation id).
        if (!$this->InternalItemID && $this->ProductID && $this->isInDB()) {
            $product = $this->Product();
            $prefix = ($product && $product->exists() && $product->InternalItemID)
                ? $product->InternalItemID
                : 'SESSION';
            $this->InternalItemID = $prefix . '-' . $this->ID;
        }
    }

    /**
     * More seats, or open again: tell who is on the waitlist.
     */
    protected function onAfterWrite(): void
    {
        parent::onAfterWrite();

        $changed = $this->getChangedFields(['Seats', 'IsClosed'], self::CHANGE_VALUE);
        $seats = $changed['Seats'] ?? null;
        $closed = $changed['IsClosed'] ?? null;
        if (
            ($seats !== null && (int) $seats['after'] > (int) $seats['before'])
            || ($closed !== null && (bool) $closed['before'] && !(bool) $closed['after'])
        ) {
            Waitlist::create()->seatsFreed($this);
        }
    }
}
