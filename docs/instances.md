# Running SurveyScopes instances

An *instance* is a deployment of SurveyScopes for one organisation. It lives
in its own repository that pins an upstream version and adds instance-specific
files on top. Updating to a new upstream release must **never lose instance
data**.

## Code vs. data

| Kind | Location | On update |
|------|----------|-----------|
| Application code | this repository | replaced completely |
| Instance preferences | `config/instance.php`, branding (e.g. `assets/img/logo.svg`) | supplied by the instance repo |
| Credentials | `config/secrets.php` | rendered by the instance pipeline |
| Server-side settings | `config/local.php` | **never touched** |
| Runtime files | `data/` | **never touched** |
| User uploads | `uploads/` | **never touched** |
| Database | MySQL | **never touched by deployment**; schema changes via migrations |

## Obligations of this repository

1. The application writes **only** to `data/`, `uploads/`, `config/local.php`
   and the database.
2. The repository never contains files in `data/`, `uploads/` or
   `config/local.php`; the application creates missing directories itself.
3. Schema changes are shipped as forward-only migrations and applied
   automatically (see [architecture.md](architecture.md#7-migrations-and-updates)).
4. A file `/.maintenance` puts the application into maintenance mode (HTTP 503, no writes).
5. Configuration is layered: `defaults.php` → `instance.php` → `secrets.php` → `local.php`.
6. Releases are tagged `vX.Y.Z` with release notes listing breaking changes and new config keys.

## First administrator and access recovery

An instance has no accounts until the first administrator is created. This
needs a database and an `app_key` of at least 32 characters in
`config/secrets.php`. There are two ways, with the same result:

- **Setup page, without shell access (FTP is enough).** Create the file
  `data/setup-token` on the server and put one random value of at least 32
  characters in it (for example from a password manager). While the file
  exists and is at most 24 hours old, `/<lang>/setup` accepts that token, an
  e-mail address and a password (12 characters to 72 bytes). On success the
  account is created and **the page deletes the token file**; without the
  file the page does not exist (404). Wrong tokens are throttled per client
  address.
- **Command line:** `php tools/create-admin.php <email> [--update]` prompts
  for the password twice. The password is hidden on Linux and macOS but
  **visible on Windows**. `SS_PASSWORD` is read only in CI (`CI=true`).

Both also recover access: for an e-mail address that already exists, the
setup page and `--update` make the member an active administrator with the
new password and clear its login lockout. Whoever can write `data/` or run
the command is therefore trusted at operator level, like anyone with access
to the database. Deployments never touch `data/`, so a token file that was
not used stays there and valid for 24 hours: delete it if you no longer need it.

## Content and appearance edited by admins

Admins edit, without access to the server:

- **Dashboard → Content:** front page (headline, introduction, further text),
  imprint and privacy, per language.
- **Dashboard → Preferences:** site name (also the sender name of e-mails),
  logo (PNG, JPEG or WebP, at most 1 MB; stored in `uploads/`, served by
  `/site-logo`), and whether the public surveys page exists. Switched off,
  `/<lang>/surveys` answers 404 and is linked nowhere (header, front page,
  sitemap).

The instance seed in `config/instance.php` only fills these the first time;
what an admin saved is never overwritten by a deployment or a newer seed.

## Sending e-mail

The application sends plain-text e-mail (for example to verify an address)
with PHP's own `mail()`, so the server needs a working mail setup (a local
mail transfer agent, or an SMTP server in `php.ini` on Windows). An admin
sets the sender address and the site name (used as the sender name) under
**Dashboard → Preferences**, and can send a test e-mail there. Without a
sender in the preferences, `mail.from` from `config/instance.php` or
`config/local.php` is used:

```php
return ['mail' => ['from' => 'noreply@your-domain.example']];
```

Without a valid sender address nothing is sent. Use an address on your own
domain and set up SPF and DKIM for it, or messages may end up in spam. The
optional `mail.envelope_from` sets the bounce address (ignored on Windows).

For development, `'mail' => ['transport' => 'log']` in `config/local.php`
writes every message as an `.eml` file to `data/mail/` instead of sending it.
Never use it in production: the files can contain live links. The files are
quoted-printable like a real mail, so a link copied from the raw text is broken
(`=3D`, line breaks); `php tools/show-mail.php` prints the newest one decoded,
with its links listed.

## Password reset and the site address

Members can reset a forgotten password by e-mail (`/<lang>/password-forgot`);
the link is valid for `auth.reset_link_minutes` (60) and works once. Signed-in
members change their password under `/<lang>/password-change`; either way,
their other sessions are signed out.

Links in e-mails need the site's own address, the **site address**
(`http(s)://host[:port]`, no path, for example `https://www.example.org`). It
is **never taken from the request, never remembered from one, and not stored
in the database or editable on any page**, because a forged `Host` header
could otherwise put a foreign address into a link. It comes from the
configuration only, a key that the operator sets per instance in
`config/instance.php`, `config/secrets.php` or `config/local.php`:

```php
return ['base_url' => 'https://www.example.org'];
```

Without a valid `base_url` no e-mail with a link is sent: the pages still show
their neutral message and the application logs once per request which flow
was affected (see `data/logs/surveyscopes.log` on hosts without `error_log()`).
The site address is operator configuration: it is not shown or editable on any
admin page, and setup saves nothing for it. A value that is not a plain site
address is ignored and logged. The earlier hidden setting `_base_url` and any `base_url`
row in the settings table are no longer read, so an instance that relied on
them must set `base_url` in its configuration once.

## Scheduled clean-up of unused accounts

Somebody who registers but is not a member and never answers a survey leaves an
unused account behind. It is deleted two hours after it was created (an account
with a response, or whose address belongs to a member, is never deleted). The
site does this by itself: about one login or registration request in a hundred
runs the clean-up, so it needs no setup but depends on traffic.

If the host offers cron (or another scheduler), run the clean-up on a clock as
well: `php tools/purge-users.php`. The header of that file has the exact command
and an example schedule, and the tool prints how many accounts it deleted. On
shared hosting without cron, do nothing: the built-in clean-up is enough.

## Instance repository (reference implementation)

```
upstream.env            # UPSTREAM_REPO + UPSTREAM_REF (release tag or commit)
persistent-paths.txt    # data/, uploads/, config/local.php
overlay/                # files copied over the upstream release
templates/              # *.tpl rendered with CI secrets (config/secrets.php)
scripts/build.sh        # fetch upstream @ ref, strip persistent paths, apply overlay
scripts/deploy.sh       # maintenance on → mirror (persistent paths excluded
                        # from upload AND delete) → maintenance off → verify
.github/workflows/      # build on PRs, deploy on main, daily upstream release check
```

Accepting an update = merging the pull request that bumps `UPSTREAM_REF`.
Backups of the database and of `uploads/` are the operator's responsibility
and must exist before an update is merged.
