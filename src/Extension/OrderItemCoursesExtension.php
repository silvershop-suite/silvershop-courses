<?php

declare(strict_types=1);

namespace SilverShop\Courses\Extension;

use SilverShop\Courses\Control\CourseCalendarController;
use SilverShop\Courses\Model\Attendee;
use SilverShop\Courses\Model\ClassSession;
use SilverShop\Courses\Page\CourseProduct;
use SilverShop\Model\OrderItem;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridFieldConfig_RecordViewer;
use SilverStripe\Forms\ReadonlyField;
use SilverStripe\Model\ArrayData;
use SilverStripe\Model\List\ArrayList;

/**
 * Adds the per-seat attendee roster and the immutable session snapshot to the base {@link \SilverShop\Model\OrderItem},
 * so both are shared by every line type through the one base table (a course line is a Variation line).
 *
 *  - {@link $Attendees} (has_many) — the people booked onto this line, captured at checkout by the
 *    {@link \SilverShop\Courses\Checkout\CourseAttendeesCheckoutComponent} and shown from cart through confirmation,
 *    account and admin.
 *  - Session snapshot `$db` — the session's title/date/venue/join-link frozen at placement so the line, the
 *    confirmation email and the .ics always read as booked even if the merchant later edits the session.
 *  - {@link $CalendarToken} — a per-line secret backing the tokenised "Add to calendar" (.ics) link, so no login
 *    is needed to add the booking to a personal calendar.
 *
 * @property ?string $SessionTitle
 * @property ?string $SessionStartsAt
 * @property ?string $SessionEndsAt
 * @property bool $SessionIsOnline
 * @property ?string $SessionJoinLink
 * @property ?string $SessionVenue
 * @property ?string $CalendarToken
 * @extends Extension<\SilverShop\Model\OrderItem>
 */
class OrderItemCoursesExtension extends Extension
{
    private static array $db = [
        'SessionTitle' => 'Varchar(255)',
        'SessionStartsAt' => 'Datetime',
        'SessionEndsAt' => 'Datetime',
        'SessionIsOnline' => 'Boolean',
        'SessionJoinLink' => 'Varchar(512)',
        'SessionVenue' => 'Varchar(255)',
        'CalendarToken' => 'Varchar(64)',
    ];

    private static array $has_many = [
        'Attendees' => Attendee::class . '.OrderItem',
    ];

    private static array $cascade_deletes = [
        'Attendees',
    ];

    private static array $indexes = [
        'CalendarToken' => ['type' => 'index', 'columns' => ['CalendarToken']],
    ];

    /**
     * The course session this line books, when it is a course line — resolved from the line's buyable (a
     * {@link ClassSession} is a Variation, so it is the item's ProductVariation). Null for any non-course line. On a
     * placed order this is the session as it was then; {@see currentCourseSession()} is the one of today.
     */
    public function getCourseSession(): ?ClassSession
    {
        $buyable = $this->getOwner()->Buyable();

        return $buyable instanceof ClassSession ? $buyable : null;
    }

    /**
     * The session of this line as it is now, or null when it is gone.
     */
    public function currentCourseSession(): ?ClassSession
    {
        $id = (int) $this->getOwner()->getField('ProductVariationID');

        return $id > 0 ? ClassSession::get()->byID($id) : null;
    }

    /**
     * Whether this order line is a course booking (its buyable is a session, or a session snapshot was frozen on
     * placement so the test still holds after the session is gone).
     */
    public function getIsCourseLine(): bool
    {
        return $this->getCourseSession() !== null || (string) $this->getOwner()->getField('SessionTitle') !== '';
    }

    /**
     * A course is never delivered: with only courses in the cart the checkout of silvershop-suite/storefront-components
     * asks no delivery method. Asked by that module.
     */
    public function updateNeedsDelivery(bool &$needed): void
    {
        if ($this->getIsCourseLine() || $this->getOwner()->Buyable() instanceof CourseProduct) {
            $needed = false;
        }
    }

    /**
     * Freeze the session's details onto the line at placement and mint the calendar token, so the booking reads as
     * ordered forever (the fired base OrderItem::onPlacement() reaches this via extend()).
     */
    public function onPlacement(): void
    {
        $session = $this->getCourseSession();
        if (!$session instanceof ClassSession) {
            return;
        }

        $owner = $this->getOwner();
        $owner->setField('SessionTitle', $session->getTitle());
        $owner->setField('SessionStartsAt', $session->StartDateTime);
        $owner->setField('SessionEndsAt', $session->EndDateTime);
        $owner->setField('SessionIsOnline', (bool) $session->IsOnline);
        $owner->setField('SessionJoinLink', $session->JoinLink);
        $owner->setField('SessionVenue', $session->getLocationSummary());

        if (!$owner->getField('CalendarToken')) {
            $owner->setField('CalendarToken', bin2hex(random_bytes(16)));
        }
    }

