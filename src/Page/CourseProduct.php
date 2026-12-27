<?php

declare(strict_types=1);

namespace SilverShop\Courses\Page;

use SilverShop\Courses\Model\ClassSession;
use SilverShop\Page\Product;
use SilverStripe\Forms\CheckboxField;
use SilverStripe\Forms\DropdownField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridFieldAddExistingAutocompleter;
use SilverStripe\Forms\GridField\GridFieldConfig_RecordEditor;
use SilverStripe\Forms\GridField\GridFieldDataColumns;
use SilverStripe\Forms\LiteralField;
use SilverStripe\Forms\NumericField;
use SilverStripe\Forms\ReadonlyField;
use SilverStripe\Forms\TabSet;
use SilverStripe\Model\List\SS_List;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\Security\Member;
use Symbiote\GridFieldExtensions\GridFieldEditableColumns;
use Symbiote\GridFieldExtensions\GridFieldOrderableRows;

/**
 * A course, class or workshop sold through the shop. It is a {@link Product}, so it reuses the entire commerce
 * stack — cart, payment, VAT, invoice, order history — with no new machinery. What it adds is scheduling:
 *
 *  - One or more {@link ClassSession}s (dated, seat-limited, online or on-location). A session is a
 *    {@link \SilverShop\Model\Variation\Variation} subtype, so seats ride silvershop/stock and the waitlist rides
 *    silvershop-suite/stock-alerts with nothing extra to wire (see {@link ClassSession}).
 *  - A self-paced mode (no sessions): the course is a plain buyable — buy → access to materials via
 *    silvershop-suite/downloads.
 *
 * It is deliberately NOT a Learning Management System: no lessons, drip, quizzes, progress or certificates. Those
 * are left to a dedicated LMS reached through the onCourseAccessGranted seam
 * (see {@link \SilverShop\Courses\Extension\OrderCoursesExtension}); in-module content tops out at gated materials.
 *
 * @property string $Format
 * @property bool $IsSelfPaced
 * @method SS_List<ClassSession> Sessions()
 */
class CourseProduct extends Product
{
    private static string $table_name = 'SilverShop_CourseProduct';

    private static string $singular_name = 'Course';

    private static string $plural_name = 'Courses';

    private static string $description = 'A course, class or workshop with scheduled, seat-limited sessions.';

    private static string $icon_class = 'font-icon-p-event';

    private static array $db = [
        'Format' => "Enum('OnLocation,Online,Hybrid','OnLocation')",
        'IsSelfPaced' => 'Boolean',
    ];

    /**
     * Sessions are {@link ClassSession}s (a Variation subtype) related by the same ProductID the core Variations
     * relation uses — so they appear in both $this->Sessions() (dataClass ClassSession, for the CMS grid + a clean
     * API) and $this->Variations() (polymorphic, for core's add-to-cart / canPurchase / stock). Cascade
     * delete/duplicate is already handled by the core Variations relation, so it is not repeated here.
     */
    private static array $has_many = [
        'Sessions' => ClassSession::class . '.Product',
    ];

    public function getCMSFields(): FieldList
    {
        $fields = parent::getCMSFields();

        // Strip the attribute-variation UI the core ProductVariationsExtension scaffolds — a course varies by
        // date (a session), not by attribute tuples — and the shipping tab (a course is never posted).
        $fields->removeByName([
            'VariationAttributeTypes',
            'PriceVariationsFromBase',
            'Variations',
            'variationsgridcss',
            'variationsgridinfo',
            'variationspriceinfo',
        ]);
        $root = $fields->fieldByName('Root');
        if ($root instanceof TabSet) {
            $root->removeByName('Variations');
            $root->removeByName('Shipping');
        }

        // Course settings on the content tab.
        $fields->addFieldsToTab('Root.Main', [
            DropdownField::create('Format', _t(__CLASS__ . '.Format', 'Format'), [
                'OnLocation' => _t(__CLASS__ . '.FormatOnLocation', 'On location'),
                'Online' => _t(__CLASS__ . '.FormatOnline', 'Online'),
                'Hybrid' => _t(__CLASS__ . '.FormatHybrid', 'Hybrid (both)'),
            ])->setDescription(_t(__CLASS__ . '.FormatDesc', 'How this course runs.')),
            CheckboxField::create('IsSelfPaced', _t(__CLASS__ . '.IsSelfPaced', 'Self-paced (no fixed sessions)'))
                ->setDescription(_t(
                    __CLASS__ . '.IsSelfPacedDesc',
                    'When on, this course has no scheduled sessions — buying it grants immediate access to the '
                    . 'course materials. Leave off to sell seats at the sessions below.'
                )),
        ], 'Featured');

        if (!$this->isInDB()) {
            $fields->addFieldToTab('Root.Main', LiteralField::create(
                'coursesavefirst',
                '<p class="message notice">' . _t(
                    __CLASS__ . '.SaveFirst',
                    'Save this course first, then add its sessions on the "Sessions" tab.'
                ) . '</p>'
            ));

            return $fields;
        }

        $fields->addFieldToTab('Root.Sessions', $this->buildSessionsGrid());

        $withoutSeats = 0;
        foreach ($this->UpcomingSessions() as $session) {
            if ((int) $session->Seats < 1 && !(bool) $session->IsClosed && !$session->canPurchase()) {
                $withoutSeats++;
            }
        }
        if ($withoutSeats > 0) {
            $fields->addFieldToTab('Root.Sessions', LiteralField::create(
                'noseatsnote',
                '<p class="message warning">' . _t(
                    __CLASS__ . '.NoSeatsNote',
                    '{count} upcoming session(s) have no seats, so nobody can book them. Fill in the seats.',
                    ['count' => $withoutSeats]
                ) . '</p>'
            ), 'Sessions');
        }

        if ((bool) $this->IsSelfPaced) {
            $fields->addFieldToTab('Root.Sessions', LiteralField::create(
                'selfpacednote',
                '<p class="message warning">' . _t(
                    __CLASS__ . '.SelfPacedNote',
                    'This course is marked self-paced, so sessions are ignored on the storefront (buying grants '
                    . 'immediate access). Untick "Self-paced" to sell the sessions below.'
                ) . '</p>'
            ), 'Sessions');
        }

        return $fields;
    }

