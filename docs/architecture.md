# SurveyScopes – Architecture

Binding guidelines for the structure and implementation of SurveyScopes,
derived from the [principles](principles.md).
Every contribution follows them; deviations need an explicit decision
documented in this file.

## 1. Principles

| Principle | Rule |
|-----------|------|
| Runtime | **PHP 8** (minimum 8.3, CI tests 8.3 and the latest 8.x) |
| Database | **MySQL** 8.4 LTS or newer, or **MariaDB** 10.6 or newer (common on shared hosting), InnoDB, `utf8mb4`. SQL must run on both: no MySQL-only syntax such as `DROP CHECK` or `INSERT … AS alias` |
| Dependencies | **None by default** – no Composer packages, no npm build, no framework |
| Frontend | **Bootstrap 5**, vendored in the repository; **no CDN**, no external fonts/scripts |
| JavaScript | Plain JS, optional enhancement only – every core function works without JS |
| Pages | **Flat PHP files**, one file per page, no front controller framework |
| URLs | Clean URLs without `.php`, language prefix (`/de/…`, `/en/…`) |
| Hosting | Apache with `mod_rewrite` / `.htaccess`, deployable via FTP(S) to shared hosting |
| Languages | **Multi-language** throughout: UI, admin-editable pages, surveys |
| Instances | Upstream code is replaceable without touching instance data (see [instances.md](instances.md)) |
| License | MIT |

## 2. Directory layout

The repository root **is** the web root (shared hosting often allows no
directory above it). Internal directories are blocked by `.htaccess`.

```
.htaccess                 # www/HTTPS redirect, clean URLs, language routing, security headers
VERSION                   # application version, e.g. 1.2.0
index.php                 # front page: admin-editable intro + list of public surveys
surveys.php               # public survey list (all public, open surveys)
survey.php                # take a survey:  /<lang>/survey/<slug>
thanks.php                # confirmation after submitting
imprint.php               # imprint, content set by site admin
privacy.php               # privacy policy, content set by site admin
login.php, logout.php
setup.php                 # first administrator, enabled only while data/setup-token exists
media.php                 # serves files from uploads/ after permission checks
language.php              # no-JS fallback of the footer language dropdown
sitemap.php, robots.php   # served as /sitemap.xml and /robots.txt
404.php
admin/                    # site administration (login required)
  index.php               # dashboard
  surveys.php             # list / create surveys
  survey-edit.php         # edit a survey: questions tab (list, page breaks) and settings tab
  results.php             # responses, CSV export
  pages.php               # front page, imprint, privacy (per language)
  settings.php            # site name, languages, public list on/off, contact
  users.php               # accounts and roles
assets/                   # public static files
  css/app.css
  js/app.js
  img/logo.svg            # simple default logo (instances may override)
  vendor/bootstrap-5.x.y/ # vendored Bootstrap (css + bundle js + LICENSE)
src/                      # PHP code, never web-accessible
  bootstrap.php           # loads config, starts session, sets error handling
  config.php              # layered config loader
  db.php                  # PDO connection + query helpers
  auth.php                # login, roles, password hashing
  csrf.php                # CSRF tokens
  setup.php               # creating/recovering admins (setup page, tools/create-admin.php)
  mail.php                # send_mail(): PHP mail() or, for development, a log transport
  account.php             # password change and reset, trusted site address for e-mail links
  site.php                # logo upload and the public surveys page switch (admin preferences)
  i18n.php                # language detection, translation helpers
  view.php                # escaping, layout rendering, minimal markup renderer
  migrate.php             # automatic schema migrations
  repositories/           # data access per entity (surveys, responses, pages, users …)
  migrations/             # 0001_init.sql, 0002_….sql – forward-only
templates/                # layout and partials (header, footer, forms); not web-accessible
lang/                     # UI strings: de.php, en.php, …; not web-accessible
tools/                    # dev-router.php, migrate.php, create-admin.php (command line)
tests/                    # run.php, unit.php, db.php, http.php (see §12)
config/
  defaults.php            # shipped defaults
  .htaccess               # Require all denied
# created on the server, never in the repository:
config/instance.php       # instance preferences (instance repo overlay)
config/secrets.php        # credentials (rendered at deploy time)
config/local.php          # settings written on the server (installer)
data/                     # runtime files (locks, caches, exports)
uploads/                  # files uploaded by users
.maintenance              # present during deployments → HTTP 503
```

