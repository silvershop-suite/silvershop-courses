<?php

declare(strict_types=1);

namespace SilverShop\Courses\Control;

use SilverShop\Courses\Service\IcsGenerator;
use SilverShop\Model\OrderItem;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Injector\Injector;

/**
 * Serves the .ics calendar invite for a booked course line through a per-line token, so an "Add to calendar" link
 * works without a login (mirroring silvershop-suite/downloads' guest-token serve). The token is minted on placement and
 * stored on the order line (see {@link \SilverShop\Courses\Extension\OrderItemCoursesExtension}).
 */
class CourseCalendarController extends Controller
{
    private static array $url_handlers = [
        'ics/$ItemID/$Token' => 'ics',
    ];

    private static array $allowed_actions = [
        'ics',
    ];

    private static string $url_segment = 'course-calendar';

    public function ics(HTTPRequest $request): HTTPResponse
    {
        $itemID = (int) $request->param('ItemID');
        $token = (string) $request->param('Token');

        if ($itemID < 1 || $token === '') {
            return $this->httpError(404);
        }

        $item = OrderItem::get()->byID($itemID);
        $stored = ($item && $item->exists()) ? (string) $item->getField('CalendarToken') : '';

        // Constant-time compare; a blank stored token can never match.
        if ($stored === '' || !hash_equals($stored, $token)) {
            return $this->httpError(404);
        }

        $ics = Injector::inst()->get(IcsGenerator::class)->forOrderItem($item);
        if ($ics === null || $ics === '') {
            return $this->httpError(404);
        }

        $response = HTTPResponse::create($ics);
        $response->addHeader('Content-Type', 'text/calendar; charset=utf-8');
        $response->addHeader('Content-Disposition', 'attachment; filename="booking-' . $itemID . '.ics"');

        return $response;
    }

    public function Link($action = null): string
    {
        return Controller::join_links(static::config()->get('url_segment'), $action);
    }

    /**
     * The tokenised, absolute "Add to calendar" URL for a booked course line, or '' when the line has no token.
     */
    public static function ics_link(OrderItem $item): string
    {
        $token = (string) $item->getField('CalendarToken');
        if (!$item->exists() || $token === '') {
            return '';
        }

        return Director::absoluteURL(Controller::join_links(
            (string) static::config()->get('url_segment'),
            'ics',
            (string) $item->ID,
            $token
        ));
    }
}