    /**
     * The sessions management grid: a schedule of {@link ClassSession}s with inline date, price and seats (and, when
     * silvershop/stock is installed, its stock column contributed via updateVariationEditableColumns), each row opening
     * the full session edit form.
     */
    protected function buildSessionsGrid(): GridField
    {
        $config = GridFieldConfig_RecordEditor::create(50);
        $config->removeComponentsByType(GridFieldDataColumns::class);
        // No "add existing": a session belongs to exactly one course, so only new sessions are added here.
        $config->removeComponentsByType(GridFieldAddExistingAutocompleter::class);
        $config->addComponent($editable = GridFieldEditableColumns::create());
        $config->addComponent(GridFieldOrderableRows::create('Sort'));

        $displayFields = [
            'SessionLabel' => [
                'title' => _t(ClassSession::class . '.WhenColumn', 'When'),
                'field' => ReadonlyField::class,
            ],
            'FormatLabel' => [
                'title' => _t(ClassSession::class . '.FormatColumn', 'Format'),
                'field' => ReadonlyField::class,
            ],
            'Price' => [
                'title' => _t(ClassSession::class . '.PriceColumn', 'Price'),
                'callback' => fn ($record, $column): NumericField =>
                    NumericField::create($column)->setScale(2)->setAttribute('style', 'width:7em'),
            ],
            'Seats' => [
                'title' => _t(ClassSession::class . '.Seats', 'Seats'),
                'callback' => fn ($record, $column): NumericField =>
                    NumericField::create($column)->setAttribute('style', 'width:5em'),
            ],
            'MinSeats' => [
                'title' => _t(ClassSession::class . '.MinSeats', 'Goes ahead from'),
                'callback' => fn ($record, $column): NumericField =>
                    NumericField::create($column)->setAttribute('style', 'width:5em'),
            ],
            'BookedLabel' => [
                'title' => _t(ClassSession::class . '.BookedColumn', 'Booked'),
                'field' => ReadonlyField::class,
            ],
            'BookingStatus' => [
                'title' => _t(ClassSession::class . '.StatusColumn', 'Status'),
                'field' => ReadonlyField::class,
            ],
            'IsClosed' => [
                'title' => _t(ClassSession::class . '.ClosedColumn', 'Closed'),
                'field' => CheckboxField::class,
            ],
        ];

        // silvershop/stock contributes a 'StockLevel' (seats) inline column keyed to Variation's
        // getStockLevel()/setStockLevel(); nothing is added when the module is absent.
        $this->extend('updateVariationEditableColumns', $displayFields);

        $editable->setDisplayFields($displayFields);

        $grid = GridField::create(
            'Sessions',
            _t(__CLASS__ . '.Sessions', 'Sessions'),
            $this->Sessions(),
            $config
        );
        $grid->addExtraClass('course-sessions-grid');

        return $grid;
    }

    /**
     * Whether this course has dates to book now: not self-paced, with at least one upcoming session.
     */
    public function hasBookableSessions(): bool
    {
        return !$this->IsSelfPaced && $this->UpcomingSessions()->exists();
    }

    /**
     * A course with sessions is booked per session, never as itself: without a session it can't be bought (core would
     * else sell it as a plain product, without a date). A self-paced course is bought as itself.
     */
    public function canPurchase(?Member $member = null, int $quantity = 1): bool
    {
        if (!(bool) $this->IsSelfPaced && !$this->Sessions()->exists()) {
            return false;
        }

        return parent::canPurchase($member, $quantity);
    }

    /**
     * Upcoming, purchasable-in-principle sessions for the storefront picker — future-dated, soonest first.
     *
     * @return SS_List<ClassSession>
     */
    public function UpcomingSessions(): SS_List
    {
        return $this->Sessions()
            ->filter('StartDateTime:GreaterThan', DBDatetime::now()->getValue())
            ->sort('StartDateTime', 'ASC');
    }

    public function getFormatNice(): string
    {
        return match ((string) $this->Format) {
            'Online' => _t(__CLASS__ . '.FormatOnline', 'Online'),
            'Hybrid' => _t(__CLASS__ . '.FormatHybrid', 'Hybrid (both)'),
            default => _t(__CLASS__ . '.FormatOnLocation', 'On location'),
        };
    }
}