Blocked over HTTP (403/404): `src/`, `templates/`, `lang/`, `config/`,
`data/`, `uploads/`, `VERSION`, dotfiles except `.well-known/`.

## 3. Request flow and routing

### 3.1 `.htaccess`

1. `surveyscopes.example` → `https://www.surveyscopes.example` (301); HTTP → HTTPS (301).
   The canonical host is configurable per instance.
2. Requests for internal directories → 404.
3. `/<page>.php` → `/<page>` (301); `/index.php` → `/` (301).
4. `/<lang>/` → `index.php`; `/<lang>/<page>` → `<page>.php` if the file exists.
5. Pretty parameters: `/<lang>/survey/<slug>` → `survey.php?slug=<slug>`,
   `/<lang>/admin/<page>` → `admin/<page>.php`.
6. URLs without language prefix (`/`, `/<page>`) → PHP redirects (302,
   `Vary: Accept-Language`) to the best language from `Accept-Language`,
   falling back to the instance default language.

The language code is read from the **URL path**, never from a query
parameter, so every page has exactly one canonical URL per language.

### 3.2 Page skeleton

Every page file follows the same pattern:

```php
<?php
declare(strict_types=1);

require __DIR__ . '/src/bootstrap.php';   // config, session, i18n, db (lazy), migrations
page('surveys');                           // language from URL or redirect, sets current page
// require_admin();                        // for admin pages

$surveys = Surveys::publicOpen(lang());

render('surveys', ['surveys' => $surveys]); // templates/surveys.php inside layout
```

Rules:

- `declare(strict_types=1);` in every PHP file.
- No HTML outside `templates/`; no SQL outside `src/repositories/`.
- State-changing actions only via `POST` + CSRF token, then redirect (PRG pattern). One deliberate exception: the paged survey flow (section 6, "A survey with conditions is answered page by page").
- No output before headers; one `render()` call per request.

## 4. Multi-language

Languages are configured per instance (`available_locales`, `default_locale`).
Adding a language never needs a code change beyond a new `lang/<code>.php`.

| Layer | Storage | Fallback |
|-------|---------|----------|
| UI strings | `lang/<code>.php` returning `['key' => 'text']` | default locale → key |
| Front page, imprint, privacy | `page_translations` (per page and locale) | default locale |
| Surveys, questions, options | `*_translations` tables | survey's own default locale |
| Dates, numbers | `IntlDateFormatter` if `intl` is available, else built-in formats | – |

- URL prefix defines the language: `/de/…`, `/en/…`.
- The **language chooser is a dropdown (`<select>`) in the footer** only, without
  a visible label (accessible name via `aria-label`). It lists the same page in
  every language; `assets/js/app.js` switches on change, without JavaScript a
  small submit button posts to `/language?to=<local URL>` (validated redirect).
- `hreflang` alternates for every language plus `x-default` are set in `<head>`.
- Survey participants see the survey in the current URL language if a
  translation exists, otherwise in the survey's default locale (with a notice).
- Each response stores the locale in which it was given.
- Admins edit all translations of an item on one screen (tabs per language);
  missing translations are highlighted.

## 5. Content managed by the site admin

Stored in the database, edited under `admin/pages.php` and `admin/settings.php`:

- **Front page**: headline, intro text, optional call-to-action, per language;
  toggle whether the public survey list is shown below.
- **Public survey list**: surveys flagged `is_public` with status `open`
  (and inside their open/close dates) appear on the front page and on `/<lang>/surveys`.
  Non-public surveys are only reachable via their direct link.
- **Imprint** and **privacy policy**: free text per language. Both pages are
  linked in the footer on every page; until content exists, the pages show
  a notice to admins and a 404 to visitors.
- **Site settings**: site name, contact e-mail, available/default languages.

Text content uses a **minimal markup** (paragraphs, `##`/`###` headings → `<h2>`/`<h3>`,
`**bold**`, `*italic*`, lists, links) rendered by `src/view.php`.
Everything is HTML-escaped first; no raw HTML is stored or output.

### Logo and theme

A simple SVG logo ships at `assets/img/logo.svg` and is used in the header
and as favicon. Instances replace it via their overlay (same path).

