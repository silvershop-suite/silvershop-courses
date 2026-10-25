<?php

declare(strict_types=1);

namespace SilverShop\Courses\Forms;

use SilverShop\Courses\Model\ClassSession;
use SilverShop\Courses\Page\CourseProduct;
use SilverShop\Forms\AddProductForm;
use SilverShop\Page\ProductController;
use SilverStripe\Control\RequestHandler;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\OptionsetField;
use SilverStripe\Forms\Validation\RequiredFieldsValidator;

/**
 * Add-to-cart form for a {@link CourseProduct} that sells scheduled seats: a session picker plus quantity.
 *
 * It extends the plain {@link AddProductForm} (not VariationForm) because a course's buyable is chosen by date,
 * not by attribute tuples — so {@see getBuyable()} resolves the posted SessionID to its {@link ClassSession}
 * (which is a Variation, hence a Buyable), and the inherited add-to-cart flow then handles pricing, the stock
 * overbooking guard and the per-session line split for free.
 */
class CourseAddProductForm extends AddProductForm
{
    public function __construct(RequestHandler $requestHandler, string $name = 'CourseAddProductForm')
    {
        parent::__construct($requestHandler, $name);
        $this->extend('updateCourseAddProductForm');
    }

    protected function getFormFields(RequestHandler $controller): FieldList
    {
        $fieldList = parent::getFormFields($controller);

        if (!$controller instanceof ProductController) {
            return $fieldList;
        }
        $product = $controller->data();
        if (!$product instanceof CourseProduct) {
            return $fieldList;
        }

        $source = [];
        foreach ($product->UpcomingSessions() as $session) {
            $source[$session->ID] = $this->sessionOptionLabel($session);
        }

        $picker = OptionsetField::create(
            'SessionID',
            _t(__CLASS__ . '.ChooseSession', 'Choose a date'),
            $source
        );
        $fieldList->unshift($picker);

        return $fieldList;
    }

    public function getBuyable($data = null)
    {
        $controller = $this->getController();
        if (!$controller instanceof ProductController) {
            return null;
        }
        $product = $controller->data();
        if (!$product instanceof CourseProduct) {
            return null;
        }

        $sessionID = 0;
        if (is_array($data) && isset($data['SessionID'])) {
            $sessionID = (int) $data['SessionID'];
        } elseif ($request = $this->getRequest()) {
            $sessionID = (int) $request->postVar('SessionID');
        }

        if ($sessionID < 1) {
            return null;
        }

        $session = ClassSession::get()->byID($sessionID);
        // Guard: the posted session must actually belong to this course.
        if ($session && $session->exists() && (int) $session->ProductID === (int) $product->ID) {
            return $session;
        }

        return null;
    }

    protected function getFormValidator()
    {
        return RequiredFieldsValidator::create([
            'SessionID',
            'Quantity',
        ]);
    }

    /**
     * Label a session option with its when/format and a sold-out note when seats are gone (silvershop/stock
     * installed). A full session stays selectable only so the theme can route it to the waitlist; by default
     * core's add-to-cart guard will refuse it.
     */
    protected function sessionOptionLabel(ClassSession $session): string
    {
        $label = $session->getTitle();
        $format = $session->getFormatLabel();
        if ($format !== '') {
            $label .= ' · ' . $format;
        }

        try {
            if (!$session->canPurchase()) {
                $label .= ' — ' . _t(__CLASS__ . '.SoldOut', 'sold out (join the waitlist)');
            }
        } catch (\Throwable) {
            // Availability is best-effort decoration; never block rendering the picker.
        }

        return $label;
    }
}
