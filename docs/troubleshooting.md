# Troubleshooting

Start with the simplest checks: PHP syntax, browser console, server/PHP error
log, and the built-in samples. Most failures fall into a small number of
categories.

## The page is blank or returns 500

1. Lint the changed file:

   ```powershell
   php -l path\to\file.php
   ```

2. Check the PHP error log or cPanel → Errors.
3. Confirm PHP 8.3+ is active.
4. Temporarily enable local error display; never leave it on in production.
5. Confirm `inc/config.local.php` returns an array (not a string) and is valid
   PHP.
6. Confirm required extensions: `mbstring`, `curl`, `pcre`.

A 500 usually means a fatal error or a missing include, not a detection bug.

## Styles or JavaScript are stale

- Asset URLs include `?v=<filemtime>` via `asset()`.
- Hard-refresh with **Ctrl+F5**.
- Purge LiteSpeed cache.
- Confirm `assets/style.css`, `assets/app.js` and
  `assets/vendor/chart.umd.min.js` exist and are readable.

## 403 on an include or settings file

Expected:

- `/inc/config.php`
- `/inc/config.local.php`
- `/data/settings.json`

`inc/.htaccess` and `data/.htaccess` deny direct access. A 403 is a feature, not
a bug. If one of these files is served as plain text, stop and fix the
`.htaccess`/web-server configuration immediately; it contains secrets.

## Upload fails

| Message | Fix |
| --- | --- |
| Only `.txt`, `.md` or `.markdown` | Convert the file or paste the text |
| Larger than 512 KB | Split or trim the file |
| Must be UTF-8 | Re-save as UTF-8 without a BOM |
| That does not look like plain text | It may be binary or contain NUL bytes |
| File is empty / longer than this tool handles | Trim it to under 60,000 characters |
| Server has no temporary upload folder | Host configuration; contact the host |

A file replaces the pasted text. Remove the file selection to check pasted text
instead.

## AI buttons are disabled

The message is usually “no DeepSeek key is configured on this server.”

Set one of:

- `DEEPSEEK_API_KEY` in the environment;
- `DEEPSEEK_API_KEY` in `~/.dsh/.env` for local development;
- `deepseek.api_key` in `inc/config.local.php` for production.

Then reload. The key is never shown in the browser.

## DeepSeek errors

| Symptom | Likely cause |
| --- | --- |
| `The DeepSeek key is not configured` | Key missing/empty |
| `cURL error` / SSL error | CA bundle missing or host CA store unavailable |
| Timeout | Text too long or upstream slow; retry or shorten |
| Invalid JSON from fix | Model returned malformed JSON; retry |
| 429/rate limit from DeepSeek | Provider limit; wait or reduce usage |

The bundled CA is `inc/cacert.pem`. On Windows, PHP often has no system CA
store; the app passes the bundle explicitly. On the live host, the system store
also works.

## Simplifier leaves adjectives

This is a model behaviour, not a regex bug.

- Raise **Remove adjectives & adverbs** in the public checker above the text box.
- The simplifier may retry once with leftover descriptive words when adjective
  strictness is ≥ 40.
- It deliberately keeps adjectives that are factually required, part of a
  proper name/technical term, or in a quotation.
- The card counts are approximate; the model may consider an adjective
  meaningful.
- A low adjective setting (≤ 20) explicitly asks the model to leave adjectives
  alone. Raise it if you want removal.

The simplifier is not score-gated; it applies a changed rewrite even if the
score does not fall.

## Reader-level rewrite does not appear

- The **Rewrite for this reader** button is disabled when no DeepSeek key is
  configured.
- The reader-level action has the same 6,000-character limit as the other AI
  rewrites. Trim the text if it is longer.
- If the model returns no change, try another slider level.
- The slider has six stops: 5, 10, 15, 20, Pro, Uni. The output label updates
  when you move it; if it does not, hard-refresh the page.
- The rewrite is not score-gated, so a higher detector score can appear. That
  is expected for a readability rewrite; check the facts before applying.
- For 5/10/15/20 the server estimates readability and may retry once. The
  result can still miss the target for technical or name-heavy text; try
  another level or edit the result.

## Humanise says the rewrite was not better

That is intentional. A humanised version is only shown if it beats the original
score. If the scores tie, the lower evidence wins, then the fewer fired rules.
Otherwise the original is kept.

Light strength also refuses when no single sentence stands out as AI-written.
Try medium instead.

Other messages:

- every rewrite lost a name, number or quotation;
- the humaniser returned no change.

Try:

- a higher humaniser strength;
- a longer sample (under 50 words the word-pattern check cannot run);
- fixing the clearest highlights first with manual edit/AI fix.

A rewrite can also drop facts; check it before applying.

## AI fix returns an error

| Error | Meaning |
| --- | --- |
| `The text is empty or longer than 6,000 characters` | AI fix has a separate limit from the checker |
| `The selected phrase is out of range` | Offsets are wrong/stale |
| `The selected phrase is empty or too long` | Fragment is empty or > 500 characters |
| `This text already scores 0...` | Nothing to improve in the detector |
| `DeepSeek did not find different wording` | No different candidate |
| `No suggested replacement lowered the detector score` | All alternatives were equal/worse; edit manually |
| `DeepSeek returned an invalid suggestion` | Malformed model JSON; retry |