The default theme (`assets/css/app.css`) is a modern green design on top of
Bootstrap, built from `--ss-*` CSS custom properties. Instances adjust it with
a stylesheet referenced by the `custom_css` config key that overrides those tokens.
The colour scheme sets the accent as `--ss-accent`, `-dark`, `-soft`, `-wash` and the
two `-rgb` triplets (these were called `--ss-green*` until the colour schemes made the
name wrong; a `custom_css` that still overrides the old names has no effect). Spacing,
type size, weight and radius come from the scale in `:root` (`--ss-space-1`..`6`,
`--ss-text-xs`..`2xl`, `--ss-weight-*`, `--ss-radius-*`); no scheme redefines it.
The edge of inputs, selects, checkboxes and radios is `--ss-control-border` (the ink mixed into
the field colour, so it follows each scheme and keeps its contrast); checked and focused checkboxes
and radios are restated from the accent because Bootstrap compiles its own blue into them.
The public survey page is one `.survey-shell` column with a `section.survey-page` per page;
`partials/survey-progress.php` shows "Page N of M" and a link per page from two pages on. It is
driven by `$steps` and `$current` (null while all pages are on one screen), so a page-by-page flow
only has to pass the current page.
A survey with a description opens on an introduction: its own address shows the title, the description
and a Participate button, and `?start=1` leads to the questions. A survey without a description opens
directly on its questions (`?start=1` shows the same). The questions always show the survey's title, not
its description. The introduction is not a step of the survey: it is outside `$steps`, `$current` is never set
for it, and "Page N of M" counts only question pages. A page-by-page flow keeps `?start=1` as a permanent
alias for the first page, so links to it stay valid. The list of public surveys expands each survey in place (`<details>`, no JavaScript) with its
description, if any, and a Participate button that goes straight to `?start=1`; the list page is in the same
`.survey-shell` column, and its rows have a hover tint, a chevron and padding from the spacing tokens.

### Instance seed: initial content as user data

Settings and page contents live in the **database** (`settings`,
`pages`, `page_translations`) – they are instance data, not code, and are
never overwritten by a deployment.

An instance provides its initial content as a **seed** in `config/instance.php`
(`'seed' => ['version' => n, 'settings' => …, 'pages' => …]`, shape documented
in `config/defaults.php`). On the first request after a deployment:

- missing rows are inserted with `source = 'seed'`;
- if `seed.version` is higher than the stored `_seed_version`, rows that
  still have `source = 'seed'` are updated;
- rows edited by the site admin (`source = 'admin'`) are **never** changed.

Without a configured database (local development) the seed is used read-only.

## 6. Database

MySQL, InnoDB, `utf8mb4` / `utf8mb4_unicode_ci`, strict SQL mode.
All tables carry `created_at` / `updated_at` (`DATETIME`, UTC).

Core tables (initial migration):

| Table | Purpose |
|-------|---------|
| `schema_migrations` | applied migrations (`version`, `applied_at`) |
| `users` | accounts: e-mail, `password_hash`, role (`admin`, `editor`), status |
| `settings` | key/value instance settings (JSON values, `source` = seed/admin) |
| `pages` / `page_translations` | `front`, `imprint`, `privacy` × locale: title, body, meta description, `source` |
| `surveys` | slug, status (`draft`/`open`/`closed`), `is_public`, `default_locale`, opens/closes at, owner |
| `survey_translations` | survey × locale: title, description, thank-you text |
| `survey_pages` / `survey_page_translations` | the pages of a survey (position, import key) / title and intro per locale. Every survey has at least one page; the site's own `pages` / `page_translations` are a different thing |
| `questions` / `question_translations` | the page a question is on, position, type (`text`, `email`, `integer`, `single_choice`, `multiselect`), required / prompt per locale |
| `question_options` / `option_translations` | choices of a `single_choice` or `multiselect` question (a machine key, unique per question, never changed) / label per locale |
| `survey_rules` | conditions (migration 0011): the rule's survey, a target (exactly one of a page or a question), a source question, an operator, a value (an option key or a whole number; none for `answered` / `not_answered`), a `group_no` and a position. Composite foreign keys keep source and target in the rule's own survey; deleting a target removes its rules (`CASCADE`), deleting a source question is refused (`RESTRICT`) |
| `responses` | survey, locale, date, status, and exactly one of anonymous id, member or user |
| `answers` | response × question: value as text. `text`, `email`, `integer`: the text; `single_choice`: the option key; `multiselect`: a JSON array of option keys. One row per answered question |
| `answer_options` | which options an answer chose, as foreign keys (`ON DELETE RESTRICT`: a chosen option cannot be deleted). Written together with `answers.value` |
| `files` | metadata of uploaded files (path in `uploads/`, mime, size, owner) |

