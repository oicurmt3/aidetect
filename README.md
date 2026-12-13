# AI Writing Detector

A plain-PHP web app that checks text against the signs of AI writing in
Wikipedia’s **Signs of AI writing** field guide and several supplied
frequency lists. Paste an article, draft, talk comment or edit summary; it
highlights matches, groups them by category and gives a weighted 0–100
signal score. It is an installable PWA: on a phone you can select text in any
app, share it to **AI Writing Detector**, and it lands in the text box. Web Share
Target works on Chromium browsers; iOS Safari can install the app but not add
the share-sheet target.

It also has a **Remove adjectives & simplify verbs** button, a **Humanise**
control with a 0–100 strength slider, and a reader-level rewrite with an
age/level slider (5, 10, 15, 20, professional or university). All three use
DeepSeek. The API key stays on the server.

You can paste text or upload a `.txt`, `.md` or `.markdown` file. Uploads are
read once, never written to disk and analysed through the same rulebook.

Under the text field, **Send this text to another AI** buttons copy a
humanising prompt plus the current text and open the chosen service — ChatGPT,
Claude, Grok, Perplexity, Gemini, Google AI Mode, Meta AI, Copilot, Mistral, Qwen, DeepSeek,
Kimi or GLM, plus Liquid AI, LongCat and Arcee. Prompts that fit within an
8,000-character encoded URL can be prefilled for ChatGPT, Claude, Grok,
Perplexity, Google AI Mode, Meta AI, Mistral, DeepSeek, Kimi and GLM; Gemini,
Copilot, Qwen, Liquid AI, LongCat and Arcee open without prefill, so the prompt
is copied to paste. Qwen uses the international `chat.qwen.ai`.
**Share** opens the device share sheet where supported, otherwise it copies the
combined prompt to the clipboard.

An **admin area** at `/admin.php` controls detection sensitivity, simplifier
strictness for adjective removal and verb simplification, the share-to-AI
prompt, daily free limits for checks and AI actions, rule toggles and weights,
custom words/phrases, regex rules and an AI rule builder. Analysed text is interactive: hover a highlight for details, click
to replace that phrase, or ask DeepSeek to fix just that fragment.

It is deliberately honest about what it is: a reading aid, not a polygraph.

## Live

- App: <https://sandgroper.net/aidetect/>
- Source: <https://github.com/oicurmt3/aidetect>

## Documentation

The full documentation set lives in [`docs/`](docs/README.md):

- [Overview](docs/overview.md) — features, technology and architecture
- [User guide](docs/user-guide.md) — checking text, results, edits and rewrites
- [Admin guide](docs/admin-guide.md) — settings, rules, AI coach and backups
- [Detection and scoring](docs/detection-and-scoring.md) — rulebook, floors and bands
- [Development guide](docs/development-guide.md) — local setup, structure and tests
- [Deployment guide](docs/deployment-guide.md) — cPanel, configuration and rollback
- [Security and privacy](docs/security-and-privacy.md) — data handling and threat model
- [API reference](docs/api-reference.md) — `fix.php` and route contracts
- [Troubleshooting](docs/troubleshooting.md) — common failures and fixes
- [Changelog](CHANGELOG.md) — dated development history


## Run it

Double-click `run.cmd`, or:

```powershell
php -S 127.0.0.1:8080 -t .
```

Then open <http://127.0.0.1:8080/>.

No database, no composer install, no build step. PHP 8.3+ with `mbstring`,
`pcre`, and `curl` (with a CA bundle) is all it needs.

## Rewrite and humanise

The rewrite and humanise buttons POST the text to this server, which calls
`https://api.deepseek.com/chat/completions` with `deepseek-chat`. The key is
read from, in order:

1. `DEEPSEEK_API_KEY` in the environment.
2. `DEEPSEEK_API_KEY` in `~/.dsh/.env` (local development).
3. `deepseek.api_key` in `inc/config.local.php` (server).

The key is never printed or sent to the browser.

**Simplify** removes decorative adjectives and adverbs and replaces inflated
verbs with plain ones. Two admin sliders control how aggressive the AI is at
removing adjectives/adverbs and at simplifying verbs (0–100, default 50 each).
These guide the model rather than acting as a hard filter.
**Humanise** takes a 0–100 strength:

