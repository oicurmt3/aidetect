# API and route reference

The app has one JSON API endpoint (`fix.php`) and a small set of HTML pages.
This document describes the public contract and the main admin routes.

## Public pages

| Method | Path | Response |
| --- | --- | --- |
| `GET` | `./` / `index.php` | HTML checker form |
| `GET` | `./?sample=<key>` | HTML form preloaded with a sample |
| `POST` | `./` / `index.php` | HTML result or form with an error |
| `GET` | `rules.php` | HTML rulebook |
| `GET` | `about.php` | HTML method/privacy page |
| `POST` | `fix.php` | JSON AI-fix response |
| `GET` | `admin.php` | Admin login or dashboard |
| `GET` | `inc/...`, `data/...` | **403** by `.htaccess` |

There is no JSON endpoint for the detector itself; the result is server-rendered
HTML.

## POST `/` (checker)

`multipart/form-data` or URL-encoded form fields:

| Field | Required | Meaning |
| --- | --- | --- |
| `text` | yes unless a file is uploaded | Text to analyse |
| `mode` | no | `article` (default), `comment`, `summary` |
| `upload` | no | `.txt`, `.md` or `.markdown`, ≤ 512 KB |
| `action` | no | `simplify`, `humanise`, `audience`, `restore`, or omitted/`analyse` |
| `strength` | for humanise | 0–100, step 5 |
| `audience` | for audience | Slider index 0–5: 5, 10, 15, 20, Pro, Uni |
| `history` | for rewrites/restores | Hidden JSON array of versions; page-carried |
| `history_event` | for AI fix | `ai_fix` appends the edited version to history |
| `restore_index` | for restore | Index into `history` to restore |

`action=restore` re-analyses the selected history entry and truncates later
versions. The history is not stored on the server; it is posted by the page.

The response is HTML. Errors are rendered in the form; there is no JSON error
shape for this route.

## POST `/fix.php`

Returns JSON. It does not use the admin session and does not write state.

### Request

`Content-Type: application/x-www-form-urlencoded`

| Field | Type | Required | Notes |
| --- | --- | --- | --- |
| `text` | string | yes | Full text, ≤ 6,000 characters |
| `start` | int | yes | Character offset (UTF-8 code points) |
| `end` | int | yes | Character offset, exclusive |
| `rule` | string | no | Rule title shown to the model |
| `advice` | string | no | Rule advice shown to the model |
| `replacement` | string | no | Existing plain-language hints from the rulebook |
| `mode` | string | no | `article` (default), `comment`, `summary` |

The selected fragment is derived with `mb_substr($text, $start, $end - $start)`.
It must be non-empty and ≤ 500 characters.

### Success — `200`

```json
{
  "ok": true,
  "suggestion": "had a lasting effect",
  "alternatives": ["made a difference", "mattered"],
  "reason": "Plain replacement that lowered the detector score.",
  "score_before": 91,
  "score_after": 90
}
```

| Field | Meaning |
| --- | --- |
| `suggestion` | Best accepted replacement |
| `alternatives` | Other accepted replacements (up to 3) |
| `reason` | Short note; may be a retry marker |
| `score_before` | Detector score of the full original text |
| `score_after` | Detector score with the suggestion applied |

Only candidates that **lower** the score (or keep it equal with fewer fired
rules) are returned. A one-word adjective cannot be replaced by a multi-word
phrase. The server evaluates every candidate in the full text.

### Errors

```json
{"ok": false, "error": "..."}
```

| Status | When |
| --- | --- |
| `405` | Not a POST |
| `422` | Empty/oversized text, invalid range, empty/long fragment, no different wording, no score-improving wording, or original score is 0 |
| `503` | No DeepSeek key configured |
| `502` | DeepSeek request failed or returned invalid JSON |

The endpoint has no CSRF token, rate limit or authentication because it is
stateless; that also means a public deployment can be abused to spend API
tokens. Add rate limiting if needed.

### Example

```bash
curl -sS https://sandgroper.net/aidetect/fix.php \
  -H 'Content-Type: application/x-www-form-urlencoded' \
  --data-urlencode 'text=The comprehensive study was useful.' \
  --data-urlencode 'start=4' \
  --data-urlencode 'end=17' \
  --data-urlencode 'rule=A high density of AI vocabulary' \
  --data-urlencode 'mode=article'
```

(`start`/`end` must cover `comprehensive` exactly; adjust for the real string.)

## Admin routes

`admin.php` is HTML, not JSON. Tabs:

| Query | Tab |
| --- | --- |
| `?tab=settings` | Sensitivity, simplifier strictness, daily limits, share prompt |
| `?tab=rules` | Rule toggles and weights |
| `?tab=custom` | Literal/custom rules, AI rule builder |
| `?tab=ai` | AI rule coach |
| `?tab=backup` | Export/import |

All writes are `POST` with:

- `csrf` token;
- an `action` value such as `save_settings`, `save_simplify_settings`,
  `save_limits`, `save_share_prompt`, `save_rules`, `add_custom`, `add_words`,
  `save_ai_rule`, `export_settings`, `preview_import`, `apply_import`,
  `reset_rules` or `delete_custom`.

Admin POSTs require the admin session. They redirect after successful writes
(PRG: POST → redirect → GET), so a refresh does not repeat the write.

## Export JSON shape

```json
{
  "format": "aidetect-settings",
  "version": 1,
  "exported_at": "2026-12-12T00:00:00+00:00",
  "rulebook_version": "2.0.0",
  "settings": {
    "sensitivity": 50,
    "simplify_adjectives": 50,
    "simplify_verbs": 50,
    "daily_ai_limit": 10,
    "daily_check_limit": 100,
    "share_prompt": "Rewrite the text below …",
    "rules": {},
    "custom_rules": [],
    "ai_rules": {}
  },
  "rulebook_snapshot": [ ... ]
}
```

`rulebook_snapshot` is read-only audit data; import applies settings/custom
rules only. See [Admin guide](admin-guide.md#export--import).

## Response headers

`fix.php`:

```text
Content-Type: application/json; charset=utf-8
X-Content-Type-Options: nosniff
```

Other pages render HTML with the shared header/footer.

## Related docs

- [User guide](user-guide.md)
- [Admin guide](admin-guide.md)
- [Security and privacy](security-and-privacy.md)