Rules:

- PDO with `ERRMODE_EXCEPTION`, prepared statements only, no string-built SQL.
- Foreign keys with `ON DELETE` behaviour defined explicitly.
- **`answer_options` must always agree with `answers.value`.** For a `single_choice` or `multiselect` question the same choice is stored twice on purpose: as option keys in `answers.value` (the key, or a JSON array of keys), and as one `answer_options` row per chosen option. The text is what exports and results read; the rows are what make a chosen option impossible to delete (`ON DELETE RESTRICT`) and "who chose X" an indexed lookup. Because MySQL and MariaDB cannot point a foreign key into a JSON value, nothing in the database keeps the two in step. **Every write path that creates, changes or removes the answers of a response (today only `Responses::submit()`; later maybe drafts, editing until the survey closes, import or correction tools) must change both in the same transaction.** Writing only `answers.value` leaves an option that looks unused and can be deleted, which makes the stored keys point at nothing; writing only `answer_options` loses the answer. Deleting a response removes both (`answer_options.answer_id` is `ON DELETE CASCADE`). When editing of answers is added, it has to delete and re-insert the `answer_options` rows of the changed answer, not only update `answers.value`.
- **A question with answers is locked.** Once at least one `answers` row exists for a question, its prompt (in every language, a new language included), its `required` flag and the labels of all its options (every language) cannot be changed or removed, so an answer keeps the meaning it had when it was given. Free to edit: the position of a question and of an option, adding a new option (its first label is allowed; afterwards it is locked like the others), and the title and intro of a page. A change is refused with `AnswersLockedException`; writing the value that is stored already is not a change. The check is `Questions::hasAnswers()` (the same condition as the delete protection and `answer_count`), run under the survey-row lock that `Responses::submit()` takes too (`Questions::withSurveyLock()`), so an answer cannot arrive between check and write. A foreign key can refuse a delete but not an update of text, which is why this is enforced in the repositories (`Questions::savePrompt/deletePrompt/update`, `QuestionOptions::saveLabel/deleteLabel`) and not in the admin form alone; the admin form shows the fields read-only and says why. **Every write path (admin, a future import tool, API) must go through those methods.** An import that updates by `import_key` stays idempotent only for text that is unchanged; changed text for an answered question is an error to report, not something to write.
- **The survey editor: two tabs, pages as page breaks.** `admin/survey-edit.php` has a *Questions* tab (the default) and a *Settings* tab (`?tab=settings`: status, answer mode, public flag, the survey link, delete, and the translatable title and description; the default language is shown read-only). The Questions tab is one continuous list of all questions in order (page, then position). A page break is simply "the next question starts a new page"; the data stays `survey_pages` and `questions.page_id/position`, with no schema change. `?locale=` picks the language of the texts being edited, `?edit=<question id>` opens one question (and its options) and `?edit_page=<page id>` opens the title form of one page. The old `?page=` and `?question=` parameters of the page-by-page editor are no longer read: a request that carries them shows the plain Questions tab.
- **Repository operations behind the list** (all in `SurveyPages` and `Questions`, so any caller, not only the admin form, gets the same rules). `SurveyPages::insertBreakAfter()` moves the rest of a page to a new page behind it (refused after the last question of a page, so no empty page is made). `SurveyPages::removeBreak()` merges a page into the previous one and deletes its title and intro (refused for the first page, which has no break above it: a survey always keeps its first page). `Questions::moveTo()` / `moveBy()` move a question in the order of the whole survey; it joins the page of the question now in front of it, or the first page at the top. `Questions::delete()` drops a page it leaves empty, and `SurveyPages::dropEmpty()` never removes the only page. All of them go through `SurveyPages::locked()` (a transaction holding the survey-row lock, the same lock `Responses::submit()` takes), read the current order inside it with `SurveyPages::layout()` and write the result back with `SurveyPages::apply()`, which writes only `page_id` and `position` (rows that already match are skipped), renumbers pages 1..n and the questions of each page 1..n, and refuses to delete a page that still has questions (`questions.page_id` is `ON DELETE CASCADE`, so questions are moved out first). They never write wording, required flag or options, so they are allowed for answered questions and do not go through the lock guard above. **Branching rules (PR 2) must validate moves**: a rule's source question has to stay on an earlier page than its target, and moving or re-paging a question can break that.
- **Editing is split into small requests; there is no bulk save.** The former bulk actions `save_questions` (every question of a page in one POST) and `save_options` (every option of a question in one POST), and `add_page` / `delete_page`, no longer exist: a POST to them gets "Unknown action". They were the `max_input_vars` problem (about 3 fields per question, 3 per option). What replaced them, with the number of fields each posts: `list_action` (a break, a move up or down, a delete; `_csrf`, `action`, and the one pressed button `act=<what>:<id>[:<id>]`: 3 fields), `move_question` (to a place by number: 4), `save_question` (prompt and required of one question: 6), `add_question` (6), `save_page` (title and intro of one page: 6), `save_option` (label and position of one option: 7), `add_option` (7), `save_settings` and `save_translation` (a handful each). **No action grows with the number of questions or options; keep it that way: a new action must post a bounded number of fields.** The list's buttons share one small form (`<form id="actions">`, buttons attach with `form="actions"`; the browser sends only the pressed button), so a page of 400 questions has one such form, not 400. The `_end` sentinel stays the last field of every form with more than a few fields and is checked right after the CSRF check. The tests prove this with a 400-question survey, a 168-option question and a server limited to `max_input_vars=100`, and count the fields of every form on the rendered pages.
- **The Settings tab holds the survey-level fields and the participants of an invited-only survey.** `invited_only` (migration 0010) is only allowed for identified surveys (a CHECK and a handler check); `survey.php` answers a signed-in member who is not on `survey_invitations` with 403. The participant actions `invite_member`, `uninvite_member`, `add_member` and `rename_member` follow the same rule as every other action: one scoped POST each (3 to 5 fields), one form per person in the list, so a long participant list never grows a single request. Turning `invited_only` off (unticking it, or switching to anonymous) removes the participant list, but only after a confirmation view in the Settings tab that names the number of people: the first save changes nothing and redirects to that view; the confirming POST carries the pending settings and the count shown (about 8 fields). It takes the survey row lock, re-counts, and applies the clear, `setAccess` and `setStatus` in one transaction; a missing, forged or stale count changes nothing and asks again. An empty list, a list kept while the switch is off, and a change that keeps the switch on need no confirmation.
- **Question groups and conditions.** In the interface and the docs a *question group* is a survey page (the table stays `survey_pages`). A condition decides whether a group or a single question is asked, from answers on an *earlier* group; there is no reveal on the same page and no JavaScript.
  - **Shape.** A rule has one target (a group or a question) and one source question. Rules of one target that share a `group_no` must all hold (AND); the target is asked if at least one `group_no` holds (OR). A target without rules is always asked. Operators by source type: single choice `equals`, `not_equals`; multiselect `includes`, `not_includes`; number `equals`, `not_equals`, `gt`, `gte`, `lt`, `lte`; every type `answered`, `not_answered`; free text and e-mail only `answered` / `not_answered`. Limits: 20 rules per target, 200 per survey, 20 sets.
  - **Evaluation** (`src/survey_rules.php`, pure, no database). Groups are walked in order and a rule only looks at the answers of questions that were really asked, and knows which questions those were (the `asked` map). A source that was **not asked** (it is on a group that did not apply, or its own rule did not hold, so a chain "C depends on B, B is hidden by A" is the case) has nothing to look at, not even a blank answer: every operator is false except `not_answered`, which is true. That includes `not_equals` / `not_includes`, so "C unless B = x" does not show C when B was never asked; the `required` flag on B does not change this, since a required question that is not asked is not required either. A source that was **asked and left blank** (only possible for an optional source): `answered` false, `not_answered` true, `gt`/`gte`/`lt`/`lte` false, and `not_equals` / `not_includes` are the exact negation of `equals` / `includes`, so they are **true** (provisional; see "Checked against constructed examples only" below). Since 18.12.2026 a rule's source must be required, so for a source that is always asked the blank case cannot occur; it remains for rules created earlier (no migration changed them) and as the safe behaviour of the evaluator. Numbers are compared as numbers (`10 > 9`), after the value passed `-?[0-9]{1,15}`; anything else is false and never throws.
  - **Where it is enforced.** `survey.php` validates with `survey_validate_with_rules()`: a question that is not asked is not required, not validated and not stored, whatever was posted for it. The write-time guards are in `SurveyRules` (source on an earlier group than the target, operator fits the type, value is a real option or a whole number, the caps, no duplicate), all inside `SurveyPages::locked()`. `SurveyPages::apply()` ends with `SurveyRules::assertOrder()`, so every layout change (moving a question, adding or removing a break) that would put a source on or after its target's group is refused and rolled back. A group with conditions cannot be merged into the one above (`removeBreak`), a source question and an option named by a rule cannot be deleted (`Questions::delete()` and `QuestionOptions::delete()` check this themselves, under the survey lock, and throw `RuleInUseException` with the rule ids; the `RESTRICT` of the source foreign key is only the backstop), and `Surveys::deleteWithoutResponses()` removes the rules first (deleting a survey cascades into its questions in an order that follows the constraint names, so the `RESTRICT` would otherwise refuse it). There is no way to set a page's position directly: the order of pages and questions changes only through `SurveyPages::apply()`, which ends with the order check. Moving a question into or out of a group with conditions changes whether it is asked; that is an ordinary layout change.
  - **Lock.** A rule whose target (the question, or any question of the group) has recorded answers cannot be added, changed or removed (`AnswersLockedException`), because that would change what "no answer" means. Rules whose target has no answers stay editable even when the source has answers.
  - **A survey with conditions is answered page by page (PR 3).** A survey with at least one row in `survey_rules` is "paged" (`$paged = $rules !== []` in `survey.php`); a survey without rules keeps the single scrolling page, unchanged, as a separate code branch. Rules imply two or more pages, so there is no review step for a one-page survey. The "Only applies if" note no longer exists: a question that is shown applies, so the native `required` attribute is back on every required question.
    - **The state.** Nothing is stored on the server between steps. The form carries `_state` = `base64url(json) . "." . hmac`; the MAC is `auth_hmac('survey-state-v1', slug|user id|payload)` (user id 0 for anonymous), so a state works only for its survey and its respondent. The JSON is `{"v":1,"exp":<unix, 12 h, renewed on every response>,"page":<id of the page shown>,"a":{"<question id>":"<text>"|["<option key>",...]}}`; it holds answers only. Which pages are on the path, the page number and the length are recomputed on every request from the answers, with the same walk as the final validation (`survey_validate_with_rules()`); there is no second visibility implementation. Code: `src/survey_state.php` (encode/decode, the MAC is checked before anything is decoded), `src/survey_flow.php` (`survey_flow_advance()`, pure), `survey_pages_on_path()` and `survey_path_estimate()` in `src/survey_rules.php`.
    - **One POST per step**, to the plain address: `_state`, `nav`, `q[]`, `_end`, and the usual `_form` (anonymous) or `_csrf` (identified). `nav`: `next` (the default for anything unknown) merges the posted answers of the **current page's questions only** (a forged `q[<other>]` is ignored) and validates; an error on that page is a 422 with the same page, what was typed and the old state; otherwise the first later page that has at least one asked question is shown, or the review step when none is left. `back` merges the same way but is never blocked by errors. `goto:<page id>` (Change on the review step) only works for pages on the path. `submit` walks **all** answers again; an error anywhere shows the first page with an error (422), otherwise the answers are stored as in the single-page form (same `Responses::submit()`, same 303 to `?thanks=1`). The review step proves nothing; the final walk does. Next and Submit come first in the DOM so Enter presses them; Back and Change carry `formnovalidate` so a required field does not block going back.
    - **Restart versus refusal.** A refused answer (422) never loses anything. A state that is missing, altered, expired, for another survey or user, or too large to read is not an error page: the respondent gets the first page again with a notice (200), and what they had typed is lost. A POST without `_end` is refused (422) as before.
    - **"Page N of up to M."** N counts the pages on the path up to the current one. Later pages are counted as visible if some question on them is asked and every rule that applies to it looks at a page *before* the current one (its answer is known); as undecided if a rule that applies looks at the current page or a later one (the current page's answers are still being given); otherwise they are hidden. With undecided pages the heading says "Page N of up to M", otherwise "Page N of M". It is an estimate for display; the path itself is always the walk.
    - **The throttle counts the final submit only.** `survey_submission_throttled()` writes a `login_attempts` row, so in paged mode it runs when `nav=submit` has passed the walk, not on every step.
    - **Deliberate exception: page changes are rendered from the POST, not redirected (no PRG).** The rule in section 3.2 is POST then redirect; this flow is the exception because the state is too large for a URL and anonymous respondents have no session or cookie to keep it in. The cost: browser Back or reload on a step may ask to resubmit the form. The in-page Back button is the supported way back, and the response is sent with `Cache-Control: no-store`. The final submit does redirect (303).
    - **The browser's own Back button (found in a manual browser check; known, not fixable without a redirect or a cookie).** The browser keeps one history entry per request. The first page is a GET, every later page is a POST result. So: **Back from page 2 goes to the GET entry of page 1, which is a fresh, empty first page with no notice**, and what the respondent had typed is silently gone (nothing server-side holds it, and a GET carries no state). **Back from page 3 or later goes to a POST entry**, and the browser shows its own "Resubmit the form?" page (the response is `no-store`, so it cannot be shown from the cache); confirming it re-sends that step's form with its state, which works but is confusing. Mitigation: every step page and the review carry a fixed hint under the buttons (`survey.back_hint`, class `survey-step-hint`) asking the respondent to use the Back button of the page; the in-page Back is the supported route and loses nothing. The hint is not shown on a single-page survey, where there is no flow to lose.
    - **Size cap.** The state is limited to 64 KB (`SS_SURVEY_STATE_MAX`, bytes of the JSON; a text answer may have 5,000). If a step would make it larger, the respondent stays on the page with an error (422) and what they typed is kept in the fields; nothing is cut off and the cap is not raised silently. See the list below.
    - **Named risk: the survey's rules change while someone is mid-flow.** If an administrator adds the first rule while a respondent holds the single-page form, that POST has no `_state`; if the last rule is removed while a respondent holds a state, the single-page branch gets a POST with a `_state`. Both are handled as a restart with a notice, and **the respondent loses all their progress**. This is a different failure from the accepted risk below (there a single answer is judged by an older rule; here the whole run is dropped). It is narrow, because rules cannot be added or removed for a target that already has answers, but it is not zero; it is accepted and documented, not worked around. A language change in the middle of a flow (a plain link) also starts again, since it is a GET.
  - **Accepted risk: the public submit reads the rules outside the survey lock.** `survey.php` validates against the rules it loaded, and `Responses::submit()` takes the survey lock only to store. If an administrator adds or changes a condition on a target that has no answers yet in that window, one answer validated under the old condition is stored under the new one. It is the same kind of window as the `required` flag has (a question can be made required, or not, between validation and storing), it is narrow, and it is accepted; closing it would mean evaluating the rules again inside `submit()`. It only exists until the target has its first answer, because then its conditions are frozen.
  - **Analysis caveat.** From the first condition on, "no answer" to a conditional question means either skipped or not asked; the stored data does not say which unless the rules are replayed (they are data, so that is possible).
- No personal data in URLs or logs; IP addresses are not stored with responses.

### Checked against constructed examples only

Behaviour that was decided and tested with invented surveys, not with real data. **Re-verify these with the volunteer-registry import (PR 4) before relying on them.**

1. **`not_equals` / `not_includes` on a source that was asked and left blank are true** (the exact negation of `equals` / `includes`). A source is required since 18.12.2026, so this only concerns rules created earlier and the evaluator's safe behaviour.
2. **A required source that is not asked is not required either**, and every operator except `not_answered` is false for it. The interplay of "source must be required" and "source on a hidden page" was checked on short chains (A hides B, B is the source of C), not on a real registration form.
3. **The 64 KB state cap.** Chosen so that a few dozen long text answers fit; refused with an error, never truncated. Real forms may have more or longer free-text fields than the examples (the tests use 14 questions of 5,000 characters to reach it).
## 7. Migrations and updates

- Migrations live in `src/migrations/NNNN_description.sql`, are
  **forward-only**, idempotent where possible, and never drop user data
  without a prior copy step.
- `src/migrate.php` runs on bootstrap when `VERSION` is newer than the last
  applied migration set: it takes a MySQL `GET_LOCK()`, applies pending
  migrations in order, records them in `schema_migrations`, releases the lock.
  Concurrent requests wait or get HTTP 503.
- While `/.maintenance` exists, every request returns HTTP 503 with a
  maintenance page and performs no writes.

## 8. Configuration

Loaded in this order, later files override earlier ones (`array_replace_recursive`):

1. `config/defaults.php` – shipped with the code
2. `config/instance.php` – instance preferences (deployed from the instance repo)
3. `config/secrets.php` – credentials (`app_key`, `database`) rendered at deploy time
4. `config/local.php` – written on the server (e.g. by the installer)

Each file `return`s an array. Missing optional files are skipped.

```php
// config/secrets.php (example shape)
return [
    'app_key' => '…random…',
    'database' => [
        'driver' => 'mysql', 'host' => 'localhost', 'port' => 3306,
        'name' => '…', 'user' => '…', 'password' => '…', 'charset' => 'utf8mb4',
    ],
];
```

## 9. SEO

- One canonical URL per page and language (`<link rel="canonical">`),
  `hreflang` alternates for all languages plus `x-default`.
- Unique `<title>` (`page – site name`) and `<meta name="description">` per
  page; page descriptions are editable by the site admin (`meta_description`).
- Open Graph and Twitter card tags with a 1200×630 share image
  (`assets/img/og-image.png`, setting `og_image`).
- JSON-LD (`schema.org/WebSite`) on the front page.
- `/sitemap.xml` (all indexable pages × languages with `xhtml:link` alternates)
  and `/robots.txt` referencing it, both generated by PHP.
- Imprint and privacy policy are always `noindex, nofollow` (meta tag and
  `X-Robots-Tag` header) and are not listed in the sitemap.
- Error pages are `noindex, follow`.
- Semantic HTML: one `<h1>` per page, landmarks, `lang` attributes.

## 10. Security

- Escape all output with `e()`; templates never echo raw variables.
- Sessions: `HttpOnly`, `Secure`, `SameSite=Lax`, ID regenerated on login.
- Passwords: `password_hash()` / `password_verify()` with `PASSWORD_DEFAULT`;
  login throttling per account and IP (stored in DB, IP hashed).
- CSRF token on every form.
- Headers: CSP `default-src 'self'` (no inline scripts/styles), `X-Content-Type-Options`,
  `Referrer-Policy`, `X-Frame-Options: DENY`, HSTS.
- Uploads: stored under `uploads/` with random names, MIME type checked with
  `finfo`, size-limited, served only via `media.php` after permission checks,
  with `Content-Disposition` and `X-Content-Type-Options: nosniff`.
- No cookies besides the session cookie; no tracking; no third-party requests.
- Mail (`src/mail.php`): plain text through PHP's `mail()`, no library and no
  external service. Recipient and sender (`mail.from`) must be valid ASCII
  addresses without line breaks; every header is fixed by the code, the only
  request-derived header value is the cleaned subject; without a valid
  `mail.from` nothing is sent. The `log` transport (`mail.transport`) writes
  the message to `data/mail/` (mode 0600, closed to the web) instead of
  sending it, for development and tests only, because the files can contain
  live links. `mail()` returning true means "handed to the mail server", not
  "delivered": operators need SPF and DKIM for the sender domain.

## 11. PHP extensions

Required: `pdo_mysql`, `mbstring`, `json`, `fileinfo`, `session`.
Optional: `intl` (localised date/number formats).

## 12. Development and CI

- Local: `php -S localhost:8000 -t . tools/dev-router.php` (router emulating `.htaccess`).
- CI: `php -l` and smoke tests on PHP 8.3 and latest 8.x; migrations and seed
  sync (incl. "admin edits survive a newer seed") and all tests against MySQL 8.4,
  MariaDB 10.6 and MariaDB 11.4 service containers.
- `php tools/migrate.php` applies migrations from the command line.
- `php tests/run.php` runs the unit tests (no dependencies, no database);
  `SS_TEST_DB=1 php tests/run.php` adds the database tests, which **empty the
  member and login tables** – only for a throw-away test database (CI). The
  runner refuses any database whose name is not `test` or does not end in
  `_test`, unless you confirm that exact name with `SS_TEST_DB_CONFIRM=<name>`.
  `SS_TEST_DB=1 SS_TEST_HTTP=1 php tests/run.php` also starts PHP's built-in
  server and tests the pages over HTTP (login, logout, setup, dashboard,
  routing); it needs an `app_key` in `config/secrets.php` and creates and
  removes `data/setup-token`.
- Coding style: PSR-12, `declare(strict_types=1)`, typed parameters and returns.
- Releases: semantic version tags `vX.Y.Z` with GitHub release notes; breaking
  changes and new config keys are listed explicitly.
