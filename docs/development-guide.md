# Development guide

The app is deliberately small: plain PHP files, one CSS file, one JavaScript
file, no framework, no package manager and no build step.

## Requirements

- PHP **8.3+** (live host runs 8.4)
- extensions: `mbstring`, `curl`, `pcre`
- a CA bundle is included at `inc/cacert.pem`
- no database or Composer install

Optional for local work:

- Node.js for HTTPS/API checks (the local sandbox has used Node for this);
- a browser with `<dialog>` support;
- Chart.js is already vendored.

## Run locally

Double-click `run.cmd`, or:

```powershell
php -S 127.0.0.1:8080 -t .
```

Open <http://127.0.0.1:8080/>.

`run.cmd` starts the PHP server and opens the browser. Close the server window
to stop it.

## Configuration

`inc/config.php` returns the base configuration:

```php
[
    'app_name' => 'AI Writing Detector',
    'timezone' => 'Australia/Perth',
    'rulebook_version' => '2.0.0',
    'max_chars' => 60000,
    'max_words' => 12000,
    'deepseek' => [
        'api_key' => '...', // server-side only
        'endpoint' => 'https://api.deepseek.com/chat/completions',
        'model' => 'deepseek-flash',
        'timeout' => 60,
        'max_chars' => 6000,
        'ca_bundle' => __DIR__ . '/cacert.pem',
    ],
    'admin' => ['password' => '...'],
]
```

`inc/config.local.php` is optional, git-ignored and merged last. It is the
normal place for production secrets:

```php
<?php
return [
    'deepseek' => ['api_key' => '...'],
    'admin' => ['password' => '...'],
];
```

The DeepSeek key is read from `DEEPSEEK_API_KEY` first, then `~/.dsh/.env`,
then `inc/config.local.php`. The admin password uses the same order. Never
commit either value and never print them in logs.

## File layout

```text
index.php               public form, upload, analyse, simplify, humanise, history
admin.php               auth, settings, rules, custom rules, AI coach, backup
fix.php                 JSON endpoint for one AI-fixed fragment
rules.php               public rulebook
about.php               method, privacy, limitations
.htaccess               no directory listing; blocks local secrets
run.cmd                 local server + browser launcher

inc/
  bootstrap.php         config, e(), js(), chars(), post_string(), header/footer
  config.php            base config
  config.local.php      optional secrets (git-ignored)
  detector.php          analyser, scoring, structural checks, sentence series
  word_patterns.php     second score from common words and word pairs
  humanise.php          humaniser: locks, sentence versions, checks and repairs
  rules.php             loads rule groups, manual checks, ineffective indicators
  rules/                one PHP file per rule category
  data.php              loads phrase/word/filler/lexicon/slop data
  data/                 JSON/PHP source lists
  render.php            finding cards and highlighted text
  samples.php           built-in examples
  upload.php            in-memory text upload validation
  settings.php          JSON settings store and rulebook merge
  admin_import.php      export/import validation and snapshots
  deepseek.php          server-side DeepSeek client and prompts
  cacert.pem            Mozilla CA bundle
  .htaccess             denies direct access to includes

data/
  .htaccess             denies direct access
  settings.json         admin state (created at runtime, not committed)

assets/
  style.css             all styling (light/dark, responsive)
  app.js                counter, dialogs, chart, share/copy, admin controls
  favicon.svg
  vendor/chart.umd.min.js
  vendor/CHARTJS-LICENSE.md

tests/
  smoke.php             sample score bands and endpoint checks
  patterns.php          positive/negative pattern checks

tools/
  build_phrases.py      rebuild the phrase JSON from the source list
  build_slop.py         rebuild the slop JSON from raw wikitext
  audit-rules.php       report rules with/without effective patterns

screenshots/            handover previews
```

## Request flow

### Public check

1. `index.php` requires `bootstrap.php`, `detector.php`, `render.php`,
   `samples.php`, `deepseek.php` and `upload.php`.
2. POST fields are read with `post_string()`.
3. An upload, if present, replaces the text after validation.
4. `analyse_text($text, $mode, $sensitivity)` loads the rulebook, runs the
   rules and, for a long enough article, the word-pattern check.
5. The result page uses `render_marked_text()` and finding helpers.
6. If simplify or humanise was requested, `humanise_text()` or the simplifier
   produces the rewrite, it is analysed, and it replaces the main text before
   rendering when it is better.
7. Version history is decoded from the hidden `history` field and written back
   after each successful rewrite. `action=restore` truncates the list and
   re-analyses the selected version. The history is never stored server-side.

### Admin

1. `admin.php` starts a dedicated session (`aidetect_admin`).
2. Login compares the posted password with the configured value.
3. Admin POSTs require the session CSRF token.
4. Settings are saved to `data/settings.json`.
5. `rulebook()` merges overrides, custom rules and AI improvements at request
   time.

### AI fix

