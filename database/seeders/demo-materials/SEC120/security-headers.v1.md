# HTTP security headers

Response headers tell the browser how to treat a page.

## Content-Security-Policy

Restricts where scripts, styles and images may load from. `default-src 'self'` allows only the page's own origin.

## Strict-Transport-Security

Tells the browser to use HTTPS for the site for the given `max-age`.

## X-Content-Type-Options

`nosniff` stops the browser from guessing a different content type than the one declared.
