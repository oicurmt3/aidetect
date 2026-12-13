# Deployment guide

The app is deployed to cPanel at:

- **Live:** <https://sandgroper.net/aidetect/>
- **Document root example:** `/home/perthrel/sandgroper.net/aidetect/`
- **Host:** `s04dd.syd6.hostingplatform.net.au`
- **PHP:** 8.4
- **Web server:** LiteSpeed/Apache with `.htaccess`

There is no database and no build step.

## Before changing the live site

Always:

1. Back up `data/settings.json`.
2. Back up `inc/config.local.php`.
3. Note the current Git commit.
4. Test locally first.
5. Have a rollback copy of the files you are replacing.

`data/settings.json` contains live rule overrides, custom rules and AI
improvements. Never overwrite it with a local copy unless that is intentional.

## Files that must not be copied from a local checkout

| Path | Why |
| --- | --- |
| `data/settings.json` | Contains live admin state; preserve the server copy |
| `inc/config.local.php` | Contains the live DeepSeek key and admin password |
| `.git/` | Not needed on the web server |
| PDFs, screenshots, `.tmp/` | Not required for runtime |
| `aidetect-settings-*.json` | Local exports; do not publish |

The `.gitignore` already excludes local secrets and exports.

## Required runtime files

At minimum:

```text
index.php
admin.php
fix.php
rules.php
about.php
.htaccess
run.cmd                 (optional on the server)
assets/                 including assets/vendor/
inc/                    all PHP, data/, rules/, cacert.pem
data/.htaccess
tests/                  optional but useful for smoke checks via CLI
tools/                  optional
```

The server copy of `data/settings.json` is created at runtime if missing.

## Configure the server

Create `inc/config.local.php` on the server (never commit it):

```php
<?php
return [
    'deepseek' => [
        'api_key' => 'sk-...',
    ],
    'admin' => [
        'password' => 'a long unique password',
    ],
];
```

Alternatively use environment variables `DEEPSEEK_API_KEY` and
`ADMIN_PASSWORD`. The key is read server-side only.

The local `inc/config.php` default includes a CA bundle at
`inc/cacert.pem`; the live host’s system CA store also works.

## Upload

### Option A — cPanel File Manager

1. Zip the project without `.git/`, local settings, secrets and PDFs.
2. Upload the archive to the app directory, for example
   `/home/perthrel/sandgroper.net/aidetect/`.
3. Extract it.
4. Remove the archive.
5. Confirm the app opens at the live URL.

### Option B — SFTP/rsync

Upload the same file set to the document root. Preserve the remote
`data/settings.json` and `inc/config.local.php`.

### Option C — cPanel API script

The maintainer has a local deployment script that uses cPanel UAPI/API2 and
credentials from `~/.dsh/.env`. It must not be committed to the repository and
its token must never be printed. The script should:

- upload only runtime files;
- preserve remote `data/settings.json` and `inc/config.local.php`;
- verify the home page, rules page, admin login, CSS and AI fix response;
- check that no API key appears in HTML.

## Permissions

Typical cPanel permissions:

| Path | Mode |
| --- | --- |
| Directories | `0755` |
| PHP/CSS/JS files | `0644` |
| `data/` | writable by the PHP account |
| `data/settings.json` | writable by PHP; never world-readable |

If admin saves fail with a write error, check that `data/` and
`data/settings.json` are writable by the web-server user. Do not solve this by
making the file public.

## `.htaccess` checks

- Root `.htaccess`: disables directory indexes and blocks local config,
  sqlite and log files.
- `inc/.htaccess`: denies all direct access to includes.
- `data/.htaccess`: denies all direct access to admin state.

After deployment, request:

```text
/inc/config.php
/data/settings.json
```

Both must return **403**, not the file contents.

## Cache

- CSS/JS URLs are versioned by `asset()` using file modification time.
- LiteSpeed may cache pages; purge the cache after deployment.
- A hard refresh (**Ctrl+F5**) is useful after an asset change.
- Do not add long-lived caching for PHP result pages.

## Post-deploy smoke test

At minimum:

1. Home page loads with CSS and no warnings.
2. `/rules.php` loads.
3. `/about.php` loads.
4. A short check returns a score and highlights.
5. Upload a `.txt` file.
6. Admin login works; **Settings** shows both simplifier sliders.
7. `inc/config.php` and `data/settings.json` return 403.
8. AI fix returns JSON (if the key is configured).
9. No key or password appears in page source.
10. PHP error log has no new fatal/warning entries.

The local tests are a good pre-deploy check:

```powershell
php tests\smoke.php
php tests\patterns.php
```

## Rollback

1. Restore the previous Git commit’s files.
2. Restore the backed-up `data/settings.json` and `inc/config.local.php`.
3. Purge LiteSpeed cache.
4. Re-run the smoke checks.

Because there is no database migration, rollback is file-based. The only
stateful file is `data/settings.json`; preserve it.

## Operational limits

- Daily free limits exist for checks and AI actions, configured in the admin
  area. They are a cost guard, not authentication: a user can bypass them with
  a different IP or browser. Monitor DeepSeek usage after launch.
- No server-side queue. Long texts are processed synchronously.
- No analytics or tracking.
- Use HTTPS. The admin cookie is marked `Secure` only when HTTPS is active.

## Related docs

- [Development guide](development-guide.md)
- [Security and privacy](security-and-privacy.md)
- [Troubleshooting](troubleshooting.md)
