# Quire Newsletter

A newsletter for [Quire](https://quirecms.com): a list visitors join and confirm by email.

- A signup form for the site's footer or any page (`quire_newsletter_signup()`), and `/newsletter`.
- An opt-in box for any quire/forms form: `->optIn('newsletter', 'quire-newsletter.subscribe', …)`.
- Double opt-in: nobody is on the list until they press the button in the email. Links in emails only show a page, so mail scanners confirm nothing.
- Every answer to a signup is the same, so the form never tells whether an address is on the list.
- Unconfirmed and unsubscribed addresses are deleted after 30 days, and a subscriber's data can be exported or erased on request.

See the [documentation](https://github.com/quirecms/framework/blob/main/docs/newsletter.md).

License: MIT.
