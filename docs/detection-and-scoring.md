# Detection and scoring

This is the reference for what the detector checks and how the score is built.
The authoritative list is always `/rules.php` and `inc/rules/`.

## Rulebook at a glance

| Item | Count |
| --- | --- |
| Automatic rules | **80** |
| Manual/context checks | **14** |
| Rulebook version | **2.0.0** |
| Article-mode automatic rules | **74** |
| Talk-comment-mode automatic rules | **70** |
| Edit-summary-mode automatic rules | **41** |

The 80 automatic rules are made up of:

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

The live calculation is on `scoring.php`. In outline:

1. Each matching rule adds `weight × √matches × √share × length factor`.
   Share is the part of the matches no stronger rule already counted.
2. Rate rules (an “-ing” tail, flat rhythm, few concrete details) add
   `weight × strength` with no length factor.
3. Every text gets starting points, fading in between 30 and 100 words.
   Human-writing signals take those points away.
4. Evidence is rule points + starting points − human signals, never below 0.
5. Evidence is mapped to a score against labelled human texts. Sensitivity
   scales the evidence first. At 50 it changes nothing.

For an article of 50 words or more, a second check scores common words,
punctuation marks and word pairs against about 83,000 human and AI texts.
The blend is:

```text
blend = rule evidence × 0.29315 + word value × 3.13566 + 22.561
```

The blend has its own stricter bands. Comments, summaries, shorter texts, and
articles with the word-pattern switch off, are scored from the rules alone.
The score is not a probability. It is kept between 0 and 97.

## Minimum scores

Direct traces of a chatbot add no points. They set a minimum, and the score
is the higher of the two.

| Signal | Minimum |
| --- | --- |
| Refusal, knowledge-cutoff note, exposed chatbot citation token | **88** |
| Six or more canned compliance formulas across two or more rules | **65** |
| Four or more social-media slop matches | **60** |
| VSRMark sequence or C2PA wrapper | **55** |
| Chatbot tracking link or hidden Unicode tag characters | **40** |
| Other hidden characters | **15–20** |

A refusal or cutoff note found only inside quotation marks does not count.
Ordinary phrase, word, filler and lexicon clusters no longer set their own
floors. Their matches still add points.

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
