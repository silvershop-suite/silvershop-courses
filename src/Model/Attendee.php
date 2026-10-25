<?php

declare(strict_types=1);

namespace SilverShop\Courses\Model;

use SilverShop\Model\OrderItem;
use SilverStripe\ORM\DataObject;

/**
 * One person booked onto a seat of a course session. Attendees are captured per seat at checkout (the
 * {@link \SilverShop\Courses\Checkout\CourseAttendeesCheckoutComponent}, the event-ticketing "register step"
 * analogue) and attached to the individual order line, so a qty-3 booking names three distinct people — which a
 * single per-line identity hash could not express.
 *
 * They live on the base {@link OrderItem} (has_one), so the relationship is shared by every line type. On order
 * placement the owning line freezes immutably (see {@link \SilverShop\Courses\Extension\OrderItemCoursesExtension}),
 * so the roster always reads as booked even if the session is later edited.
 *
 * @property string $Name
 * @property string $Email
 * @property string $Notes
 * @property int $Seat
 * @property int $OrderItemID
 * @method OrderItem OrderItem()
 */
class Attendee extends DataObject
{
    private static string $table_name = 'SilverShop_CourseAttendee';

    private static string $singular_name = 'Attendee';

    private static string $plural_name = 'Attendees';

    private static array $db = [
        'Name' => 'Varchar',
        // Plain Varchar, not DBEmail: an imported/placed roster must never throw a write-time validation
        // exception on a stray value (SS6 DBEmail validates format on write). Format is validated at the
        // checkout step instead.
        'Email' => 'Varchar(254)',
        'Notes' => 'Text',
        'Seat' => 'Int',
    ];

    private static array $has_one = [
        'OrderItem' => OrderItem::class,
    ];

    private static string $default_sort = 'Seat';

    private static array $summary_fields = [
        'Seat' => 'Seat',
        'Name' => 'Name',
        'Email' => 'Email',
    ];

    /**
     * A compact "Name <email>" rendering for the CMS roster column and emails.
     */
    public function getSummary(): string
    {
        $name = trim((string) $this->Name);
        $email = trim((string) $this->Email);

        if ($name !== '' && $email !== '') {
            return sprintf('%s <%s>', $name, $email);
        }

        return $name !== '' ? $name : $email;
    }

    public function canView($member = null): bool
    {
        $item = $this->OrderItem();

        return ($item && $item->exists()) ? (bool) $item->canView($member) : (bool) $member;
    }

    public function canEdit($member = null): bool
    {
        $item = $this->OrderItem();

        return ($item && $item->exists()) ? (bool) $item->canEdit($member) : (bool) $member;
    }

    public function canCreate($member = null, $context = []): bool
    {
        return true;
    }

    public function canDelete($member = null): bool
    {
        return $this->canEdit($member);
    }
}
