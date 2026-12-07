# Quire Forms

Forms for [Quire](https://quirecms.com): a contact form or any other on the site, declared in code or made in the admin.

- Put a form in a page with `[[form name=contact]]`, or in a theme with `quire_form('contact')`.
- Every field says what it's for and how long its values are kept. Values are removed when that time is over, and the visitor's data can be exported or erased on request.
- Submissions are mailed to the site (Reply-To: the visitor), and listed in the admin with the labels they were collected under.
- Spam protection without third parties: a hidden field, a signed time check, a same-site check and a rate limit.

See the [documentation](https://github.com/quirecms/framework/blob/main/docs/forms.md).

License: MIT.
