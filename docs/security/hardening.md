# Browser, abuse and dependency hardening

What protects StudyLoop pages from injected scripts, from one account flooding expensive actions, and from known-vulnerable packages. Threats T14–T17 in the [threat model](threat-model.md) point here.

## Security headers

`App\Http\Middleware\SecurityHeaders` runs on every web route.

| Header | Value | Why |
|---|---|---|
| `Content-Security-Policy` | see below; HTML responses only | stops injected scripts and stylesheets |
| `X-Content-Type-Options` | `nosniff` | a stored upload or JSON response is never run as script |
| `X-Frame-Options` | `DENY` (plus `frame-ancestors 'none'`) | no clickjacking of the review or decision buttons |
| `Referrer-Policy` | `strict-origin-when-cross-origin` | course and cohort ids in URLs stay on this site |
| `Permissions-Policy` | camera, microphone, geolocation, payment, USB off | the app needs none of them |
| `Cross-Origin-Opener-Policy` | `same-origin` | other sites' windows get no handle on ours |
| `Strict-Transport-Security` | `max-age=31536000`, only on HTTPS requests | browsers stay on HTTPS once they have seen it |

## Content-Security-Policy

Built by `App\Support\Security\ContentSecurityPolicy` with a fresh nonce per request (`Vite::useCspNonce()`; Vite and Livewire put it on their `<script>`/`<style>` tags):

```
default-src 'self'; base-uri 'self'; object-src 'none'; frame-ancestors 'none'; form-action 'self';
img-src 'self' data:; font-src 'self';
script-src 'self' 'nonce-…' 'unsafe-eval'; style-src 'self' 'nonce-…'; style-src-attr 'unsafe-inline';
connect-src 'self' <STUDYLOOP_CSP_CONNECT_SRC>; worker-src 'none'; manifest-src 'self'
```

plus `upgrade-insecure-requests` on HTTPS and `report-uri` when one is configured.

Two allowances are deliberate:

- **`'unsafe-eval'` in `script-src`.** Alpine, which ships with Livewire 3, evaluates `x-data`, `x-on` and `wire:` expressions with `new Function`. Livewire 3 has no CSP build that works without it. It does **not** let an injected `<script>` run (that needs the nonce). The remaining risk is markup that reaches the page unescaped and carries Alpine attributes; every view prints user and material text with `{{ }}` (escaped), material is never rendered as HTML, and `tests/Feature/Materials` and the draft/explanation trust-boundary tests check injected material stays text.
- **`style-src-attr 'unsafe-inline'`.** Livewire/Alpine set `style` attributes while morphing (`x-show`, loading states) and two views size bars with a `style="width: …"`. Style *elements* still need the nonce, so an injected stylesheet does not load.

`connect-src 'self'` covers the Reverb WebSocket when it is served from the site's own origin (staging). Locally browsers open it on another port, so `.env.example` lists `ws://localhost:${VITE_REVERB_PORT}`. While `npm run dev` runs (`public/hot` exists) the Vite server's origin is added to scripts, styles and connections automatically; a built image never has `public/hot`.

| Variable | Default | Meaning |
|---|---|---|
| `STUDYLOOP_CSP` | `enforce` | `enforce`, `report-only` (try a change without breaking pages) or `off` |
| `STUDYLOOP_CSP_CONNECT_SRC` | empty | extra origins for `connect-src`, separated by spaces; only plain `http(s)`/`ws(s)` origins are accepted, so a typo can't widen the policy to `*` or add a directive |
| `STUDYLOOP_CSP_REPORT_URI` | empty | an `https://` endpoint for violation reports |

`php artisan deploy:check` refuses `csp_not_enforced`, `invalid_csp_source`, `invalid_csp_report_uri` and `rate_limit_disabled` on staging and production ([staging runbook](../operations/staging.md)).

## Rate limits

Every Livewire action goes through `POST /livewire/update`, which now carries `throttle:livewire`. Costly actions have tighter, per-user limits in `App\Support\Security\ActionThrottle`, checked after the policy and before any work is queued. Both are counted in the cache store (Redis on staging), so they hold across web containers.

| Limit | Default | Key | When exceeded |
|---|---|---|---|
| Livewire requests | 120 per minute | user (address for guests) | HTTP 429 |
| AI drafting requests | 5 per minute | user | message in the workbench, nothing queued |
| "Why?" explanations | 10 per minute | user | message under the card, nothing queued |
| Disputes | 20 per hour | user | message in the dispute form, nothing stored |
| Sign-in | 5 attempts | email + address | existing `Login` throttle |
| Invitation acceptance | 10 per minute | address | existing route throttle |
| Invitations, material uploads, new decks | 30 / 20 / 30 per minute | user | existing route throttles |

Configure with `STUDYLOOP_LIMIT_LIVEWIRE_PER_MINUTE`, `STUDYLOOP_LIMIT_DRAFT_REQUESTS_PER_MINUTE`, `STUDYLOOP_LIMIT_EXPLANATIONS_PER_MINUTE` and `STUDYLOOP_LIMIT_DISPUTES_PER_HOUR`; `0` turns one off (the Livewire one can't be off on staging). The per-organization monthly AI token budget still applies on top. Upload content checks (size, extension, detected MIME type, PDF page and text limits) are described in [formats and normalization](../materials/formats-and-normalization.md).

## Dependency and container scanning

| Check | Where | Fails on |
|---|---|---|
| `composer audit --locked` on a fresh resolve (no lock file is committed) | CI `dependencies` job, every push and every Monday | any advisory |
| `npm audit --audit-level=high` | CI `dependencies` job | HIGH or CRITICAL |
| `trivy config` (Dockerfile, `infra/staging` Terraform) | CI `dependencies` job | HIGH or CRITICAL misconfiguration |
| `trivy image --ignore-unfixed` | `staging-image.yml`, between build and push | fixable HIGH or CRITICAL in OS or app packages; the image is not pushed |

Severity policy: a failing scan blocks the merge or the image. Fix by updating the package (or the base image); if no fixed version exists and the finding does not apply, record it with a reason and an expiry date in a `.trivyignore` or as a Composer `audit.ignore` entry in the same change — never silence a whole package. Lower severities are read in the job log and handled with the next dependency update.

## Tests

- `tests/Unit/Security/ContentSecurityPolicyTest.php` — directives, dev server and socket origins (incl. IPv6), refused sources (`*`, keywords, paths, wildcard hosts, smuggled directives), nonce and report-URI checks.
- `tests/Feature/Security/HardeningTest.php` — header on pages with every `<script>`/`<style>` carrying the request's nonce, new nonce per page, HSTS and upgrade on HTTPS, report-only and off modes, no CSP on JSON, Livewire endpoint throttled per user, drafting/explanation/dispute limits with nothing queued or stored.
- `tests/Feature/Ops/DeploymentCheckTest.php` — the four deploy-check codes.
