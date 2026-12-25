# User guide

This guide is for anyone using the public checker. No account is needed and
nothing you paste is stored.

## 1. Open the checker

Go to <https://sandgroper.net/aidetect/> (or your local URL, normally
<http://127.0.0.1:8080/>).

## 2. Choose what you are checking

| Mode | Use it for | Automatic rules |
| --- | --- | --- |
| **Article or draft** | Prose, drafts, user pages, documentation | 74 |
| **Comment or reply** | Discussion/talk-page comments, replies | 70 |
| **Edit summary** | Short descriptions of an edit | 41 |

The mode changes which rules run. A comment check adds conversational and
customer-service-tone checks; a summary check adds canned edit-summary
formulas. Pick the closest match. Word patterns apply only in article mode.
The card counts are the number of automatic rules for that mode and can change
if an admin adds a custom rule.

## 3. Add text

You can paste into the text box or choose a file:

- `.txt`, `.md` or `.markdown`;
- up to **512 KB**;
- valid UTF-8;
- a file replaces the pasted text;
- the upload is read once and not written to disk.

Pasted text is limited to **60,000 characters / 12,000 words**. A counter under
the field shows the current size.

### Install and share from your phone

This is an installable PWA with a **Web Share Target**:

1. Open the app in your phone browser.
2. Use the browser menu → **Add to Home Screen** (the exact wording varies).
3. In any other app, select text and choose **Share**.
4. Pick **AI Writing Detector** from the share sheet.

The selected text opens in the text box, ready for **Check the text**. It is not
checked automatically.

Web Share Target is supported by Chromium-based browsers (for example Android
Chrome and Edge). iOS Safari can install the app, but does not currently offer
the same share-sheet target; paste the text there instead.

### Send it to another AI

Under the text field, **Send this text to another AI** has buttons for ChatGPT,
Claude, Grok, Perplexity, Gemini, Google AI Mode, Meta AI, Copilot, Mistral,
Qwen, DeepSeek, Kimi, GLM, Liquid AI, LongCat and Arcee.

Each button:

1. copies this prompt plus the current text to the clipboard:
   > Rewrite the text below to make it more human-like and less AI-like, and make it flow better, using the anti-AI principles according to https://en.wikipedia.org/wiki/Wikipedia:Signs_of_AI_writing and https://en.wikipedia.org/wiki/User:Guy_Macon/AI_Slop_Detection. At the end, ask me: “Would you like me to 1. expand this, or 2. shorten this?”
2. opens the chosen service in a new tab.

Prompts are prefilled in the service’s URL when the full link fits within a safe
8,000-character encoded limit:
ChatGPT, Claude, Grok, Perplexity, Google AI Mode, Meta AI, Mistral, DeepSeek,
Kimi and GLM. Gemini, Copilot, Qwen, Liquid AI, LongCat and Arcee open without
a prefill, so the prompt is copied for you to paste. Qwen uses the international
`chat.qwen.ai`, not the Chinese `qianwen.com` site. Longer texts are copied for
every service. **Share** opens
your device’s share sheet where Web Share is supported, and otherwise copies
the prompt and text to the clipboard. The prompt can be edited in
**Admin → Settings → Share to AI prompt**; the current text is appended after it.
The app itself does not send anything to those services — you open the service
and paste there. Their privacy terms apply.

## 4. Run the check

Two controls above the text box tune this check:

- **Detection sensitivity** (0–100, default 50) changes the score curve. Higher
  values make the same evidence produce a higher score. It does not change which
  rules run.
- **Simplifier strictness** — **Remove adjectives & adverbs** and **Simplify
  verbs** (both 0–100, default 50) — controls how aggressive the AI simplifier
  is. They do not affect the detector score.

Click **Check the text**. The page reloads to the result section.

The report shows:

- the **0–100 signal score** and band;
- the number of words, automatic checks and response time;
- a confidence note for short samples;
- findings grouped by category, with weight bars, counts, examples and advice;
- a sentence-rhythm chart (with a table fallback);
- the marked-up text with every match highlighted.