    /**
     * The join link of an online session as it is now: an organiser often makes it after the first bookings. The one
     * from when the order was placed when the session is gone. Doesn't look at the payment: for a page or a file use
     * {@see PaidJoinLink()}.
     */
    public function CurrentJoinLink(): string
    {
        $owner = $this->getOwner();
        $session = $this->currentCourseSession();
        if ($session instanceof ClassSession) {
            return $session->IsOnline ? (string) $session->JoinLink : '';
        }

        return $owner->getField('SessionIsOnline') ? (string) $owner->getField('SessionJoinLink') : '';
    }

    /**
     * The join link for who may have it: empty until the order is paid, and once it is cancelled.
     */
    public function PaidJoinLink(): string
    {
        $order = $this->getOwner()->Order();
        $isPaid = $order && $order->exists() && $order->IsPaid()
            && in_array($order->Status, ClassSession::bookedStatuses(), true);

        return $isPaid ? $this->CurrentJoinLink() : '';
    }

    /**
     * The tokenised "Add to calendar" (.ics) URL for this booked line, for the confirmation page/email and the
     * account order view. Empty until the line is placed (the token is minted on placement).
     */
    public function AddToCalendarLink(): string
    {
        $owner = $this->getOwner();
        if (!$owner instanceof OrderItem) {
            return '';
        }

        return CourseCalendarController::ics_link($owner);
    }

    /**
     * The booked attendees as display rows for templates (cart, checkout, confirmation, account, admin).
     */
    public function AttendeeList(): ArrayList
    {
        $list = ArrayList::create();
        foreach ($this->getOwner()->Attendees()->sort('Seat') as $attendee) {
            $list->push(ArrayData::create([
                'Seat' => (int) $attendee->Seat,
                'Name' => (string) $attendee->Name,
                'Email' => (string) $attendee->Email,
                'Notes' => (string) $attendee->Notes,
                'Summary' => $attendee->getSummary(),
            ]));
        }

        return $list;
    }

    /**
     * The attendees under the line on the order screen of silvershop-suite/order-admin: one row per seat.
     *
     * @param ArrayList<ArrayData> $details
     */
    public function updateOrderAdminLineDetails(ArrayList $details): void
    {
        foreach ($this->getOwner()->Attendees()->sort('Seat') as $attendee) {
            $summary = $attendee->getSummary();
            if ($summary === '') {
                continue;
            }
            $details->push(ArrayData::create([
                'Label' => _t(self::class . '.AttendeeSeat', 'Attendee {seat}', ['seat' => (int) $attendee->Seat]),
                'Value' => $summary,
            ]));
        }
    }

    /**
     * Compact "Name <email>; Name <email>" roster for the CMS order-item grid column (the organiser's view).
     */
    public function getCourseAttendeesCMSSummary(): string
    {
        $parts = [];
        foreach ($this->getOwner()->Attendees()->sort('Seat') as $attendee) {
            $summary = $attendee->getSummary();
            if ($summary !== '') {
                $parts[] = $summary;
            }
        }

        return implode('; ', $parts);
    }

    /**
     * Show the attendee roster and the frozen session details read-only when an order item is opened in the CMS.
     */
    public function updateCMSFields(FieldList $fields): void
    {
        $fields->removeByName([
            'SessionTitle',
            'SessionStartsAt',
            'SessionEndsAt',
            'SessionIsOnline',
            'SessionJoinLink',
            'SessionVenue',
            'CalendarToken',
            'Attendees',
        ]);

        if (!$this->getIsCourseLine()) {
            return;
        }

        if ($title = (string) $this->getOwner()->getField('SessionTitle')) {
            $fields->push(ReadonlyField::create(
                'SessionSnapshotReadonly',
                _t(self::class . '.Session', 'Session'),
                trim($title . ' — ' . (string) $this->getOwner()->getField('SessionVenue'), ' —')
            ));
        }

        if ($this->getOwner()->Attendees()->exists()) {
            $grid = GridField::create(
                'Attendees',
                _t(self::class . '.Attendees', 'Attendees'),
                $this->getOwner()->Attendees()->sort('Seat'),
                GridFieldConfig_RecordViewer::create()
            );
            $fields->push($grid);
        }
    }

    /**
     * Localise the CMS order-item grid column header added via config.
     *
     * @param array<string, string> $labels
     */
    public function updateFieldLabels(array &$labels): void
    {
        $labels['CourseAttendeesCMSSummary'] = _t(self::class . '.Attendees', 'Attendees');
    }
}
