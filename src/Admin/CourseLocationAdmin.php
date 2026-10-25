<?php

declare(strict_types=1);

namespace SilverShop\Courses\Admin;

use SilverShop\Courses\Model\CourseLocation;
use SilverStripe\Admin\ModelAdmin;

/**
 * CMS section for managing course venues (on-location sessions). Courses themselves live in the page tree as
 * {@link \SilverShop\Courses\Page\CourseProduct}s; only the reusable venues need a dedicated admin.
 */
class CourseLocationAdmin extends ModelAdmin
{
    private static string $url_segment = 'course-locations';

    private static string $menu_title = 'Course venues';

    private static string $menu_icon_class = 'font-icon-location';

    private static array $managed_models = [
        CourseLocation::class,
    ];
}
