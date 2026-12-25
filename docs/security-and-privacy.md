# Security and privacy

The app is intentionally small, but it handles pasted text, an admin password
and a paid API key. This document describes the current protections and their
limits.

## Data handling

| Data | Where it lives | Retention |
| --- | --- | --- |
| Pasted text | PHP memory during the request | Discarded at request end |
| Uploaded file | PHP temporary upload, read once | Not written by the app; PHP removes the temp file |
| Check results | Rendered HTML only | Not stored |
| Admin settings | `data/settings.json` | Until changed/deleted |
| Daily usage counters | `data/usage-limits.json` — hashed cookie/IP and counts | Reset at Perth midnight |
| Client identity cookie | Browser cookie `aidetect_client` — random id and signature | 1 year |
| Page version history | Hidden POST fields in the result page | Page only; not stored |
| Admin session | PHP session cookie | Browser session |
| DeepSeek key | Environment or `inc/config.local.php` | Never printed |
| Admin password | Environment or `inc/config.local.php` | Never printed |

There is no database, no analytics, no tracking pixel and no third-party
JavaScript. Chart.js is self-hosted under `assets/vendor/`. The public checker
sets one signed functional cookie for daily limits; it contains no text. The
separate admin login uses a PHP session cookie. The service worker caches the
static app shell for offline install; it never caches submitted or shared text.

The **Send this text to another AI** links are normal outbound links. Clicking
one copies the prompt and current text, then opens the chosen service in a new
tab. For short prompts the app may put the prompt in that service’s URL; for
long texts it only copies it. The app itself does not send anything to those
services. Their own privacy terms apply once you open/paste there.

## When text leaves the server

Text is sent to DeepSeek only when the user presses:

- **Remove adjectives & simplify verbs**
- **Humanise**
- **Reader-level rewrite**
- **AI fix**

The request goes to `https://api.deepseek.com/chat/completions` with the
server-side key. Humanise makes several calls for one click: sentence
versions, meaning checks, and sometimes a second round of versions. The app
does not store the text. The word-pattern check runs on this server and sends
nothing to DeepSeek. DeepSeek’s own retention and privacy terms apply to each
request; do not send text you are not allowed to share with that provider.

The admin AI rule coach and builder also send rule descriptions/examples (not
submitted user text) to DeepSeek.

## Secrets

The DeepSeek key and admin password are read in this order:

1. environment variables;
2. `~/.dsh/.env` (local development);
3. `inc/config.local.php` (production).

Rules:

- never commit `inc/config.local.php` or `.env`;
- never print keys/passwords in logs, HTML, screenshots or chat;
- never expose the key to JavaScript;
- rotate the key/password if either is exposed.

`inc/config.local.php`, `*.sqlite` and `*.log` are blocked by the root
`.htaccess`; `inc/` and `data/` deny direct access.

## Admin authentication

- Single password, no usernames.
- Constant-time comparison with `hash_equals()`.
- Failed login sleeps for one second.
- Session name `aidetect_admin`.
- Cookie flags: `HttpOnly`, `SameSite=Lax`, `Secure` when HTTPS is active.
- Session ID regenerated on login.
- No account lockout or multi-factor authentication.
- Every admin POST requires the session CSRF token.

The admin area is only as strong as the password. Use a long unique value and
HTTPS.

## CSRF

Admin forms include:

```html
<input type="hidden" name="csrf" value="...">
```

The token is stored in the session and checked with `hash_equals()` before any
admin write. The public checker is stateless and does not need CSRF protection
for a read-only analysis; it does not write server state.

## Input validation

### Text

- trimmed and length-checked against `max_chars`;
- word-count limit;
- normalised line endings;
- analysed in memory.

### Uploads

`inc/upload.php`:

- accepts only `.txt`, `.md`, `.markdown`;
- maximum 512 KB;
- requires a real PHP upload (`is_uploaded_file`);
- rejects NUL bytes;
- requires valid UTF-8;
- strips a UTF-8 BOM and normalises CRLF/CR;
- rejects empty files and files over `max_chars`;
- reads the file into memory and does not write it to disk.

### AI fix

- text ≤ 6,000 characters;
- fragment ≤ 500 characters;
- start/end validated against the text;
- rule/advice fields are length-limited only by request handling;
- returns JSON with escaped/encoded strings.

## Output escaping

- All HTML output goes through `e()` (`htmlspecialchars` with `ENT_QUOTES` and
  `ENT_SUBSTITUTE`).
- Inline JavaScript values use `js()` (JSON with HEX flags).
- JSON responses use `json_encode`.
- User text is never interpolated raw into HTML attributes or script.

## HTTP behaviour

- No custom security headers beyond `X-Content-Type-Options: nosniff` on
  `fix.php` and `Content-Type: application/json` for the API.
- Recommend adding HSTS, CSP and `Referrer-Policy` at the web-server level if
  the site’s policy allows it.
- The admin cookie is `Secure` only on HTTPS; run the admin over HTTPS.
- PHP sessions use the default server configuration.

## Threat model and limitations

### Considered

- accidental publication of secrets via Git or web access;
- direct access to includes/data;
- CSRF on admin writes;
- malicious/oversized uploads;
- HTML/JS injection from pasted text;
- API key leakage to the browser;
- someone abusing the public AI buttons to spend tokens.

### Not solved by the app

- denial of service or high-volume abuse (daily cookie/IP limits raise the cost
  but do not authenticate users);
- stolen admin password;
- compromised hosting account;
- malicious DeepSeek responses (prompts constrain, but output is still untrusted);
- text retention by the AI provider;
- browser extension or client-side malware;
- side-channel/timing attacks beyond the login comparison;
- legal/compliance review for sending text to a third party.

## Recommended production hardening

1. Put the admin behind HTTPS only and use a long password.
2. Add rate limiting to `fix.php`, simplify and humanise.
3. Add a web-server CSP/HSTS/Referrer-Policy.
4. Keep PHP and the host patched.
5. Back up `data/settings.json` before changes.
6. Monitor PHP error logs and DeepSeek spend.
7. Do not enable directory listing or expose `.git`.

## Privacy summary for users

> The checker runs on the server. Pasted text and uploads are not stored. If
> you press a simplify, humanise, reader-level or AI-fix button, the relevant
> text is sent to DeepSeek for that one request. The **Send this text to another AI**
> buttons only copy text and open an outbound link when you click them. There
> are no analytics or tracking.

## Related docs

- [Deployment guide](deployment-guide.md)
- [API reference](api-reference.md)
- [Troubleshooting](troubleshooting.md)
