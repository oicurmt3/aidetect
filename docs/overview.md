# Overview

The AI Writing Detector is a plain-PHP web app that checks text for the
stylistic signs described in Wikipedia’s **Signs of AI writing** field guide
and several supplied frequency lists. It highlights each match, groups
findings by category and produces a weighted 0–100 signal score.

It is a reading aid. It does **not** prove that text was written by AI, and the
score is not a probability.

## What it is for

Use it to:

- review an article, draft, talk comment or edit summary before publishing;
- see which phrases and constructions triggered a finding;
- replace a highlighted phrase manually or ask DeepSeek for a contextual fix;
- remove decorative adjectives and simplify verbs;
- try a full humanising rewrite at a chosen strength;
- record an admin preference for how aggressive the simplifier should be.

It is not a plagiarism checker, a fact checker, a citation verifier or a
verdict machine. Several checks are deliberately context-only and must be
reviewed by a person.

## Main features

### Public checker

- Three modes: **Article or draft**, **Comment or reply** and **Edit summary**.
- Paste text or upload a `.txt`, `.md` or `.markdown` file.
- Installable PWA with a Web Share Target: share selected phone text straight
  into the text box.
- Per-check controls for detection sensitivity and simplifier strictness.
- Detects hidden provenance/watermark signals (zero-width steganography,
  Unicode tags, VSRMark, C2PA wrappers) and can strip the invisible characters.
- **Send this text to another AI** buttons under the text area copy the
  humanising prompt and current text, then open ChatGPT, Claude, Grok,
  Perplexity, Gemini, Google AI Mode, Meta AI, Copilot, Mistral, Qwen, DeepSeek,
  Kimi or GLM, plus Liquid AI, LongCat and Arcee. Prompts that fit within an
  8,000-character encoded URL can be prefilled for ChatGPT, Claude, Grok,
  Perplexity, Google AI Mode, Meta AI, Mistral, DeepSeek, Kimi and GLM; Gemini,
  Copilot, Qwen, Liquid AI, LongCat and Arcee open without prefill, so the prompt
  is copied to paste. Qwen uses the international `chat.qwen.ai`.
  **Share** opens the device share sheet where supported, otherwise it copies
  the combined prompt to the clipboard.
- 80 automatic rules across content, language, phrases, words, fillers,
  lexicon, slop patterns, style, meta/comment language, markup and citations,
  edit-summary formulas, historical tells and human-writing signals.
- 14 manual context checks on the rulebook page.
- Weighted score with 0–100 bands, confidence notes for short samples and a
  sentence-rhythm chart with a table fallback.
- Interactive highlighted text: hover for the rule, advice and suggested
  replacement; click to open an editor for that phrase.
- **Remove adjectives & simplify verbs**, **Humanise** and a **reader-level
  rewrite** with an age/level slider (5, 10, 15, 20, Pro, Uni), all using
  DeepSeek.
- **AI fix** inside the phrase editor, with a Before/After sentence preview,
  alternatives and the detector score before and after.
- **Version history** inside each result’s score panel: every rewrite, its score
  and a **Restore** button. Restoring an earlier version drops later steps. The
  log is carried in the page’s POST data, not stored on the server.
- **Copy text / Copy rewrite** next to the field and a reset control for a new check.

### Admin area

- Password sign-in with CSRF-protected forms.
- Daily free limits for checks and AI actions.
- Editable share-to-AI prompt.
- Enable/disable built-in rules and change their weights.
- Add literal word/phrase rules or custom PCRE rules.
- AI rule coach for an existing rule, and an AI rule builder for a new one.
- Export/import settings as JSON, with a complete read-only rulebook snapshot.
- AI improvements stored separately from admin overrides.

## Technology

| Layer | Choice |
| --- | --- |
| Server | PHP 8.3+ (live host: PHP 8.4) |
| Framework | None |
| Database | None |
| Build step | None |
| HTML | Semantic HTML, forms and `<dialog>` |
| CSS | One stylesheet, light/dark via `prefers-color-scheme` |
| JavaScript | One vanilla script, progressive enhancement |
| Charts | Chart.js 4.4.9, self-hosted |
| AI | DeepSeek `deepseek-flash`, server-side only |
| Storage | `data/settings.json` for admin state only |

