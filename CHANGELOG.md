# Changelog

Notable changes to **AI Writing Detector**.

The project does not use tagged releases. Entries are grouped by the dates of
the original development commits, newest first. Rulebook versions are tracked
separately; the current rulebook is **2.0.0**.

## Unreleased

### Added

- A word-pattern check for articles of 50 words or more, blended with the
  rule evidence. Admin can switch it off. The result shows both scores.
- A generic closing-line rule.

### Changed

- Humanise at medium and full strength now writes several versions of each
  sentence and picks the mix against the word patterns. Each changed sentence
  is compared with the original.
- A signed-in admin is not limited on AI actions.
- The scoring formula is fitted on labelled texts. Old cluster floors no
  longer apply.

- Added share buttons for Liquid AI, LongCat and Arcee. All three open with the
  prompt copied to the clipboard because they do not reliably prefill by URL.
- Share buttons now size to their labels instead of stretching to equal-width
  grid columns.
- Reader-level rewrite now retries up to twice, uses stronger young-reader
  wording, and shows an approximate readability grade with an off-target warning.
- Detection sensitivity and simplifier strictness moved from the admin area to
  the public checker as per-request controls.
- The simplifier now has independent **Remove adjectives & adverbs** and
  **Simplify verbs** buttons that each apply one pass.

### Fixed

- Share links now start the clipboard write before opening the external tab, so
  clipboard-only services do not inherit stale clipboard text.
- Share links now prefill normal article-length text; the old 1,500-character
  prompt cap silently disabled prefill for almost every real article. The URL
  is now checked against an 8,000-character encoded limit instead.
- Added bottom spacing to the simplifier “no change” alert.
- Confirmed the simplifier strictness settings reach the DeepSeek prompt.
- Submitting an empty textarea now clears the page-carried version history
  instead of keeping the previous text available.

## 2026-12-12

### Added

- Hidden scoring-internals page at `scoring.php` (noindex, not in navigation)
  describing the score formula, floors, worked examples, and a complete
  rule-by-rule forensic register of how each rule feeds the calculation.
- Text-provenance detection category: zero-width steganography, Unicode Tags,
  VSRMark and C2PA text/HTML wrappers, plus a **Remove hidden marks** cleanup
  action.
- Layer A Unicode catalogue: reserved Default_Ignorable, noncharacters and
  blank-rendering carriers, with script-joiner/emoji preservation in cleanup.
- Installable PWA: manifest, service-worker offline shell, and app icons.
- Web Share Target: share selected phone text straight into the textarea.
- Separate daily free limits for ordinary checks and AI actions, configurable in
  Admin → Settings. Limits use a signed browser cookie plus IP and reset at
  Perth midnight.
- Google AI Mode share button using `google.com/search?udm=50&q=…`.
- Editable **share-to-AI prompt** in Admin → Settings, saved in
  `data/settings.json` and included in settings export/import.
- **Web Share** button using the device share sheet, with clipboard fallback.
- **Version history** with scored Original and rewrite entries, deltas,
  restore, and humaniser strength/findings.
- Reader-level rewrite with a six-stop age/level slider and readability retry.
- Clear/new-check controls and mobile layout improvements.
- Share prompt with anti-AI references and the expand-or-shorten follow-up.
- Full project documentation set under `docs/`.

### Changed

- Version history now sits inside the result score panel.
- Copy-prompt control became the final **Share** button in the share grid.
- Perplexity uses `/search?q=…`; Meta AI uses `?prompt=…`.
- Qwen uses the international `chat.qwen.ai` with clipboard fallback, never the
  Chinese `qianwen.com` site.
- Gemini and Copilot open without URL prefill and rely on the clipboard.
- Hero kicker and description updated; documentation and About page refreshed.

### Fixed

- Share URLs for Perplexity and Meta AI.
- Qwen international URL after an incorrect Chinese-site redirect.
- Scroll offsets under the sticky header.
- Copy actions and rewrite results staying in one place.

### Removed

- Duplicate result-page audience form.
- Duplicate copy, simplify and humanise controls from the score panel.
- Arbitrary text-selection rewrite experiment.
- Copy-summary button and stale result-page actions.
- Rules-page attribution footer and home-page methodology footnote.

## 2026-12-11

### Added

- File uploads for `.txt`, `.md` and `.markdown` files.
- Repetition, jargon and placeholder checks.
- Sentence-rhythm bubble chart with accessible table fallback.
- Admin settings export/import with a validated preview and rulebook snapshot.
- Admin category counts for checked and total rules.
- AI-fix before/after preview, alternative suggestions, no-change detection and
  score-aware retries.
- Humaniser targeting of current findings, with worse rewrites rejected.
- Successful rewrites applied to the checked text, with adjective/verb counts.
- Phrase-level AI rewrite from highlighted text.

### Changed

- AI rule builder decides whether to improve an existing rule or create a new
  one, and shows real pattern data.
- About, footer and hero sections use the full site container.
- Submit button values are preserved while showing the busy state.

### Fixed

- AI-only pattern hits counted correctly.
- Duplicate/incorrect rule counts in the admin overview.

## 2026-12-10

### Added

- Initial plain-PHP AI-writing detector with the Wikipedia **Signs of AI
  writing** rulebook and supplied frequency lists.
- Automatic AI-writing rules, manual context checks, three text modes and
  weighted 0–100 scoring with highlights.
- DeepSeek simplify, humanise and phrase-fix actions.
- Admin settings for sensitivity and rule overrides, custom words/phrases and
  regex rules.
- Editable highlights with hover advice and phrase replacement.
- AI rule drafting and rule coach for built-in and custom rules.
- Live deployment documentation and screenshot.