AI fix is strict by design: it will not show a suggestion that fails to improve
the detector result.

## Admin login fails

- Confirm the password in `ADMIN_PASSWORD` or `inc/config.local.php`.
- If no password is configured, the admin area is disabled by design.
- A wrong password sleeps one second; repeated attempts are not locked out.
- Clear the site cookies if the session is stale.
- HTTPS is required for the `Secure` cookie to be sent.
- Confirm the server can write sessions (PHP session path).

## Admin save fails

Message: “Could not write data/settings.json.”

- `data/` and `data/settings.json` must be writable by the PHP account.
- `data/settings.json` must be valid JSON; restore a backup if corrupt.
- Do not chmod it world-readable.
- Check disk quota.
- On cPanel, the PHP user is usually the account user; file owner matters.

## The chart is missing

- The chart needs at least two sentences and Chart.js.
- Confirm `assets/vendor/chart.umd.min.js` exists and returns 200.
- Check the browser console for errors.
- The table fallback should still show the data.
- Very short samples intentionally do not produce a useful rhythm chart.

## Share button or AI share links do not work

- **Share** uses the device/browser Web Share API when available. If it is not
  available, the app copies the prompt and text instead.
- If the Web Share sheet opens and you cancel it, no fallback copy is made.
- Clipboard access can be blocked by browser permissions; select the text and
  copy it manually if the status says so.
- The 16 AI links always open the service in a new tab. Prompts that fit within
  an 8,000-character encoded URL are prefilled; longer texts are only copied,
  so paste them into the chat.
- **Gemini, Copilot, Qwen, Liquid AI, LongCat and Arcee do not support URL
  prefill**, so they always open without the prompt and rely on the clipboard.
  Qwen uses `chat.qwen.ai`, not the Chinese `qianwen.com` site.
- Outbound links may be blocked by a pop-up blocker or corporate network.
- These are external services with their own privacy terms.

## Daily limit reached

- Checks and AI actions have separate allowances. A message naming **checks**
  means only the non-AI check allowance is used up; AI actions may still be
  available, and vice versa.
- Limits are per visitor using a signed browser cookie plus the request IP. They
  reset at midnight Australia/Perth, not on a rolling 24-hour timer.
- Clearing cookies alone does not reset the allowance because the IP counter
  remains. This is intentional.
- An administrator can change both limits in **Admin → Settings → Daily free
  limits**. A value of **0** means unlimited.
- This is a cost guard, not an account system; a different browser or IP can
  start a new allowance.

## Version history is missing or restore fails

- The history is carried by the page’s hidden fields, not stored on the server.
  Reloading a clean checker starts a new history.
- **Clear / new check** deliberately drops the history.
- Clearing the textarea and submitting also drops the page-carried history;
  an empty check does not keep the previous versions.
- Restoring an earlier version removes later versions from the log.
- If the page says the version is no longer available, reload and try again;
  the page state is stale.
- A check with edited text starts a new Original; a check with unchanged text
  preserves the current history.

## Scores look wrong

- The score is a weighted signal, not a probability.
- Short text: under 60 words is low confidence; under 220 is moderate.
- The **Detection sensitivity** slider above the text box changes the curve for
  that check; higher is stricter.
- Rule overrides/custom/AI improvements can change results; check
  **Rules & weights** and the rulebook.
- Different modes run different rules; confirm the mode shown in the result.
- A manual/context check does not affect the score.

## Export/import issues

- Import expects an `aidetect-settings` file, format version 1.
- A newer `version` is rejected.
- Preview first; nothing changes until you confirm.
- Merge keeps current sensitivity/simplifier defaults and replaces matching
  entries; replace uses imported values.
- Keep a backup before importing.
- The rulebook snapshot is audit data and is not applied.

## Local server problems

```powershell
php -S 127.0.0.1:8080 -t .
```

- Port 8080 already in use: stop the old PHP process or use another port.
- “Address already in use” is the usual cause.
- `run.cmd` opens a separate server window; closing it stops the app.
- The app has no build step, so there is nothing to compile.

## Tests fail

Run:

```powershell
php tests\smoke.php
php tests\patterns.php
```

`smoke.php` checks sample score bands. If a sample moved outside its expected
band, a score/rule change or admin setting is the likely cause. `patterns.php`
checks positive/negative pattern rules.

Lint all PHP:

```powershell
Get-ChildItem -Recurse -Filter *.php | ForEach-Object { php -l $_.FullName }
```

## Deployment-specific failures

| Symptom | Check |
| --- | --- |
| 500 after upload | PHP version, syntax, includes, error log |
| 403 for the app | Directory permissions / `.htaccess` rules |
| 404 for CSS/JS | `assets/` upload, correct base path |
| Admin saves fail | `data/` writable by PHP |
| Secrets visible | `.htaccess` not honoured or wrong upload path — fix immediately |
| Old CSS/JS | LiteSpeed cache, `asset()` version, hard refresh |
| AI works locally, not live | `inc/config.local.php` key / CA / outbound HTTPS |

See [Deployment guide](deployment-guide.md) for the full procedure.

## Getting more detail

- Server/PHP error log.
- Browser DevTools → Console and Network.
- The JSON error from `fix.php`.
- The exact mode, text length and score shown in the result.
- The current Git commit and rulebook version.

Never paste API keys, admin passwords or full private texts into a bug report.