Required PHP extensions: `mbstring` and `curl` (plus the standard `pcre`).
The bundled `inc/cacert.pem` provides a CA store for HTTPS on Windows.

## Public routes

| Route | Purpose |
| --- | --- |
| `index.php` / `./` | Checker form and result page |
| `rules.php` | Full rulebook, examples, modes and manual checks |
| `about.php` | Method, privacy and limitations |
| `fix.php` | JSON endpoint for AI fix (POST) |
| `admin.php` | Admin sign-in and tabs |

There are no other public endpoints. `inc/` and `data/` are denied by
`.htaccess`.

## Architecture

```text
Browser
  │
  ├─ index.php ──► inc/detector.php ──► inc/rules.php + inc/data.php
  │                     │                    │
  │                     │                    └─ inc/rules/*.php
  │                     │                    └─ inc/data/*
  │                     └─ score, findings, highlights, sentence series
  │
  ├─ fix.php ────► inc/detector.php + inc/deepseek.php
  │
  ├─ admin.php ──► inc/settings.php ──► data/settings.json
  │                     └─ applies overrides, custom rules and AI improvements
  │
  └─ rules.php / about.php ──► shared header/footer helpers
```

Request handling and rendering are separate:

- `inc/bootstrap.php` loads config and helpers (`e()`, `cfg()`, `post_string()`).
- `inc/detector.php` contains the analyser, scoring and structural checks.
- `inc/rules.php` loads the rule groups, manual checks and caveats.
- `inc/render.php` renders findings and highlighted text.
- `inc/deepseek.php` is the only code that talks to DeepSeek.
- `index.php` handles the public form, upload, simplify and humanise.
- `admin.php` handles admin authentication, settings and rule editing.

## Data flow: a check

1. The browser POSTs `mode`, `text` and optionally an uploaded file.
2. `index.php` validates the upload and the text limits.
3. `analyse_text()` loads the rulebook with admin overrides, runs every rule
   valid for the mode and collects hits.
4. Hits become findings with weights, counts, advice and categories.
5. Rule points, starting points and human-writing signals become evidence. For
   an article of 50 words or more, that evidence is blended with a word-pattern
   check. Minimum scores then apply, and the result is clamped to 0–97.
6. The result page renders the score band, the two check scores when used,
   findings, categories, sentence chart and highlighted text.
7. The text is held in memory for the request and is not stored.

## Data flow: AI actions

- **Simplify** sends the text to `deepseek_simplify()` with the two admin
  strictness values, receives a plain-text rewrite, optionally retries when
  descriptive words remain, analyses the result and loads it into the checker.
- **Humanise** runs `humanise_text()`. Light strength edits flagged sentences.
  Medium and full write several versions of each sentence, pick the mix with
  the lowest word-pattern value, and check each changed sentence. A rewrite is
  shown only if it beats the original.
- **Reader-level rewrite** sends the text and the selected target to
  `deepseek_audience()`; the result is analysed and loaded into the checker with
  a score comparison. The target is a six-stop slider: 5, 10, 15, 20, Pro, Uni.
- **AI fix** sends one fragment and its context to `fix.php`; the server
  generates alternatives, evaluates each in the full text, rejects any that do
  not improve the detector result, and returns the best one.

## Files

See [Development guide](development-guide.md#file-layout) for the full tree.

## Limits and honest caveats

- Scores are signals, not proof. A human can score high; a cleaned-up AI draft
  can score zero.
- Short samples cannot support rhythm or density claims; confidence is marked
  low below 60 words and moderate below 220 words.
- Manual/context checks are not scored.
- AI rewrites can change meaning, drop a fact or damage a citation. Always
  compare with the original and check names, numbers and quotations.
- The AI actions spend DeepSeek tokens. Free daily limits are configurable in
  the admin area and counted separately from ordinary checks.
- The simplifier’s strictness sliders guide the model; they are not a
  deterministic filter.

## Related docs

- [User guide](user-guide.md)
- [Admin guide](admin-guide.md)
- [Detection and scoring](detection-and-scoring.md)
- [Security and privacy](security-and-privacy.md)
