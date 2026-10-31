<?php namespace ProcessWire;

class FormBuilderStripeSubscription extends WireData implements Module
{
    const ACTION = 'FormBuilderProcessorStripe';
    const LOG = 'form-builder-stripe-subscription';
    const MIN_AMOUNT = 50;

    public static function getModuleInfo()
    {
        return [
            'title' => 'Form Builder Stripe Subscription',
            'version' => '0.1.0',
            'summary' => 'Price field, custom amount and recurring subscriptions for the Form Builder Stripe action.',
            'author' => 'Eduardo San Miguel Garcia',
            'icon' => 'refresh',
            'autoload' => true,
            'singular' => true,
            'requires' => ['FormBuilderProcessorStripe'],
        ];
    }

    public function ready()
    {
        $this->addHookAfter('ProcessFormBuilder::buildEditForm', $this, 'hookBuildEditForm');
        $this->addHookAfter('FormBuilderProcessor::processInputDone', $this, 'hookProcessInputDone');
        $this->addHookAfter(self::ACTION . '::getChargeInfo', $this, 'hookGetChargeInfo');
        $this->addHookAfter(self::ACTION . '::createStripeSessionData', $this, 'hookCreateStripeSessionData');
        $this->addHookAfter(self::ACTION . '::actionWebhookReady', $this, 'hookActionWebhookReady');
    }

    /**
     * Adds the price, custom amount and subscription settings to the Stripe action fieldset.
     * Form Builder saves every input inside that fieldset into the form's Stripe settings.
     */
    public function hookBuildEditForm(HookEvent $event)
    {
        $fbForm = $this->wire()->forms->load((int) $event->arguments(0));
        $fieldset = $event->return->getChildByName('fieldset' . self::ACTION);
        $amount = $fieldset ? $fieldset->getChildByName(self::ACTION . '_amount') : null;
        if (!$fbForm || !$amount || !$amount->getParent() || !in_array(self::ACTION, (array) $fbForm->pluginActions, true)) {
            return;
        }

        $settings = $this->settings($fbForm);
        $options = [];
        foreach ($fbForm->getChildrenFlat() as $name => $field) {
            if (strpos((string) $field->type, 'Fieldset') === 0 || $field->type === 'Markup') {
                continue;
            }
            $options[$name] = $field->label ? "$field->label ($name)" : $name;
        }

        $price = $this->select('custom_price_field', $this->_('Price field'), $options, $settings);
        $price->description = $this->_('Field whose submitted value is the amount in cents, such as radios with options like 2500=$25.00. Leave empty to charge the amount above.');
        $custom = $this->select('custom_amount_field', $this->_('Custom amount field'), $options, $settings);
        $custom->description = $this->_('Used when the price field value is not a number, such as an “Other” option. The amount is entered in currency units, such as 25 or 25.50.');

        $amount->getParent()->insertAfter($custom, $amount);
        $amount->getParent()->insertAfter($price, $amount);

        $modules = $this->wire()->modules;
        $showIf = self::ACTION . "_subscription_field!=''";

        $wrapper = $modules->get('InputfieldFieldset');
        $wrapper->attr('name', 'stripe_subscription_settings');
        $wrapper->label = $this->_('Subscription');
        $wrapper->icon = 'refresh';
        $wrapper->collapsed = empty($settings['subscription_field']) ? Inputfield::collapsedYes : Inputfield::collapsedNo;

        $field = $this->select('subscription_field', $this->_('Subscription field'), $options, $settings);
        $field->description = $this->_('When this field’s submitted value matches one of the values below, the amount is charged as a recurring subscription instead of a one-time payment.');
        $field->notes = $this->_('Requires the “payment” checkout mode.');
        $wrapper->add($field);

        $values = $modules->get('InputfieldTextarea');
        $values->attr('id+name', self::ACTION . '_subscription_values');
        $values->attr('rows', 3);
        $values->label = $this->_('Subscription values');
        $values->description = $this->_('One per line: the option value, or the text before “=” when the option has one. Leave empty to treat any value as a subscription, such as a ticked checkbox.');
        $values->val((string) ($settings['subscription_values'] ?? ''));
        $values->showIf = $showIf;
        $wrapper->add($values);

        $interval = $modules->get('InputfieldRadios');
        $interval->attr('id+name', self::ACTION . '_subscription_interval');
        $interval->label = $this->_('Interval');
        $interval->addOptions(['month' => $this->_('Monthly'), 'year' => $this->_('Yearly')]);
        $interval->optionColumns = 1;
        $interval->val($this->interval($settings));
        $interval->showIf = $showIf;
        $wrapper->add($interval);

        $fieldset->add($wrapper);
    }

