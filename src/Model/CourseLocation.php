<?php

declare(strict_types=1);

namespace SilverShop\Courses\Model;

use SilverStripe\Forms\FieldList;
use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Permission;
use SilverStripe\Security\PermissionProvider;

/**
 * A physical venue for an on-location {@link ClassSession} — the where of a workshop or class.
 *
 * Deliberately a small, dependency-free model so on-location courses work without silvershop-suite/click-and-collect.
 * When that module is installed a project may prefer its richer PickupLocation; this stays the zero-dependency
 * default and the two never conflict (a session points at one CourseLocation via has_one).
 *
 * @property string $Title
 * @property string $Address
 * @property string $Room
 * @property string $Instructions
 */
class CourseLocation extends DataObject implements PermissionProvider
{
    private static string $table_name = 'SilverShop_CourseLocation';

    private static string $singular_name = 'Course location';

    private static string $plural_name = 'Course locations';

    private static array $db = [
        'Title' => 'Varchar',
        'Address' => 'Text',
        'Room' => 'Varchar',
        'Instructions' => 'Text',
    ];

    private static array $has_many = [
        'Sessions' => ClassSession::class . '.Location',
    ];

    private static string $default_sort = 'Title';

    private static array $summary_fields = [
        'Title' => 'Title',
        'Room' => 'Room',
    ];

    private static array $field_labels = [
        'Title' => 'Name',
        'Address' => 'Address',
        'Room' => 'Room / studio',
        'Instructions' => 'Arrival instructions',
    ];

    public function getCMSFields(): FieldList
    {
        $fields = parent::getCMSFields();
        $fields->removeByName('Sessions');

        return $fields;
    }

    /**
     * A one-line human rendering of the venue for emails, the .ics LOCATION and line snapshots.
     */
    public function getFullLocation(): string
    {
        $parts = array_filter([
            trim((string) $this->Title),
            trim((string) $this->Room),
            trim(preg_replace('/\s+/', ' ', (string) $this->Address) ?? ''),
        ], fn (string $part): bool => $part !== '');

        return implode(', ', $parts);
    }

    public function canView($member = null): bool
    {
        return true;
    }

    public function canEdit($member = null): bool
    {
        return Permission::check('MANAGE_COURSE_LOCATIONS', 'any', $member);
    }

    public function canCreate($member = null, $context = []): bool
    {
        return Permission::check('MANAGE_COURSE_LOCATIONS', 'any', $member);
    }

    public function canDelete($member = null): bool
    {
        return Permission::check('MANAGE_COURSE_LOCATIONS', 'any', $member);
    }

    /**
     * @return array<string, array<string, string>|string>
     */
    public function providePermissions(): array
    {
        return [
            'MANAGE_COURSE_LOCATIONS' => [
                'name' => _t(self::class . '.ManagePermission', 'Manage course locations'),
                'category' => _t('SilverShop\Page\Product.PermissionCategory', 'Shop'),
            ],
        ];
    }
}