- 0–20 minimal: fix the clearest AI words and filler.
- 21–40 light: also remove transitions and triads.
- 41–60 balanced: rewrite formulaic openings and conclusions.
- 61–80 strong: restructure most sentences and simplify vocabulary.
- 81–100 maximum: rewrite substantially in plain prose.

The humaniser receives the current findings, so it can target the phrases the
detector actually flagged. It retries once if the first rewrite does not
improve the score. A rewrite is only shown if it beats the original; otherwise
the page says no improvement was found instead of showing a worse version.
The simplifier is not score-gated: it always applies its result when the text
changed, because it only promises to remove decorative adjectives and adverbs.
Its card shows the score and counts of adjectives/adverbs removed and verbs
simplified, based on the words changed.

**Reader-level rewrite** uses a six-stop age/level slider (5, 10, 15, 20, Pro,
Uni). It asks DeepSeek to keep the facts and citations while matching that
reading level. For the age levels the server also makes a rough readability
check and retries once if the draft is still too complex. The rewritten
version is loaded into the checker with a score comparison. **Copy text /
Copy rewrite** sits next to the text-field label.

Successful rewrites are loaded into the checker automatically, with a banner
showing the score before and after and a **Version history** link. The history
lists each step with its score and keeps the original at the top; restoring an
earlier version drops the later steps. The history is carried in the page’s
POST data, not stored on the server. The result page then shows the rewritten
text and its remaining highlights.

The simplifier, humaniser and reader-level prompts preserve names, numbers,
quotations, citations and markup, and are told not to invent facts. The
current humanised history entry also shows the strength, the detector’s score
before and after, and any rules still flagged.

A CA bundle ships in `inc/cacert.pem`; PHP on Windows usually has none. On
the host, the system CA store also works.

**Cost and abuse:** every rewrite, humanise or AI-fix action spends tokens on
your DeepSeek account. The reader-level action may make a second call for the
readability retry. If this is deployed publicly, add rate limiting or put the
actions behind an admin check. The local app has neither.

## Admin

Open `/admin.php` and sign in with the admin password.

Set the password in one of these places:

1. `ADMIN_PASSWORD` in the environment or `~/.dsh/.env`.
2. `'admin' => ['password' => '…']` in `inc/config.local.php`.

The admin area can:

- change **detection sensitivity** (the score curve), default 50;
- edit the **share-to-AI prompt** used by the external service buttons and
  **Share**, up to 2,000 characters;
- set separate **daily limits** for ordinary checks and AI actions;
- disable built-in rules and change their weights;
- add literal words/phrases as a custom rule;
- add custom PCRE rules;
- run an **AI rule coach** on any built-in or custom rule: DeepSeek proposes clearer guidance, extra patterns, a weight, positive examples and likely false positives; you review and apply it, and can remove it later;
- use the **AI rule builder**: describe a pattern and DeepSeek first decides whether it belongs in an existing rule or is genuinely new. If it overlaps, it routes you to that rule’s coach; otherwise it prefills the new-rule form with a draft you can review;

Admin state lives in `data/settings.json`, denied by `data/.htaccess` and
git-ignored. No submitted text is stored there. AI improvements are kept
under `ai_rules` in the same file; an explicit admin weight still overrides
the AI's suggested weight. The human-signal rule is kept out of AI
improvement because it is negative evidence and must stay inverted.

For data-driven rules, the coach reads the real lists — the 15 high-frequency
words, filler groups, phrase tiers and lexicon — so it shows their patterns
instead of an empty pattern box. Structural rules that have no regex list
(sentence uniformity, heading levels, reference errors and so on) show their
detector, evidence and examples instead; AI-added patterns run as an extra
layer beside the structural check.

### Export and import

**Admin → Export / import** downloads a JSON file containing the sensitivity,
simplifier strictness, daily free limits, share prompt, rule overrides, custom
rules and AI improvements. It never contains the DeepSeek key, the admin
password or submitted text.

The file also includes `rulebook_snapshot`: a complete read-only snapshot of
every effective rule, including disabled built-ins, current weights, guidance,
native patterns and AI-added patterns. It is useful for auditing or
diffing a site. Import ignores the snapshot and applies only the settings and
custom rules, because the built-in definitions live in the code.