    /**
     * Stops the submission before Stripe when the custom amount is missing or too small.
     */
    public function hookProcessInputDone(HookEvent $event)
    {
        $form = $event->arguments(0);
        $fbForm = $event->object->getFbForm();
        if (!$fbForm || !in_array(self::ACTION, (array) $fbForm->pluginActions, true)) {
            return;
        }
        $settings = $this->settings($fbForm);
        $customName = (string) ($settings['custom_amount_field'] ?? '');
        $custom = $customName !== '' ? $form->getChildByName($customName) : null;
        if (!$custom) {
            return;
        }

        $values = [$customName => $custom->val()];
        $priceName = (string) ($settings['custom_price_field'] ?? '');
        $price = $priceName !== '' ? $form->getChildByName($priceName) : null;
        if ($price) {
            $values[$priceName] = $price->val();
        }

        if ($this->resolveAmount($settings, $values) < self::MIN_AMOUNT && !count($custom->getErrors())) {
            $custom->error($this->_('Please enter an amount of at least 0.50.'));
        }
    }

    public function hookGetChargeInfo(HookEvent $event)
    {
        $stripe = $event->object;
        $processor = $stripe->processor();
        $entry = $processor ? $processor->getEntry() : null;
        if (!is_array($entry)) {
            return;
        }
        $settings = $this->settings($stripe->fbForm());
        $amount = $this->resolveAmount($settings, $entry);
        if (!$amount) {
            return;
        }

        $info = $event->return;
        $info['amount'] = $amount;
        $priceName = (string) ($settings['custom_price_field'] ?? '');
        $label = $this->optionLabel($stripe->fbForm(), $priceName, $entry[$priceName] ?? '');
        if ($label !== '') {
            $info['name'] .= " - $label";
        }
        $event->return = $info;
    }

    public function hookCreateStripeSessionData(HookEvent $event)
    {
        $stripe = $event->object;
        if ($stripe->checkoutMode !== 'payment') {
            return;
        }
        $settings = $this->settings($stripe->fbForm());
        if (!$this->isSubscription($settings, (array) $event->arguments(0))) {
            return;
        }

        $data = $event->return;
        $data['mode'] = 'subscription';
        foreach ($data['line_items'] as $i => $item) {
            if (isset($item['price_data'])) {
                $data['line_items'][$i]['price_data']['recurring'] = ['interval' => $this->interval($settings)];
            }
        }
        unset($data['payment_intent_data']);
        if (!empty($data['metadata'])) {
            $data['subscription_data'] = ['metadata' => $data['metadata']];
        }
        $event->return = $data;
    }

    /**
     * Takes over checkout.session.completed for subscription sessions, which the Stripe action
     * would route by its configured payment mode and never complete.
     */
    public function hookActionWebhookReady(HookEvent $event)
    {
        $webhook = $event->arguments(0);
        $session = $webhook['data']['object'] ?? [];
        if ($event->return || ($webhook['type'] ?? '') !== 'checkout.session.completed' || ($session['mode'] ?? '') !== 'subscription') {
            return;
        }
        $event->return = true;
        $this->completeSubscription($event->object, $webhook);
    }

    protected function completeSubscription(WireData $stripe, array $webhook)
    {
        $session = $webhook['data']['object'];
        $reference = (string) ($session['client_reference_id'] ?? '');
        if ($reference === '') {
            $this->writeLog('Missing client_reference_id');
            return;
        }
        list($entryId) = explode('.', $reference, 2);

        $currency = strtolower((string) ($session['currency'] ?? ''));
        if ($currency !== '') {
            $stripe->currency = $currency;
        }
        $stripe->live = empty($webhook['livemode']) ? 0 : 1;
        if (!$stripe->initStripe()) {
            $this->writeLog("Entry $entryId: Stripe keys missing");
            return;
        }

        $processor = $stripe->processor();
        $entries = $processor->entries();
        $entry = $entries->getById((int) $entryId);
        if (!$entry) {
            $this->writeLog("Entry $entryId not found");
            return;
        }
        if (($entry['stripeClientReferenceId'] ?? '') !== $reference) {
            $this->writeLog("Entry $entryId: client_reference_id does not match");
            return;
        }

        $checkout = \Stripe\Checkout\Session::retrieve((string) $session['id']);
        if ($checkout->payment_status !== 'paid') {
            $this->writeLog("Entry $entryId: payment_status is $checkout->payment_status");
            return;
        }
        if (!$this->claimEntry((int) $entryId)) {
            $this->writeLog("Entry $entryId already completed");
            return;
        }

        $interval = $this->interval($this->settings($stripe->fbForm()));
        $details = $checkout->customer_details;
        $entry['payment_data'] = array_filter([
            'status' => 'paid',
            'stripe_status' => (string) $checkout->status,
            'summary' => ($stripe->live > 0 ? '' : 'TEST: ') . $stripe->formatAmount($checkout->amount_total, $checkout->currency) . " / $interval",
            'amount' => (string) $checkout->amount_total,
            'currency' => (string) $checkout->currency,
            'interval' => $interval,
            'subscription_id' => (string) $checkout->subscription,
            'customer_id' => (string) $checkout->customer,
            'name' => $details ? (string) $details->name : '',
            'email' => $details ? (string) $details->email : '',
        ], 'strlen');

        $entry['entryFlags'] = $entry['entryFlags'] & ~FormBuilderEntries::flagPartial;
        unset($entry['stripeSessionId'], $entry['stripeClientReferenceId']);
        $entries->save($entry);
        $processor->loadEntry($entry);
        $processor->saveForm($stripe->form(), $entry, FormBuilderMaker::submitTypeFinal);
        $processor->setEntry($entry);
        $processor->formSubmitSuccess($stripe->form());
        $this->writeLog("Entry $entryId: subscription $checkout->subscription completed");
    }

