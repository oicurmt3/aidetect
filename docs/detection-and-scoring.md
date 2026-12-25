# Detection and scoring

This is the reference for what the detector checks and how the score is built.
The authoritative list is always `/rules.php` and `inc/rules/`.

## Rulebook at a glance

| Item | Count |
| --- | --- |
| Automatic rules | **77** |
| Manual/context checks | **14** |
| Rulebook version | **2.0.0** |
| Article-mode automatic rules | **71** |
| Talk-comment-mode automatic rules | **68** |
| Edit-summary-mode automatic rules | **41** |

The 77 automatic rules are made up of:

- all **100 phrases** from the supplied frequency study, split into weighted
  tiers (including the top-20 high-multiplier phrases);
- the **15 individual high-frequency words** with multipliers and replacements;
- the **32 filler, transition and buzzword phrases** in three groups;
- the curated **AI lexicon** (words, phrases, generic-detail/specificity
  checks);
- the **120-pattern AI Slop** list, grouped into nine weighted checks;
- structural, style, markup/citation, comment, summary, historical,
  repetition, provenance/watermark, and human-writing checks.

The 14 manual checks are listed separately. They require a person (dead links,
DOI resolution, cited page verification, permissions behaviour, etc.) and do
**not** affect the score.

## Categories

`inc/rules.php` defines the category metadata; each rule belongs to one:

- content
- language
- phrases
- words
- fillers
- lexicon
- slop
- style
- communication (meta/conversational)
- markup (markup and citations)
- summary (edit-summary formulas)
- historical
- provenance (hidden characters, Unicode tags, VSRMark, C2PA wrappers)
- human (negative evidence)
- context (manual checks)

Categories control the colour, label and grouped presentation of findings.

## How a rule works

A rule is a PHP array with fields such as:

```php
[
    'id' => 'unique_rule_id',
    'category' => 'language',
    'title' => 'Short title',
    'summary' => 'What the pattern is',
    'advice' => 'What the reader should do',
    'weight' => 1..10,
    'modes' => ['article', 'comment', 'summary'],
    'source' => 'Where the idea comes from',
    'examples' => ['...'],
    'patterns' => ['~regex~u'],
    'check' => 'optional_detector_function',
    'manual' => false,
]
```

The detector uses `patterns` when present, otherwise a function named by
`check`. Some checks are structural and do not use regex at all. Manual rules
are rendered on the rulebook page and skipped by the analyser.

## Matching and weighting

For each automatic rule valid in the current mode:

1. Run its patterns or structural check.
2. Count distinct hits and total matches.
3. Compute a strength:
   - strong rules use full strength;
   - repeated matches increase strength up to 1.0;
   - some checks apply density or cluster thresholds.
4. Weighted points = rule weight × strength, with any sensitivity adjustment.
5. A finding is recorded with hits, count, points, advice and category.

Human-writing rules are negative evidence. Their absolute points are collected
separately and **reduce** the final score; they do not add a separate verdict.

## Score formula

The score is a curve over weighted points, not a probability:

```text
humanDamp = max(0.6, 1 - min(0.4, humanPoints / 30))
effective = max(0, points * humanDamp)

sensitivity = admin value 0..100 (default 50)
divisor = 32 - (sensitivity / 100) * 24
divisor = clamp(divisor, 6, 36)

raw = 100 * (1 - exp(-effective / divisor))
score = round(raw), then apply floors, then clamp to 0..97
```

So higher sensitivity lowers the divisor and raises the score for the same
evidence. It does not add new rules.

## Conclusive floors

Some findings are near-conclusive and set a minimum score:

| Signal | Floor |
| --- | --- |
| Refusal, knowledge-cutoff disclaimer, exposed chatbot citation token | **88** |
| Vendor tracking URL such as `utm_source=chatgpt.com` | **80** |
| Several stacked canned-compliance formulas in a comment/summary | **65** |
| Four or more LinkedIn/social-media slop hooks | **60** |

Vendor tracking proves chatbot involvement in finding a link, not that the
prose was generated. The score reflects that distinction.

## Cluster floors

Several ordinary rules become more meaningful together.

### 100-phrase list

| Phrases found | Floor |
| --- | --- |
| 1 top-20 phrase | 40 |
| 2 phrases, no top-20 | 45 |
| 2 phrases, at least one top-20 | 55 |
| 3+ phrases, no top-20 | 55 |
| 3+ phrases, at least one top-20 | 65 |

### 15 high-frequency words

| Distinct words | Floor |
| --- | --- |
| 2 | 40 |
| 3 | 50 |
| 4 | 60 |
| 5+ | 70 |

### Filler, transitions and buzzwords

| Signal | Floor |
| --- | --- |
| 2 filler or 2 buzzword phrases | 45 |
| 3+ filler or 3+ buzzword phrases | 55 |
| 4+ formal transitions | 40 |

### Lexicon

| Signal | Floor |
| --- | --- |
| 3+ lexicon words | 45 |
| 5+ lexicon words | 55 |
| 2 lexicon phrases | 45 |
| 3+ lexicon phrases | 55 |
| 2+ specificity/generic-detail hits | 40 |

## Bands

| Score | Key | Label |
| --- | --- | --- |
| 75–100 | `very_high` | Very strong AI signals |
| 55–74 | `high` | Strong AI signals |
| 35–54 | `mixed` | Mixed signals |
| 15–34 | `low` | Few AI signals |
| 0–14 | `very_low` | Very few AI signals |

The band is presentation, not a separate calculation.

## Confidence

| Words | Confidence | Note |
| --- | --- | --- |
| < 60 | low | Phrase/format checks apply; rhythm and density need more text |
| 60–219 | moderate | Treat density results gently |
| 220+ | good | Enough text for density checks |

## Sentence analysis

`analyse_text()` also returns:

- `sentence_series`: position, length, weighted signal, dominant category;
- `sentence_mean`: average sentence length;
- stats: words, characters, sentences, paragraphs, duration.

The result page renders this as a bubble/line chart with Chart.js and a table
fallback. Very short or one-sentence samples do not produce a useful chart.

## Modes

| Mode | Adds |
| --- | --- |
| Article | Full article/prose rulebook |
| Comment or reply | Comment conventions, customer-service tone, conversational formulas |
| Edit summary | Canned edit-summary formulas and short-summary patterns |

A rule only runs if the mode is in its `modes` list.

## Manual/context checks

These are shown on `rules.php` and intentionally not scored:

- broken external links;
- DOIs resolving to unrelated articles;
- cited pages that do not verify the sentence;
- outdated access-date parameters;
- elegant variation/unusual lexical diversity;
- comments that downplay LLM use;
- long comments divided into titled sections;
- misquoted policy or invented shortcuts;
- and the other context items defined in `inc/rules.php`.

They are there because a person can check them; the detector cannot.

## Ineffective indicators

The guide also lists signals that are **not** reliable evidence (for example,
perfect grammar or the mere presence of a formal word). These are shown on the
rulebook page so they are not used as proof. They do not score.

## Limitations

- Style is not authorship. The score is a reading aid.
- Paraphrased or lightly edited AI text can score low.
- Human academic/business prose can score high.
- Short text lacks rhythm/density evidence.
- Regex cannot understand intent, irony or citation accuracy.
- AI rewrites can change meaning; detection after a rewrite is still not proof.
- The score is capped at 97, never 100.

## Related docs

- [User guide](user-guide.md)
- [Admin guide](admin-guide.md)
- [Development guide](development-guide.md)
