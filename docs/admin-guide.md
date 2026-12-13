# Admin guide

The admin area is at `/admin.php`. It is protected by a single password and
stores only settings — never submitted text.

## Sign in

The password is read in this order:

1. `ADMIN_PASSWORD` in the environment.
2. `ADMIN_PASSWORD` in `~/.dsh/.env` (local development).
3. `admin.password` in `inc/config.local.php` (server).

If no password is configured, the admin area is disabled and shows an
explanation. Sign-in failures sleep for one second; there is no account
lockout.

The session cookie is `HttpOnly`, `SameSite=Lax`, and `Secure` when HTTPS is
active. All POST forms carry a CSRF token.

## Tabs

### Settings

**Detection sensitivity** (0–100, default 50) changes the score curve. Higher
values make the same evidence produce a higher score. It does not change which
rules run.

**Simplifier strictness** has two independent sliders:

- **Remove adjectives & adverbs** (0–100, default 50)
- **Simplify verbs** (0–100, default 50)

These are passed to the DeepSeek simplifier prompt. Higher values ask for more
aggressive removal/rewriting. They guide the model; they are not a hard filter.
The public result card shows the active values.

**Share to AI prompt** edits the prompt copied by the external AI service
buttons, **Share** and the copy actions. It is up to 2,000 characters; the
current text is appended after a blank line. An empty value is rejected and the
saved default is used if the stored value is missing.

**Daily free limits** has two independent fields:

- **Checks per visitor per day** — ordinary checks, restores and uploads,
  default 100;
- **AI actions per visitor per day** — simplify, humanise, reader-level rewrite
  and AI fix, default 10.

Limits are counted separately. They use a signed browser cookie plus the
request IP, so clearing cookies alone does not reset the allowance. Set either
field to **0** for unlimited. Counters reset at midnight in the configured
timezone (Australia/Perth) and live in `data/usage-limits.json`.

The settings page also displays counts of base rules, overrides, custom rules
and AI improvements.

### Rules & weights

Every base rule is listed with its category, title and current state.

- Uncheck a rule to disable it.
- Change its weight from −10 to 10.
- Checkboxes/weights are saved together.
- **Reset all overrides** removes every built-in override after confirmation.

Human-writing rules are inverted negative evidence and are deliberately kept
out of AI improvement.

### Custom words & rules

Two ways to add detection:

1. **Literal words/phrases** — plain text terms; the app builds escaped regex
   patterns. Duplicates are removed.
2. **Custom PCRE rule** — title, category, summary, advice, weight, modes,
   examples and valid PCRE patterns.

Custom rules are stored under `custom_rules` in `data/settings.json`, are
editable and can be deleted. A rule with no valid pattern is ignored.

### AI rule coach

Choose an existing built-in or custom rule and ask DeepSeek to improve it. The
coach proposes:

- clearer summary/advice;
- additional PCRE patterns;
- a suggested weight;
- positive examples;
- likely false positives.

You review the draft before applying. Applying an improvement stores it under
`ai_rules` by rule ID; it does not overwrite the base definition in code. An
explicit admin weight still wins over an AI-suggested weight. AI improvements
can be removed later.

For data-driven rules the coach reads the actual patterns: the 15 high-frequency
words, filler groups, phrase tiers, lexicon lists and so on. Structural rules
show their detector/evidence instead of an empty pattern box.

The **AI rule builder** describes a wanted pattern and asks DeepSeek whether it
belongs to an existing rule. If it overlaps, it routes you to that rule’s coach;
otherwise it prefills a new-rule draft for review.

### Export / import

**Export** downloads `aidetect-settings-YYYYMMDD-HHMMSS.json` containing:

- `format`, `version`, `exported_at`, `rulebook_version`;
- `settings`: sensitivity, simplifier strictness, daily free limits, share
  prompt, rule overrides, custom rules, AI improvements;
- `rulebook_snapshot`: every effective rule, including disabled built-ins,
  current weights, guidance, native patterns and AI-added patterns.

It never contains the DeepSeek key, the admin password or submitted text.

**Import** validates the file and shows a preview with counts and custom-rule
titles. Then choose:

- **Replace current settings** — use the imported settings;
- **Merge into current settings** — keep the current sensitivity,
  simplifier strictness, daily free limits and share prompt, replace matching
  rule/custom-rule entries and AI improvements.

Nothing changes until you confirm. The snapshot is informational; import
applies only the settings/custom rules because base rules live in code.

## Settings storage

`data/settings.json` is created at runtime and denied by `data/.htaccess`. It
contains only:

```json
{
  "sensitivity": 50,
  "simplify_adjectives": 50,
  "simplify_verbs": 50,
  "daily_ai_limit": 10,
  "daily_check_limit": 100,
  "share_prompt": "Rewrite the text below …",
  "rules": {},
  "custom_rules": [],
  "ai_rules": {}
}
```

The folder must be writable by PHP. Never make it publicly readable. Back it
up before large rule changes or imports.

## Limits and safety

- The admin area is only as strong as the password. Use a long unique value.
- There is no audit log of admin changes beyond the settings file.
- Daily limits are a cost guard, not an account system. A determined user can
  change IP or use a different browser; the IP and cookie counters raise the
  effort but cannot make the limit absolute.
- AI rule changes can create false positives. Test on samples after applying.
- Export before experimenting. A bad import can be reverted by restoring the
  backup.

## Related docs

- [Detection and scoring](detection-and-scoring.md)
- [API reference](api-reference.md)
- [Security and privacy](security-and-privacy.md)
- [Troubleshooting](troubleshooting.md)