Importing shows a preview with counts and custom-rule titles first. You then
choose **Replace current settings** or **Merge into current settings**;
nothing changes until you confirm. Merge keeps the current sensitivity,
simplifier strictness, daily free limits and share prompt, and replaces matching
rule/custom-rule entries.

## Interactive highlights

On a result page, hover a highlight to see the rule, its advice and any
suggested replacement. Click or press Enter to open an editor for that exact
phrase. **Apply & re-check** replaces the slice in the text and runs the
analysis again. **AI fix** asks DeepSeek to rewrite only that fragment in
context, returning a suggestion you can edit first; the dialog shows the
detector score and offers alternative suggestions.

## AI fix endpoint

`fix.php` accepts POST fields `text`, `start`, `end`, `rule`, `advice`,
`replacement`, `mode` and returns JSON
`{ok, suggestion, alternatives, reason, score_before, score_after}` or
`{ok:false, error}`. It only accepts text up to 6,000 characters and a fragment
up to 500 characters. The prompt is score-aware: it receives the current
detector score and flagged phrases, requires a drop-in replacement different
from the selected fragment, and the server rejects any option that does not
lower the detector score. It retries once with the rejected options and their
scores. The dialog shows a Before/After sentence preview, the detector change,
and an **Another suggestion** button when more than one option is available.

## What it checks

- **70 automatic rules** across content, language, style, meta/comments,
  markup and citations, edit summaries, historical tells and human-writing
  signals — including all **100 phrases** from the frequency study of
  3.3 million texts, the **15 individual high-frequency words**, the
  **32 filler/transition/buzzword phrases**, a curated **AI lexicon** from
  the supplied list, repeated-phrase detection, a low-weight business/data
  jargon check, and the **120 patterns** from Simon Hoiberg’s AI Slop list
  (MIT), grouped into nine weighted checks.
- A **sentence rhythm chart** showing sentence position, length, weighted
  signal and dominant category, with a table fallback.
- **14 context-only checks** that need a person: dead links, DOI resolution,
  a sudden style change, permissions gaming and so on.
- **Ineffective indicators** the guide warns against, listed on the rulebook
  page so they are not used as evidence.

See <http://127.0.0.1:8080/rules.php> for every rule, its weight, examples and
which input modes it runs in.

## How the score works

Each rule has a weight from 1 to 10. One match earns part of the weight;
repeated or clustered matches earn more. Weighted evidence is mapped to
0–100 with a curve. Human-writing signals subtract a little.

- A refusal, a knowledge-cutoff disclaimer or an exposed chatbot citation
  token sets the score to at least 88 — those are almost conclusive.
- A URL containing `utm_source=chatgpt.com` (or similar vendor parameter)
  sets it to at least 80. It proves chatbot involvement in finding the link,
  not that the prose was generated.
- Several stacked canned-compliance formulas in a comment or edit summary
  set a floor of 65.
- Two phrases from the 100-phrase research list set a floor of 45 (55 with
  a top-20 phrase); three set 55 (65 with a top-20 phrase).
- Two of the 15 high-frequency words set a floor of 40, three 50, four 60,
  and five or more 70.
- Two filler or buzzword phrases set a floor of 45; three set 55. Four
  formal transitions set a floor of 40.
- Three lexicon words or two lexicon phrases set a floor of 45; five words
  or three phrases set 55.
- Four or more LinkedIn/social-media slop hooks set a floor of 60.
- The score is **not a probability**. A careful human can score high; a
  cleaned-up AI draft can score zero.

## Files

