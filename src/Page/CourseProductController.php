<?php

declare(strict_types=1);

namespace SilverShop\Courses\Page;

use SilverShop\Courses\Forms\CourseAddProductForm;
use SilverShop\Page\ProductController;

/**
 * Storefront controller for a {@link CourseProduct}.
 *
 * The only behavioural change is the add-to-cart form: when the course sells scheduled seats it uses the
 * {@link CourseAddProductForm} (a session picker) instead of the attribute-driven VariationForm core would pick
 * for a product that "has variations" — because a course's variations are dates, not attribute tuples. A
 * self-paced course keeps the plain product add form.
 */
class CourseProductController extends ProductController
{
    public function getFormClass(): string
    {
        $product = $this->data();

        // Also without dates: the course form then says there is nothing to book, instead of core's plain form.
        if ($product instanceof CourseProduct && !(bool) $product->IsSelfPaced) {
            return CourseAddProductForm::class;
        }

        return parent::getFormClass();
    }
}
