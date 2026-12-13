<?php

declare(strict_types=1);

namespace SilverShop\Courses\Extension;

use SilverShop\Checkout\CheckoutComponentConfig;
use SilverShop\Checkout\Component\Notes;
use SilverShop\Courses\Checkout\CourseAttendeesCheckoutComponent;
use SilverShop\Forms\CheckoutForm;
use SilverShop\Model\Order;
use SilverShop\Page\CheckoutPage;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\Form;
use SilverStripe\Forms\Validation\RequiredFieldsValidator;
use SilverStripe\Model\ArrayData;

/**
 * The attendee details in core's stepped checkout. The one-page checkout gets them from the component itself (see
 * _config/courses.yml).
 *
 * They go on the contact details step when the shop has one, else on the delivery address step, else on the last step
 * (before the order notes). On a step before the last the component joins the form's config, so core validates and
 * saves it with the step (core 6.4 saves the step with the form's own config); the summary sends the customer back to
 * that step while a seat has no attendee (a seat added in the cart, a direct link). On the last step the component
 * joins the confirmation form through core's `updateConfirmationComponentConfig`.
 *
 * @extends Extension<\SilverShop\Page\CheckoutPageController>
 */
class SteppedCheckoutExtension extends Extension
{
    use Configurable;

    /**
     * The step that asks for the attendees: 'auto' (contact details, else the delivery address, else the last step), a
     * step name ('contactdetails', 'shippingaddress', 'summary'; a step the checkout doesn't have means the last
     * step), or '' for none.
     */
    private static string $step = 'auto';

    /**
     * Core's one-page form puts the attendee block after the terms (an Injector call can't place a component before one
     * that is namespaced). Move it before them while both are at the top of the form; inside a section of the
     * storefront checkout part it stays where it is.
     */
    public function updateOrderForm(Form $form): void
    {
        if (!$form instanceof CheckoutForm) {
            return;
        }
        $fields = $form->Fields();
        $block = null;
        $terms = null;
        foreach ($fields as $field) {
            $name = (string) $field->getName();
            if ($block === null && str_ends_with($name, CourseAttendeesCheckoutComponent::BLOCK)) {
                $block = $field;
            } elseif ($terms === null && str_ends_with($name, 'ReadTermsAndConditions')) {
                $terms = $name;
            }
        }
        if ($block === null || $terms === null) {
            return;
        }
        $fields->removeByName((string) $block->getName());
        $fields->insertBefore($terms, $block);
    }

    public function updateContactDetailsForm(Form $form): void
    {
        $this->addToCheckoutForm($form, 'contactdetails');
    }

    public function updateShippingAddressForm(Form $form): void
    {
        $this->addToCheckoutForm($form, 'shippingaddress');
    }

    /**
     * The last step: the attendees go in the confirmation form, before the order notes.
     */
    public function updateConfirmationComponentConfig(CheckoutComponentConfig $config): void
    {
        if (
            $this->step() !== 'summary'
            || $config->getComponentByType(CourseAttendeesCheckoutComponent::class) !== null
            || !CourseAttendeesCheckoutComponent::singleton()->hasCourseLines($config->getOrder())
        ) {
            return;
        }
        $config->addComponent(CourseAttendeesCheckoutComponent::create(), Notes::class);
    }

    /**
     * The summary sends the customer back to the attendee step while a seat has no attendee, unless an earlier step is
     * unfinished.
     *
     * @param mixed $order the cart
     * @param mixed $steps the configured steps
     * @param mixed $checkout core's checkout helper
     */
    public function updateFirstIncompleteCheckoutStep(
        ArrayData $result,
        $order = null,
        $steps = null,
        $checkout = null
    ): void {
        $step = $this->step();
        $keys = array_keys(is_array($steps) ? $steps : $this->steps());
        $position = array_search($step, $keys, true);
        if ($step === 'summary' || $position === false || !$order instanceof Order) {
            return;
        }
        $current = $result->getField('Step');
        $currentPosition = is_string($current) ? array_search($current, $keys, true) : false;
        if ($currentPosition !== false && $currentPosition <= $position) {
            return;
        }
        if (CourseAttendeesCheckoutComponent::singleton()->isComplete($order)) {
            return;
        }
        $result->setField('Step', $step);
    }

    private function addToCheckoutForm(Form $form, string $step): void
    {
        if ($this->step() !== $step || !$form instanceof CheckoutForm) {
            return;
        }
        $config = $form->getConfig();
        $order = $config->getOrder();
        if (
            $config->getComponentByType(CourseAttendeesCheckoutComponent::class) !== null
            || !CourseAttendeesCheckoutComponent::singleton()->hasCourseLines($order)
        ) {
            return;
        }
        $known = $config->getComponents()->count();
        $config->addComponent(CourseAttendeesCheckoutComponent::create());

        $validator = $form->getValidator();
        $data = [];
        foreach (array_slice($config->getComponents()->toArray(), $known) as $component) {
            foreach ($component->getFormFields($order) as $field) {
                $form->Fields()->push($field);
                // a field added to a form's list doesn't learn the form: needed for its id and required state
                $field->setForm($form);
            }
            // The form's validator was made before this component joined: mark its fields required too.
            if ($validator instanceof RequiredFieldsValidator) {
                foreach ($component->getRequiredFields($order) as $name) {
                    $validator->addRequiredField($name);
                }
            }
            $data += $component->getData($order);
        }
        $form->loadDataFrom($data, Form::MERGE_IGNORE_FALSEISH);

        // After a refused submit core restores the posted values and the errors while building the form, before these
        // fields existed: restore them for these fields too.
        $posted = $form->getSessionData();
        if (is_array($posted)) {
            $form->loadDataFrom(array_intersect_key($posted, $data), Form::MERGE_IGNORE_FALSEISH);
        }
        $this->messagesAtFields($form, array_keys($data));
    }

    /**
     * Put the errors of a refused submit about these fields on the fields, not on the form as a whole.
     *
     * @param array<int, string> $names
     */
    private function messagesAtFields(Form $form, array $names): void
    {
        $result = $form->getSessionValidationResult();
        if ($result === null) {
            return;
        }
        $remaining = [];
        $moved = false;
        foreach ($result->getMessages() as $message) {
            $name = (string) ($message['fieldName'] ?? '');
            $field = $name === '' ? null : $form->Fields()->dataFieldByName($name);
            if ($field === null) {
                $remaining[] = $message;
                continue;
            }
            if (in_array($name, $names, true) && (string) $field->getMessage() === '') {
                $field->setMessage($message['message'], $message['messageType'], $message['messageCast']);
                $moved = true;
            }
        }
        if (!$moved) {
            return;
        }
        $form->setMessage('');
        foreach ($remaining as $message) {
            $form->appendMessage($message['message'], $message['messageType'], $message['messageCast'], true);
        }
    }

    private function step(): string
    {
        $step = (string) static::config()->get('step');
        $steps = array_keys($this->steps());
        if ($step !== 'auto') {
            // a step the checkout doesn't have: ask on the last step, so the attendees are never skipped
            return $step === '' || $step === 'summary' || in_array($step, $steps, true) ? $step : 'summary';
        }
        foreach (['contactdetails', 'shippingaddress'] as $candidate) {
            if (in_array($candidate, $steps, true)) {
                return $candidate;
            }
        }

        return 'summary';
    }

    /**
     * @return array<string, mixed>
     */
    private function steps(): array
    {
        return (array) CheckoutPage::config()->get('steps');
    }
}
