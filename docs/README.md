# AI Writing Detector — documentation

This folder documents the app as it behaves today: the public checker, the
admin area, the detection rules, the server-side AI actions, local
development and cPanel deployment.

The root [README](../README.md) is the short project overview. Start here if
you need the full picture.

## Map

| Document | What it covers |
| --- | --- |
| [Overview](overview.md) | What the app does, features, technology, routes and architecture |
| [User guide](user-guide.md) | Checking text, reading results, editing highlights, simplify, humanise and uploads |
| [Admin guide](admin-guide.md) | Sign-in, daily limits, share prompt, rule weights, custom rules, AI coach and backups |
| [Detection and scoring](detection-and-scoring.md) | Rulebook, modes, score calculation, bands, floors and limitations |
| [Development guide](development-guide.md) | Local setup, file layout, request flow, conventions, tests and extending the app |
| [Deployment guide](deployment-guide.md) | cPanel setup, configuration, upload, permissions, smoke tests and rollback |
| [Security and privacy](security-and-privacy.md) | Data handling, secrets, CSRF, uploads, third-party API use and threat model |
| [API reference](api-reference.md) | `fix.php` JSON contract and the app’s public/admin routes |
| [Troubleshooting](troubleshooting.md) | Common failures and how to diagnose them |
| [Changelog](../CHANGELOG.md) | Dated development history and notable changes |

## Current at a glance

- **App:** <https://sandgroper.net/aidetect/>
- **PWA:** installable from the browser, with a Web Share Target for phone text.
- **Source:** <https://github.com/oicurmt3/aidetect>
- **Stack:** plain PHP 8.3/8.4, semantic HTML, CSS and vanilla JavaScript.
- **No build step, no framework, no database.**
- **Rulebook:** 80 automatic rules, 14 manual context checks, version `2.0.0`.
- **Modes:** article (74 rules), comment or reply (70), edit summary (41).
- **Score:** rules, plus word patterns for articles of 50 words or more.
- **AI:** DeepSeek `deepseek-flash` for simplify, humanise, reader-level rewrite
  and AI fix.
- **Sharing:** buttons for 16 external AI services; 10 support URL prefill and
  6 (Gemini, Copilot, Qwen, Liquid AI, LongCat, Arcee) use the clipboard
  fallback, plus a Web Share button.
- **Version history:** page-carried versions with scores and restore; not stored
  on the server.
- **Limits:** 60,000 characters / 12,000 words per check; 512 KB text upload;
  6,000-character AI rewrite/fix input. Free daily allowances are per visitor:
  100 non-AI checks and 10 AI actions by default, counted separately.

## Conventions used in these docs

- `./` means the app directory. In production that is
  `/home/perthrel/sandgroper.net/aidetect/`.
- “Rule” means an automated check in `inc/rules/`.
- “Manual check” means something listed on the rulebook page that needs a
  person; it does not affect the score.
- “Public page” means a page that does not require the admin session.

## Keeping the docs current

When behaviour changes, update the document that owns it:

- new feature → `overview.md` and the relevant guide;
- new rule or score floor → `detection-and-scoring.md`;
- new config value → `development-guide.md` and `deployment-guide.md`;
- new endpoint or request field → `api-reference.md`;
- new security/privacy behaviour → `security-and-privacy.md`.