```
index.php              form, POST handling, result page
admin.php              settings, rule weights, custom rules, AI rule builder
fix.php                JSON endpoint: AI rewrite of one selected fragment
rules.php              the complete rulebook
about.php              method, privacy, limitations
inc/bootstrap.php      e(), config, header/footer
inc/config.php         app name, limits, timezone
inc/detector.php       the analyser, scoring and structural checks
inc/settings.php       JSON store for admin settings and custom rules
inc/upload.php         validates and reads .txt/.md uploads in memory
inc/deepseek.php       server-side DeepSeek rewrite/fix client
inc/cacert.pem         Mozilla CA bundle for HTTPS on Windows
inc/data.php           loads the phrase and slop JSON, builds regexes
inc/data/ai_phrases.json  phrase, multiplier, example, tier
inc/data/ai_words.php     15 words, multipliers, replacements
inc/data/ai_fillers.php   32 filler/transition/buzzword phrases
inc/data/ai_lexicon.php   curated words, phrases, specifics, style notes
inc/data/ai_slop.json     120 patterns with descriptions/examples
inc/render.php         result rendering helpers
inc/samples.php        built-in example texts
inc/rules.php          loads the rule groups, context checks, caveats
inc/rules/*.php        rule definitions by category
docs/                  full documentation set
tests/smoke.php        sample-level regression tests
tests/patterns.php     positive/negative tests for the new pattern rules
data/.htaccess         denies direct access to admin state
data/settings.json     admin state (created at runtime, git-ignored)
assets/style.css       all styling (light/dark, responsive)
assets/app.js          counter, dialogs, chart, share/copy, admin controls
assets/favicon.svg     favicon
assets/vendor/chart.umd.min.js  Chart.js 4.4.9 (MIT), self-hosted
assets/vendor/CHARTJS-LICENSE.md Chart.js licence
tools/build_phrases.py rebuilds the phrase JSON from the source list
tools/build_slop.py    rebuilds the 120-pattern JSON from raw wikitext
screenshots/           preview images used in the handover
run.cmd                local PHP server
.htaccess              no directory listing; blocks local config files
inc/.htaccess          denies direct access to includes
```

## Privacy

The pasted text is checked in memory and discarded when the request ends.
Nothing is written to disk or a database.

Admin settings store only detection/simplifier settings, daily free limits, the
share prompt, rule overrides and custom rule definitions in
`data/settings.json`, never submitted text. The public checker sets one signed
functional cookie to enforce the daily limit; it contains no article text or
personal details. Admin login uses a separate session cookie.

If you press a rewrite, humanise, reader-level or AI-fix button, that text is
sent to DeepSeek for that one request. It is not stored here. There are no
analytics or tracking. The **Send this text to another AI** buttons only copy
text and open an outbound link when you click them.

Daily limit counters live in `data/usage-limits.json` as hashed browser and IP
identities. They are deleted/reset at Perth midnight and never contain text.

The admin area stores rule overrides and custom rules in
`data/settings.json` (no submitted text). Admin login uses one session cookie.

## Deploying to cPanel

Copy the project into the account’s web root (for example
`/home/perthrel/sandgroper.net/aidetect/`). The `inc/.htaccess` and root
`.htaccess` already deny direct access to includes and hide local config
files. No MySQL database is required.

Set the DeepSeek key in `inc/config.local.php`:

```php
<?php
return ['deepseek' => ['api_key' => 'sk-…']];
```

That file is git-ignored. If the rewrite is public, add rate limiting; the
button spends real tokens.

## Tests

The built-in samples are the quickest check:

```powershell
php tests\smoke.php
php tests\patterns.php
```

Expected: the AI-style article and Markdown paste score high, the
human-written article scores 0, the canned comment/edit summary score in
the “Strong” band, and the positive/negative pattern checks pass.

Lint every PHP file:

```powershell
Get-ChildItem -Recurse -Filter *.php | ForEach-Object { php -l $_.FullName }
```

## Credits

Rulebook based on [Wikipedia:Signs of AI writing](https://en.wikipedia.org/wiki/Wikipedia:Signs_of_AI_writing)
by Wikipedia contributors (CC BY-SA 4.0), the 100-phrase frequency list
supplied for this project, Simon Hoiberg’s
[AI Slop Detector](https://github.com/FeedHive/ai-slop-detector) (MIT) as
reproduced in [User:Guy Macon/AI Slop Detection](https://en.wikipedia.org/wiki/User:Guy_Macon/AI_Slop_Detection),
and the related essay. Business/data jargon coverage adapted from
[halans/ai-pattern-detection](https://github.com/halans/ai-pattern-detection) (MIT).
The sentence chart uses [Chart.js](https://www.chartjs.org/) 4.4.9 (MIT), self-hosted.
Descriptions are paraphrased. Not affiliated with Wikipedia or the Wikimedia Foundation.
