# Form Builder Stripe Subscription

Adds three settings to the Form Builder **Stripe** action (*Forms › edit form › Actions › Stripe*):

- **Price field** — field whose submitted value is the amount in cents, e.g. radios `2500=$25.00`. Same setting the hotel-theme `ready.php` used to add; existing forms keep their value.
- **Custom amount field** — used when the price field value is not a number (an "Other" option). Entered in currency units (`25`, `25.50`). Amounts under 0.50 are rejected on the form, before Stripe.
- **Subscription** — a field, the values that mean "subscribe" (blank = any value, e.g. a ticked checkbox) and the interval (monthly or yearly). A match turns the checkout into a Stripe subscription with an inline price, so no Stripe products or prices need to exist.

Subscription checkouts are completed from the `checkout.session.completed` webhook: the entry gets `payment_data` (amount, interval, subscription and customer IDs) and the form's emails and actions run once, even when Stripe delivers the event twice. Renewals are billed by Stripe and are not recorded as entries.

Requires `FormBuilderProcessorStripe` in **payment** checkout mode. Install per site from *Modules*; when installed, hotel-theme skips its own Price field hook.

Log: `form-builder-stripe-subscription`.