    /**
     * Clears the partial flag in one statement, so a webhook delivered twice completes the entry once.
     */
    protected function claimEntry(int $entryId): bool
    {
        $query = $this->wire()->database->prepare(
            'UPDATE ' . FormBuilderEntries::entriesTable . ' SET flags = flags & ~:clear WHERE id = :id AND (flags & :partial) > 0'
        );
        $query->bindValue(':clear', FormBuilderEntries::flagPartial, \PDO::PARAM_INT);
        $query->bindValue(':partial', FormBuilderEntries::flagPartial, \PDO::PARAM_INT);
        $query->bindValue(':id', $entryId, \PDO::PARAM_INT);
        $query->execute();
        return $query->rowCount() === 1;
    }

    /**
     * Amount in cents: a numeric price field value, else the custom amount in currency units.
     */
    protected function resolveAmount(array $settings, array $values): int
    {
        $price = $values[$settings['custom_price_field'] ?? ''] ?? '';
        if (is_numeric($price) && $price > 0) {
            return (int) $price;
        }
        $custom = $values[$settings['custom_amount_field'] ?? ''] ?? '';
        $custom = is_scalar($custom) ? str_replace(['$', ','], '', trim((string) $custom)) : '';
        return is_numeric($custom) && $custom > 0 ? (int) round($custom * 100) : 0;
    }

    protected function isSubscription(array $settings, array $values): bool
    {
        $name = (string) ($settings['subscription_field'] ?? '');
        if ($name === '' || !isset($values[$name])) {
            return false;
        }
        $submitted = $this->lines(is_array($values[$name]) ? $values[$name] : [$values[$name]]);
        $submitted = array_diff($submitted, ['0']);
        if (!count($submitted)) {
            return false;
        }
        $accepted = $this->lines(explode("\n", (string) ($settings['subscription_values'] ?? '')));
        return !count($accepted) || count(array_intersect($submitted, $accepted)) > 0;
    }

    protected function interval(array $settings): string
    {
        return ($settings['subscription_interval'] ?? '') === 'year' ? 'year' : 'month';
    }

    protected function optionLabel($fbForm, string $name, $value): string
    {
        $field = ($fbForm && $name !== '') ? $fbForm->getField($name) : null;
        if (!$field || !is_numeric($value) || !is_string($field->options)) {
            return '';
        }
        foreach (explode("\n", $field->options) as $line) {
            $parts = explode('=', trim($line), 2);
            if (count($parts) === 2 && $parts[0] === (string) $value) {
                return trim($parts[1]);
            }
        }
        return '';
    }

    protected function settings($fbForm): array
    {
        $settings = $fbForm ? $fbForm->get(self::ACTION) : null;
        return is_array($settings) ? $settings : [];
    }

    protected function select(string $key, string $label, array $options, array $settings): InputfieldSelect
    {
        $value = (string) ($settings[$key] ?? '');
        if ($value !== '' && !isset($options[$value])) {
            $options[$value] = $value;
        }
        $f = $this->wire()->modules->get('InputfieldSelect');
        $f->attr('id+name', self::ACTION . '_' . $key);
        $f->label = $label;
        $f->addOptions($options);
        $f->val($value);
        return $f;
    }

    protected function lines(array $values): array
    {
        $lines = [];
        foreach ($values as $value) {
            $value = is_scalar($value) ? trim((string) $value) : '';
            if ($value !== '') {
                $lines[] = $value;
            }
        }
        return $lines;
    }

    protected function writeLog(string $message)
    {
        $this->wire()->log->save(self::LOG, $message);
    }
}