`fix.php` accepts POST, validates the slice, loads the detector and DeepSeek
client, generates candidates and returns JSON. See [API reference](api-reference.md).

## Coding conventions

- Start every PHP file with `declare(strict_types=1);`.
- Escape all HTML output with `e()`; use `js()` only for inline JS values.
- Read POST with `post_string()`; never trust raw `$_POST`.
- Keep request handling, data access and rendering separate.
- Use prepared statements only if a database is introduced; this app has none.
- Prefer semantic HTML and native controls (`fieldset`, `label`, `dialog`).
- Keep CSS in `assets/style.css` and JS in `assets/app.js` unless a feature
  clearly needs a separate file.
- Use the existing serif/sans variables and light/dark tokens.
- Do not add a framework or build step for a small feature.
- Preserve the no-storage rule: submitted text must not be written to disk.

## Adding a rule

1. Pick the category file in `inc/rules/`.
2. Add a rule array with a unique `id`, title, summary, advice, weight, modes,
   source, examples and either `patterns` or `check`.
3. If using a structural check, add the function in `inc/detector.php` and
   dispatch it by the `check` name.
4. Add at least one positive and one negative test to `tests/patterns.php`.
5. Run:

```powershell
php -l inc\rules\yourfile.php
php tests\patterns.php
php tests\smoke.php
```

6. Bump `rulebook_version` in `inc/config.php` if the rulebook meaning changes.
7. Update `rules.php` content automatically — it reads the rulebook; no
   separate rule page edit is needed.

Data-driven lists:

- phrases: `inc/data/ai_phrases.json`
- words: `inc/data/ai_words.php`
- fillers: `inc/data/ai_fillers.php`
- lexicon: `inc/data/ai_lexicon.php`
- slop: `inc/data/ai_slop.json`

`tools/build_phrases.py` and `tools/build_slop.py` rebuild the JSON from source
material. Check the generated diff before committing.

## Adding a detector check

Structural checks live in `inc/detector.php`. A check function receives the
text/stats/rule as needed and returns a result shape with `hits`, `count`,
`strength`, optional `note` and a summary. Look at existing checks such as
`detect_repetition_ngrams()`, `detect_word_frequency()` and the structural
checks before adding one.

## Tests

```powershell
php tests\smoke.php
php tests\patterns.php
```

`smoke.php` checks sample score bands and key rules. `patterns.php` checks
positive/negative patterns. Both exit non-zero on failure.

Lint all PHP:

```powershell
Get-ChildItem -Recurse -Filter *.php | ForEach-Object { php -l $_.FullName }
```

Optional rule audit:

```powershell
php tools\audit-rules.php
```

It lists rules with no effective patterns; structural checks are expected there.

## Editing the admin settings schema

When adding a setting:

1. Add a default in `settings_defaults()`.
2. Clamp it in `load_settings()` and `save_settings()`.
3. Add an accessor such as `setting_*()`.
4. Add it to the admin form and save action.
5. Add it to `admin_validate_import_settings()` and the export automatically
   picks it up from `load_settings()`.
6. Update the merge behaviour if it should be preserved on merge.
7. Add a test or manually save/reload the admin page.

## Working with DeepSeek

`inc/deepseek.php` is the only network client. It uses cURL with the bundled CA
bundle, a server-side key and a timeout. Prompts must:

- preserve facts, names, numbers, quotations and citations;
- forbid invented facts;
- return only the requested text/JSON;
- keep the output within limits.

The **simplifier** uses the two public strictness values and may retry with
leftover descriptive words. The **humaniser** is in `inc/humanise.php`. It
locks quotations, links and citations, writes sentence versions, picks the
mix against the word patterns, and checks each changed sentence. Light
strength and short texts still use the older draft path. **AI fix** is
score-aware and rejects candidates that do not improve the detector result. **Reader-level rewrite** uses
`deepseek_audience()` and the six levels in `audience_levels()` (5, 10, 15, 20,
Pro, Uni); it is not score-gated because the goal is readability.
`audience_readability_profile()` makes a rough Flesch-grade estimate and
`audience_readability_feedback()` triggers one simplification retry for the
age levels. `audience_style_feedback()` catches empty phrases such as
“valuable insight” or “comprehensive overview”. The prompt is applied before
the retry and no rewrite is stored.

Never add a browser-side API key or call DeepSeek directly from JavaScript.

## Debugging

- Check the PHP server console for warnings.
- Use `php -l` first for parse errors.
- A blank page usually means a fatal error; enable PHP error display locally.
- A 403 on `inc/` or `data/` is expected.
- DeepSeek problems are logged as user-facing errors, not keys.
- Asset changes use `asset()` cache-busting; hard-refresh if CSS/JS looks stale.

## Related docs

- [Deployment guide](deployment-guide.md)
- [API reference](api-reference.md)
- [Security and privacy](security-and-privacy.md)
- [Troubleshooting](troubleshooting.md)