The text is held in memory for the request only.

### Daily limits

Free use has two separate daily allowances per visitor:

- **Checks** — ordinary checks, restores and uploads; default 100 per day.
- **AI actions** — simplify, humanise, reader-level rewrite and AI fix; default
  10 per day.

They are counted independently. The allowance uses a signed browser cookie plus
the request IP, resets at midnight Perth time, and can be changed in
**Admin → Settings → Daily free limits**. A value of **0** means unlimited.

If a limit is reached, the app shows the limit message and does not make a
DeepSeek request. This is a cost guard, not an account: changing browser or IP
raises the effort but cannot make the limit absolute.

## 5. Read the score

Bands:

| Score | Band | Meaning |
| --- | --- | --- |
| 75–100 | Very strong AI signals | Many signs appear together; check closely |
| 55–74 | Strong AI signals | Several distinctive patterns |
| 35–54 | Mixed signals | Some AI-associated patterns, some human-looking material |
| 15–34 | Few AI signals | A handful of weak markers |
| 0–14 | Very few AI signals | Nothing fired strongly; this does not prove human authorship |

In article mode, a text of 50 words or more also gets a **Rules** score and a
**Word patterns** score. The main score is the blend of the two. A note
appears when the two checks disagree.

The score is **not a probability**. A careful human can trigger rules; a
cleaned-up AI draft can score zero. The guide itself warns against using
style alone to accuse someone.

Short samples have low confidence:

- under 60 words: rhythm and density checks are not meaningful;
- 60–219 words: treat density results gently;
- 220+ words: enough text for density checks.

## 6. Work with highlights

Hover a highlight to see:

- the rule title;
- the advice;
- any suggested replacement.

Click the highlight, or focus it and press Enter, to open the phrase editor.

### Manual edit

1. Change the text in the phrase field.
2. Review the **Before** and **After** sentence previews.
3. Click **Apply & re-check**.

The phrase is replaced in the main text and the whole text is analysed again.

### AI fix

Inside the editor, click **AI fix**.

- DeepSeek sees the whole text, the selected fragment, the rule and the
  current score.
- It must return a drop-in replacement, not a whole rewritten document.
- The server tests each alternative in the full sentence.
- An alternative must lower the detector score, or keep the score equal with
  fewer fired rules. Anything else is rejected.
- If the first attempt produces nothing useful, it retries once with the
  rejected options and their scores.
- You see the Before/After preview and a status such as
  `AI suggestion 1 of 3 · detector 46→35`.
- Use **Another suggestion** to cycle through accepted alternatives.
- Nothing changes until you click **Apply & re-check**.

The AI can still produce awkward wording. Edit it before applying if needed.

## 7. Simplify

There are two independent buttons in the **Simplifier** panel:

- **Remove adjectives & adverbs**
- **Simplify verbs**

Click one to apply just that pass.

- Each is a DeepSeek rewrite, not a local word filter.
- Adjective removal deletes or rewrites decorative adjectives/adverbs; verb
  simplification replaces inflated verbs with plain ones.
- Two front-end sliders control how aggressive each pass is. They are per-check
  settings, not global settings.
- For the adjective pass, if descriptive words survive the first attempt and
  adjective strictness is at least 40, the server retries once with those words
  listed.
- Unlike **Humanise**, the simplifier is not score-gated: a changed rewrite is
  applied because its purpose is a plainer style, not a lower score.
- The card reports the score and counts of adjectives/adverbs removed and verbs
  simplified. The counts are based on the words that changed and are
  approximate, not a part-of-speech parser.
- A banner shows **Showing the simplified version** with the original and new
  scores and a **Version history** link.

Check names, numbers, quotations and citations before using the result.

## 8. Reader-level rewrite

Use **Make this read like…** with the age/level slider:

| Slider stop | Target |
| --- | --- |
| 5 | a 5-year-old |
| 10 | a 10-year-old |
| 15 | a 15-year-old |
| 20 | a 20-year-old |
| Pro | a professional reader |
| Uni | a university-educated reader |

Click **Rewrite for this reader**. DeepSeek rewrites for that level while
preserving facts, quotations, citations and markup. For the four age levels the
server also makes a rough readability check and retries up to twice if the draft
is still too complex. The rewrite is loaded into the checker automatically, with:

- a banner naming the target;
- the original and new AI-signal scores;
- a reader-level card with the score, an approximate readability grade and
  words-per-sentence, and a link back to the current text in the text box.

If an age rewrite is still above its target grade, the card says so instead of
pretending it matched the level. The grade is a rough automated estimate, not a
guarantee of comprehension.

The text box is the single working copy: the rewrite is already loaded there.
The result card does not repeat the whole text.

This is a comprehension aid, not a guarantee that a 5-year-old will understand
it. Check names, numbers and quotations against the original. The slider above
the result is the control for trying another level.

## 9. Version history

Every result page has a **Version history** section inside the score panel:

- **Original** is the text that was first checked.
- Each successful rewrite adds a version: **Simplified**, **Humanised**,
  **Reader level: …** or **AI fix**.
- Every version shows its **AI-signal score**, band, word count and score
  change from the previous version.
- The current version is marked **Current**.
- **Restore** loads an earlier version back into the text box and re-checks it.
- Restoring an earlier version removes the later steps from the log.
- When the current version is **Humanised**, its history entry also shows the
  humaniser strength, word/score change, any rules still flagged, and the
  machine-assisted warning.

History is carried in the page only, through hidden form fields. It is not
stored on the server, and **Clear / new check** drops it.

## 10. Humanise

Choose a strength with the slider (0–100, step 5), then click **Humanise**.

| Strength | Level | Effect |
| --- | --- | --- |
| 0–33 | Light | Edits only the flagged sentences |
| 34–66 | Medium | Changes as few sentences as it can |
| 67–100 | Full | Changes as many sentences as it can |

Medium and full lock quotations, links and citations, write several versions
of each sentence, and reject any that lose a name or number. The server then
picks the mix that reads least like the word-pattern check, and a separate
call compares each changed sentence with yours. A sentence that fails is
given a new version or put back. Light strength, texts under 50 words, and
comment or summary checks use a simpler edit. Allow about a minute.

A rewrite is **only shown if it beats the original**. If the score ties, the
lower evidence wins, then the fewer fired rules. Otherwise the original is
kept and an error explains why. A lower score here does not mean another
detector will agree. Compare names, numbers and citations yourself.

## 11. Upload and reset

- A file replaces pasted text; only plain text/Markdown is accepted.
- Use **Clear / new check** for a blank form and a new session.
- **Version history** lists earlier versions; **Restore** loads one back.
- **Copy text / Copy rewrite** sits next to the text field label.

## 12. Keyboard and accessibility

- The form uses native labels, fieldsets and buttons.
- Highlights are focusable and respond to Enter.
- The phrase editor is a native `<dialog>` and can be closed with Escape.
- The sentence chart has a table alternative.
- Light/dark styling follows the operating system preference.
- A skip link jumps to the main content.

## 13. What the tool cannot do

- It cannot prove AI authorship.
- It cannot check whether a citation supports a claim.
- It cannot resolve a DOI or open a dead link.
- It cannot judge permission/consent behaviour.
- It cannot verify that an AI rewrite preserved every fact.
- It cannot tell you whether a human or AI wrote a particular sentence.

Manual/context checks are listed on the rulebook page for a person to review;
they do not affect the score.

## 14. Privacy at the point of use

- The checker runs on the server.
- Pasted text and uploads are not stored.
- The public checker uses no session or account.
- Simplify, humanise and AI fix send the relevant text to DeepSeek for that
  request. Do not use those buttons for text you cannot send to a third party.

See [Security and privacy](security-and-privacy.md) for details.
