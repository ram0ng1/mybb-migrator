# MyBB Migrator (`ramon/mybb-migrator`)

A faithful, **ID-preserving** migrator from **MyBB** (with the *DVZ Hash* password
plugin) to **Flarum 2**. It is a Flarum extension that ships a suite of
`php flarum mybb:*` console commands. Unlike a generic importer, it keeps the
original primary keys (`uid -> users.id`, `tid -> discussions.id`, `pid -> posts.id`,
`fid -> tags.id`, custom `gid -> groups.id`) so every cross-reference (likes,
mentions, quotes, polls, PMs, trader feedback) lands on the right row.

What it migrates:

- **Users** (IDs preserved) + **original passwords kept working** (MyBB classic
  and DVZ Hash / bcrypt), transparently upgraded to Flarum bcrypt on first login.
- **Groups** (custom groups, IDs preserved) and **role mapping** (MyBB Admin/Mod ->
  Flarum Admin/Mod, Banned -> suspended, Awaiting Activation -> unconfirmed e-mail).
- **Forums -> Tags** (hierarchy preserved) and **per-forum view restrictions**.
- **Threads -> Discussions** and **Posts -> Posts**, with **BBCode -> Flarum**
  conversion (s9e), mojibake repair, sticky/locked/soft-deleted flags, and
  extraction of user/post **mentions**.
- **Likes**, **Subscriptions**, **Private Messages** (-> `flarum/messages`, with
  `ernestdefoe/group-messages` groups and `ernestdefoe/pigeonhole` folders),
  **Polls** (-> `fof/polls`), **iTrader feedback** (-> `huseyinfiliz/traderfeedback`),
  **Community Reviews** (-> `ernestdefoe/community-reviews`), **avatars** (URL
  backfill), **signatures**.

---

## 1. Requirements

| Requirement | Notes |
|---|---|
| PHP `^8.3` | with `ext-pdo` (MySQL) enabled — used to read the MyBB DB |
| Flarum `^2.0` | target install |
| MySQL/MariaDB | both the MyBB source DB and the Flarum DB |
| CLI access | the migration is run entirely through `php flarum mybb:*` |

### Target Flarum extensions

These must be installed **and enabled** *before* migrating, because the commands
write directly into their tables:

| Extension | Used for |
|---|---|
| `flarum/tags` | forums -> tags (**required** — content depends on tags) |
| `flarum/likes` | `mybb:likes` |
| `flarum/mentions` | user/post mentions extracted by `mybb:content` |
| `flarum/subscriptions` | `mybb:subscriptions` |
| `flarum/suspend` | banned users -> suspended |
| `flarum/sticky` | sticky threads -> `is_sticky` |
| `flarum/lock` | closed threads -> `is_locked` |
| `flarum/approval` | soft-deleted / unapproved state |
| `flarum/bbcode` + `flarum/markdown` | rendering of converted BBCode |
| `flarum/messages` | private messages (`mybb:messages`) |
| `ernestdefoe/group-messages` | PMs with 3+ participants (skipped without it) |
| `ernestdefoe/pigeonhole` | MyBB custom PM folders + archive (not migrated without it) |
| `fof/polls` | polls + votes |
| `ernestdefoe/rubric` | thread prefixes (`mybb:prefixes`) |
| `fof/upload` | attachments / uploaded files |
| `huseyinfiliz/traderfeedback` | iTrader trader feedback |
| `ernestdefoe/community-reviews` | Community Reviews (product reviews) |
| `michaelbelgium/mybb-to-flarum` | **optional companion** — see below |

### About `michaelbelgium/mybb-to-flarum`

You do **not** need it at all. This extension has **no admin settings page** of
its own — the MyBB database credentials are supplied **via CLI flags** and the
extension stores them itself (see *Configuration* below). All data logic lives in
this extension's own `mybb:*` commands.

The companion extension is only useful for **copying the physical files**
(avatars / attachments) into `public/assets/...`, since this migrator only
backfills `users.avatar_url` and references attachments — it does not move files.
If you copy those files manually, you can skip the companion entirely.

> Note on settings keys: the credentials are stored under the keys
> `mybb_host`, `mybb_port`, `mybb_user`, `mybb_password`, `mybb_db`,
> `mybb_prefix`. These happen to be the same keys the companion extension uses,
> so if it *is* installed, filling its admin page is just an alternative way to
> set the same values. The values are written by **this** extension's commands
> regardless — no companion required.

---

## 2. Installation

```bash
# from the Flarum root
composer require ramon/mybb-migrator
php flarum migrate            # creates the mybb_legacy_passwords table
php flarum cache:clear
```

Enable the extension in the Admin panel. Make sure all *target extensions* above
are installed and enabled first.

---

## 2.1. Quick start (full command sequence)

Copy-paste, **edit the credentials on the first line**, and run from the Flarum
root (`d:\laragon\www\flarum`). Only the first command carries the connection
flags — every later command reuses them from `settings`.

```powershell
# 1) FIRST command sets + stores the MyBB DB connection (edit these values!)
php flarum mybb:groups --force --host=127.0.0.1 --port=3306 -u root -p YOUR_PASSWORD -d your_mybb_db --prefix=dfsmybb_

# Phase 1 — core (order matters)
php flarum mybb:users        --force
php flarum mybb:avatars      --force
php flarum mybb:tags         --force
php flarum mybb:content      --force
php flarum mybb:likes        --force
php flarum mybb:permissions  --force
php flarum mybb:forum-perms  --force

# Phase 2 — secondary content
php flarum mybb:subscriptions  --force
php flarum mybb:messages       --force
php flarum mybb:polls          --force
php flarum mybb:prefixes       --force
php flarum mybb:trade-feedback --force
php flarum mybb:reviews        --force
php flarum mybb:make-admin --username YOUR_USERNAME --force

# rebuild caches / search index
php flarum cache:clear
```

> **Tip — stop on first error.** Wrap Phases 1–2 in a loop so a failure halts the
> whole run (each step depends on the previous one):
>
> ```powershell
> php flarum mybb:groups --force --host=127.0.0.1 --port=3306 -u root -p YOUR_PASSWORD -d your_mybb_db --prefix=dfsmybb_
> $steps = @(
>   'mybb:users','mybb:avatars','mybb:tags','mybb:content','mybb:likes',
>   'mybb:permissions','mybb:forum-perms','mybb:subscriptions','mybb:messages',
>   'mybb:polls','mybb:prefixes','mybb:trade-feedback','mybb:reviews'
> )
> foreach ($s in $steps) {
>   Write-Host "==> php flarum $s --force" -ForegroundColor Cyan
>   php flarum $s --force
>   if ($LASTEXITCODE -ne 0) { Write-Host "FAILED at $s — stopping." -ForegroundColor Red; break }
> }
> ```

Then run the **Phase 3** clean-up passes you need (see §4). Linux/macOS users:
replace `^`/backtick line breaks with `\` and run under `bash`.

---

## 3. Configuration (MyBB database connection)

This extension has **no admin UI**. You point it at the MyBB database entirely
through CLI flags. Each command resolves the connection in this priority order:

1. the CLI flag you pass (`--host`, `-u`, `-p`, ...);
2. otherwise the value previously stored in Flarum `settings`;
3. otherwise a built-in default.

After resolving, **it writes the values back to `settings`** — so you pass the
flags **once** (on the very first command) and every later command only needs
`--force`. No settings page, no companion extension required.

Every command shares these options:

```text
--host        MyBB DB host        (default 127.0.0.1)
--port        MyBB DB port        (default 3306)
-u, --user    MyBB DB user        (default root)
-p, --password MyBB DB password   (default empty)
-d, --db      MyBB DB name         (default mybb)
--prefix      MyBB table prefix    (default mybb_)
```

> In this project the live MyBB tables used the prefix **`dfsmybb_`**.

Example (first command sets and stores the connection):

```bash
php flarum mybb:groups --force \
  --host=127.0.0.1 --port=3306 -u root -p secret -d mybb_old --prefix=dfsmybb_
```

After that, later commands can be run with just `--force`.

---

## 4. Migration order

> All write commands require `--force`. Most support `--dry-run` to preview.
> Run from the Flarum root: `php flarum <command>`.

### Recommended order at a glance

The order below is **not arbitrary** — it is the exact sequence enforced by the
ID/foreign-key dependencies between MyBB and Flarum. Run the phases top to bottom.

| Phase | # | Command | What it does |
|---|---|---|---|
| **0** (optional) | — | `mybb:wipe` | clears Flarum content for a clean re-run |
| **1 — Core** | 1 | `mybb:groups` | custom groups (gid≥8), IDs preserved |
| | 2 | `mybb:users` | users (uid=id), captures passwords, maps groups |
| | 3 | `mybb:avatars` | backfills `users.avatar_url` |
| | 4 | `mybb:tags` | forums → tags (fid=id) + hierarchy |
| | 5 | `mybb:content` | threads → discussions (tid=id), posts (pid=id), BBCode→Flarum, mentions |
| | 5b | `mybb:discussion-views` | thread views → `discussions.view_count` (only needed if the views theme was enabled after `mybb:content`) |
| | 5c | `mybb:user-notes` | personal notepad (UserCP) → profile Notes tab (`ramon/dfs`, `dfs_user_notes`) |
| | 6 | `mybb:likes` | post likes |
| | 7 | `mybb:permissions` | default + custom-group permissions |
| | 8 | `mybb:forum-perms` | per-forum view restrictions → tag perms |
| **2 — Secondary** | 9 | `mybb:subscriptions` | thread/forum follows |
| | 10 | `mybb:messages` | private messages (`flarum/messages` + group-messages + pigeonhole) |
| | 11 | `mybb:polls` | polls + votes (`fof/polls`) |
| | 11b | `mybb:prefixes` | thread prefixes → Rubric (`ernestdefoe/rubric`): name, color, forums, staff-only; tags each discussion. Never deletes; reuses existing prefixes; `--overwrite` replaces a prefix already set |
| | 12 | `mybb:trade-feedback` | iTrader (`traderfeedback`) |
| | 13 | `mybb:reviews` | Community Reviews (`community-reviews`) |
| | 14 | `mybb:make-admin` | promote your own account to Admin |
| **3 — Cleanup** | — | `mybb:fix-*` / `mybb:revert-*` | data-specific fidelity passes — run only what you need |

> **⚠️ Golden rule:** if any command fails, **stop and fix it before continuing** —
> each step depends on the previous one. Always **back up the Flarum database**
> before you start, and use `--dry-run` first wherever it is available.

**Before you start, confirm:**

- [ ] Flarum DB **backed up**.
- [ ] All *target extensions* (§1) installed **and enabled**.
- [ ] `php flarum migrate` run (creates `mybb_legacy_passwords`).
- [ ] MyBB DB credentials known (host/port/user/password/db/**prefix**).

### Phase 0 — Preparation

```bash
# OPTIONAL: wipe existing Flarum content for a clean re-run
# (keeps schema, core groups and settings)
php flarum mybb:wipe --force
```

### Phase 1 — Core data (order matters — IDs/foreign keys depend on it)

```bash
php flarum mybb:groups   --force      # 1. custom groups (gid>=8), IDs preserved
php flarum mybb:users    --force      # 2. users (uid=id), legacy passwords captured, groups mapped
php flarum mybb:avatars  --force      # 3. backfill users.avatar_url (files copied separately)
php flarum mybb:tags     --force      # 4. forums -> tags (fid=id) + hierarchy
php flarum mybb:content  --force      # 5. threads -> discussions (tid=id), posts -> posts (pid=id),
                                      #    BBCode->Flarum, mentions, sticky/locked/soft-deleted
php flarum mybb:likes        --force  # 6. post likes
php flarum mybb:permissions  --force  # 7. default + custom-group permissions
php flarum mybb:forum-perms  --force  # 8. per-forum view restrictions -> tag perms
```

Why this order:

- **groups before users** — users get attached to custom groups by ID.
- **users before content** — posts/discussions reference `user_id`.
- **tags before content** — discussions are attached to tags (`discussion_tag`).
- **content before likes/mentions/quotes** — those reference `posts.id` /
  `discussions.id`, which are only correct because content preserves `pid`/`tid`.

### Phase 2 — Secondary content (after users + content exist)

```bash
php flarum mybb:subscriptions --force   # thread/forum follows -> flarum/subscriptions
php flarum mybb:messages      --force   # private messages -> flarum/messages (see "Private messages" below)
php flarum mybb:messages-drop-byobu --force # optional, after checking: delete the old fof/byobu PM copy
php flarum mybb:polls         --force   # polls + votes -> fof/polls
php flarum mybb:prefixes      --force   # thread prefixes -> Rubric (safe on a live forum)
php flarum mybb:trade-feedback --force  # iTrader feedback -> traderfeedback
php flarum mybb:reviews       --force   # Community Reviews -> ernestdefoe/community-reviews
php flarum mybb:discussion-views --force # thread views, if the views theme came after mybb:content
php flarum mybb:user-notes --force       # personal notepads -> profile Notes tab (ramon/dfs)
php flarum mybb:make-admin --username ramon --force   # promote your own account to Admin
```

#### Discussion views (`mybb:discussion-views`)

`mybb:content` copies each thread's view count, but only when
`discussions.view_count` already exists, and that column is created by the theme
that shows views (`ramon/dfs`). If the theme was enabled after the migration,
the old counts were left out and every discussion started from zero. This command
fills them in afterwards and touches nothing else, so it is safe on a live forum.

By default the MyBB number is **added** to what Flarum counted since the
migration. Use `--replace` to overwrite instead (and to run it a second time,
since adding twice doubles the counts).

```bash
php flarum mybb:discussion-views --dry-run   # how many discussions would change
php flarum mybb:discussion-views --force
php flarum mybb:discussion-views --force --replace   # re-run: MyBB value only
```

#### Personal notes (`mybb:user-notes`)

MyBB keeps a private notepad per user (User CP → Notepad, `users.notepad`).
This command copies it into the profile **Notes** tab of the `ramon/dfs` theme
(table `dfs_user_notes`, created by `php flarum migrate` after updating the
theme). Since `mybb:users` keeps the uid as the user id, each note lands on the
same person. It touches nothing else, so it is safe on a live forum.

It is plain text on both sides: line breaks and the forum's mojibake are fixed,
nothing else is converted. Users who already wrote notes in Flarum are
**skipped** (their text is kept), so running it again is safe. Use `--replace`
to overwrite them with the MyBB notepad.

```bash
php flarum mybb:user-notes --dry-run   # how many notes would be written
php flarum mybb:user-notes --force
php flarum mybb:user-notes --force --replace   # overwrite notes already written in Flarum
```

#### Community Reviews (`mybb:reviews`)

Moves the MyBB *Community Reviews* plugin into `ernestdefoe/community-reviews`,
keeping every MyBB id (so links like `/reviews/i/{id}-{slug}` are predictable and
re-runs are idempotent: rows already present are skipped, never duplicated or
overwritten).

| MyBB (`{prefix}community_reviews*`) | community-reviews | Notes |
|---|---|---|
| `_categories` (id, name, order) | `community_review_categories` | flat (no parent); slug generated like the extension's admin does (`razors`, `razors-2`…) |
| `_fields` (id, category_id, name, order) | `community_review_criteria` | weight 1 = MyBB's plain average |
| `_products` (id, category_id, name, date, user_id, views) | `community_review_items` | `views` → `view_count`; slug = `Str::slug(name)`; status `approved` |
| `community_reviews` (id, product_id, user_id, date, price, url, comment) | `community_reviews` | `comment` → `body` (BBCode converted, then parsed by Flarum's formatter, same as the extension stores it); status `approved` |
| `_merchants` (review_id, user_id) | `community_reviews.merchant_id` | |
| `_review_fields` (id, review_id, field_id, comment, rating) | `community_review_scores` | `rating` 1-5 → `score`; a 0 means "not rated" and is skipped; a score for a criterion of another category than the item's is skipped |
| `_photos` (id, review_id, url, thumbnail_url, order) | `community_review_photos` | see `--photos` |
| `_comments` (id, product_id, review_id, user_id, date, comment) | `community_review_comments` | `review_id` kept only when that review belongs to the same item |

Authors missing from Flarum become `NULL` (shown as *[deleted]*), except photo
owners, which the extension requires: a photo then belongs to the reviewer, or
to `--photo-owner=ID`, or is skipped (and counted). Derived fields are always
recomputed at the end: each review's `rating` (weighted average of its scores)
and `comment_count`, then every item and category through the extension's own
`Aggregates` (rating, ranking, per-criterion averages, star distribution,
thumbnail, counts, last activity). MyBB's `cached_rating` is not copied.

Photos (`--photos`):

- `link` (default) — the MyBB URL (imgur, for that plugin) goes to `url`/`thumb_url`,
  exactly like an imgur photo posted through the extension.
- `download` — each file is fetched with the migrator's `ImageFetcher` and handed to
  the extension's own `Photo\Uploader` (type check, WebP, thumbnail, private disk
  `storage/community-reviews`, served by `/reviews/photo/{id}`). A failed download
  keeps the link, so nothing is lost.
- `skip` — no photos.

Paths stored relative to the MyBB site are resolved against `--photo-base-url`
(default: the panel's *old site URL*); without one they are skipped and counted.

**"not ranked yet"** on a product means it has fewer reviews than *Reviews before a
product is ranked* (Community Reviews settings, default 3): its rating is shown,
but it stays out of *Top rated* and the page's spotlight. The extension applies a
new value only to products that get a new review, so after changing it run:

```bash
php flarum mybb:reviews-refresh --dry-run   # how many products qualify now
php flarum mybb:reviews-refresh --force     # recompute every product and category
```

Already migrated with `--photos=link` (the default)? `mybb:reviews-localize-photos`
moves those photos to the forum later, without re-running the migration: every
review photo that is still a link (imgur) is downloaded and handed to the
extension's `Photo\Uploader`, and the same row becomes a local photo (same id,
review, position, owner and date; only `path`/`thumb_path`/size are filled and
`url`/`thumb_url` cleared, like a photo uploaded in the forum). A failed download
stays a link and is retried on the next run.

```bash
php flarum mybb:reviews-localize-photos --dry-run          # count, per host
php flarum mybb:reviews-localize-photos --force --limit=20 # a sample first
php flarum mybb:reviews-localize-photos --force            # the rest
```

```bash
php flarum mybb:reviews --dry-run                       # read + convert, write nothing
php flarum mybb:reviews --force --photos=download --photo-owner=1
# Old versions of this command wrote to tfb_* review tables. Clean them up
# (only tfb_review_categories/fields/field_ratings/photos/comments, tfb_products,
# tfb_product_reviews; the trader feedback tables are never touched):
php flarum mybb:reviews --purge-legacy --dry-run
php flarum mybb:reviews --purge-legacy --force
```

### Private messages (`mybb:messages`)

MyBB keeps **one copy of a PM per owner** — in each recipient's Inbox (or the
folder they moved it to) and, when "save a copy" was ticked, in the sender's
Sent Items. `mybb:messages` rebuilds every message from all of its copies
(so PMs sent without a saved copy are not lost) and writes them into
`flarum/messages`:

| MyBB | Flarum |
|---|---|
| PMs between two people | **one direct conversation per pair** (that is how `flarum/messages` works: it has no subjects and opens one conversation per pair). The subject is kept as a bold first line on the message that opens each new subject; `RE:` replies don't repeat it (`--no-subject-header` turns this off). |
| PMs with 3+ participants | a group of `ernestdefoe/group-messages`, one per participant set + subject, named after the subject, owned by whoever started it. **Skipped (and counted) when group-messages is not enabled.** |
| BCC recipients | a separate direct conversation with the sender — never added to the visible group, which would reveal them. |
| read / unread of each copy (`status`, `readtime`) | each member's `dialog_user.last_read_message_id` (stops before the first message they had not read) |
| custom folders (`users.pmfolders`, fid ≥ 5) | `ernestdefoe/pigeonhole` folders of that member. A conversation goes into the folder of the member's most recent copy that was in a custom folder. Inbox/Sent are not folders. |
| Trash (folder 4) | the message is migrated; if *all* of a member's copies of a conversation were in the trash (or deleted), it goes to that member's pigeonhole **archive** (read, out of the list, back on the next reply). |
| Drafts (folder 3) | **not migrated** — `flarum/messages` has no drafts and they were never sent (counted in the summary). |
| PMs to yourself | not migrated (a conversation needs two people). |
| participant no longer in Flarum | the conversation is **skipped** (counted), as before. `--keep-missing-users` keeps it for the members that exist, with the missing author shown as a deleted user — what `flarum/messages` does when an account is deleted. Not the default because the `flarum/messages` 2.0.2 frontend fails to open a conversation holding a message without an author (same with an account deleted in Flarum); re-run with the option once that is fixed. |

Bodies go through the same BBCode converter as posts and are stored already
parsed (no `mybb:fix-pm-parse` needed); mentions and `anyone_can_reply` are
filled in as the extension would. No notifications are sent.

**Re-running is safe.** Everything the command creates is recorded in
`mybb_migrated_dialogs` / `mybb_migrated_pm_folders` (run `php flarum migrate`
first). A re-run deletes and recreates only those conversations — and keeps,
untouched, any migrated conversation that got a new message, a reaction or a
reply in Flarum since. Conversations members started in Flarum are never
touched. Folders are reused, not recreated. `--dry-run` and `--limit=N` work as
usual.

#### Dropping the old fof/byobu copy

Earlier versions of `mybb:messages` wrote PMs as `fof/byobu` private
discussions. **Removing fof/byobu does not delete them**: disabling it changes
nothing, and uninstalling/purging it only drops the `recipients` table and the
`users.blocks_byobu_pd` column — the private discussions and their posts stay in
the database, hidden. Once the conversations look right in `flarum/messages`:

```bash
php flarum mybb:messages-drop-byobu --dry-run   # count what would go
php flarum mybb:messages-drop-byobu --force     # delete it
```

It deletes only private discussions (`is_private = 1`) with the old migrator's
signature (`slug` equal to the discussion id) — never a public discussion —
together with their posts, recipients, `discussion_user`, tags, notifications,
mentions, likes, reactions, flags and upload links. `--include-native` also
deletes the byobu private discussions members created in Flarum (needs the
`recipients` table, i.e. byobu not yet purged). It works before or after
removing fof/byobu.

### Media — remote images & attachments (opt-in, budgeted)

Migrated posts still load their images from wherever they were hosted (imgur,
the old domain, a dead image host). These two steps bring the files onto your
own server — into `public/assets/files`, the folder fof/upload's local adapter
uses — and repoint the posts at the local copies.

They are **outside** every guided sequence (`Run everything` never triggers
them): they hit the network and consume disk, so they are always an explicit
decision, taken with a limit, after eyeballing a sample.

**Nothing here has to be typed in by hand.** With the settings still empty, the
panel auto-detects on first open (and the commands do the same when run from the
CLI):

- **which hosts to localize** — the posts already migrated are scanned and their
  image hosts ranked by usage. The busy ones are applied; the long tail is listed
  on screen marked as left out, never dropped silently.
- **where MyBB's `uploads` folder is** — candidates near the Flarum install are
  probed and each one is *proven* against real `attachname` rows before being
  accepted. A guess that can't be proven is not used.

```bash
# Just one discussion — paste the URL straight from the browser
php flarum mybb:images --force --discussion=https://example.com/d/1661-some-thread

# See what would happen — no downloads, no writes
php flarum mybb:images --force --dry-run --hosts=i.imgur.com --limit=20

# Localize 20 images and stop, so you can look at the forum first
php flarum mybb:images --force --hosts=i.imgur.com --limit=20

# Happy with the result? Lift the budget
php flarum mybb:images --force --hosts=i.imgur.com,damnfineshave.com --limit=0 --max-mb=0

# Attachments: copy straight off the MyBB uploads folder (preferred)
php flarum mybb:attachments --force --uploads-dir=/var/www/mybb/uploads --limit=10

# A host that keeps answering 429 (imgur is the usual one): slow down, retry more
php flarum mybb:images --force --host-delay=1500 --retries=5

# Keep the originals byte for byte (no WebP, no resizing)
php flarum mybb:images --force --no-optimize

# Already migrated before optimization existed? Re-encode what is on disk
php flarum mybb:optimize-media --force --dry-run
php flarum mybb:optimize-media --force --limit=50
```

| Option | Meaning |
| --- | --- |
| `--hosts=a,b` | Hosts (or full URL prefixes) to localize. A bare host also matches its subdomains. Reads the panel setting when omitted. |
| `--all-hosts` | Localize every external image, ignoring the filter. |
| `--limit=N` | Max **new** URLs attempted this run — downloaded *or* failed. `0` = no cap. |
| `--max-mb=N` | Total download budget for the run. `0` = no cap. |
| `--max-file-mb=N` | Per-file cap; the download aborts mid-stream when exceeded. |
| `--discussion=X` | Only this discussion — accepts an id, a slug or a full Flarum discussion URL. Implies no per-run cap (the discussion *is* the scope) and gives the panel an exact progress percentage. |
| `--posts=N`, `--from-id=N` | Narrow the scan window. |
| `--dry-run` | Report only. |
| `--retry-failed` | Try URLs previously recorded as dead again. |
| `--relink-only` | No network at all: only re-apply URLs already downloaded. |
| `--uploads-dir=PATH` | *(attachments)* Copy from the MyBB `uploads` folder instead of downloading. |
| `--include-hidden` | *(attachments)* Also take attachments still pending approval. |
| `--host-delay=MS` | Minimum gap between requests to the **same** host (default 350 ms). Raise it when a host keeps answering `429`. |
| `--retries=N` | Retries for transient failures — `429`, `5xx`, timeouts (default 3), with exponential backoff that honours `Retry-After`. |
| `--timeout=S` | Seconds **without traffic** before giving up (default 20). A slow-but-progressing download is no longer killed. |
| `--quality=N` | Re-encoding quality, 30-100 (default 82). |
| `--max-dim=N` | Resize anything whose longest side exceeds N pixels (default 1600; `0` keeps the original size). |
| `--no-webp` | Optimize without converting to WebP — keeps the source format. |
| `--no-optimize` | Store the bytes exactly as downloaded: no re-encoding, no resizing. |
| `--imgur-client-id=ID` | imgur API Client-ID (overrides the panel). Each imgur image is resolved with one authenticated API call instead of guessing extensions at `i.imgur.com`. |
| `--imgur-daily-cap=N` | Maximum imgur API calls per UTC day, persisted across runs (default no local cap; `0` = no cap). Once reached, remaining imgur URLs are deferred to the next day. |
| `--no-defer` | Retry DNS/connection failures inline instead of pushing those URLs to the end of the run. |
| `--insecure` | Skip TLS certificate verification. Off by default: a host with a broken chain fails with a clear `curl 60` error instead of being silently accepted, because with verification off anyone on the network path could replace the images being imported. |
| `--private-dir=PATH` | Where private-discussion uploads actually live (overrides the panel setting; only relevant with `ramon/dfs` installed — see "Restricted tags" below). `storage/dfs-private-uploads` keeps pointing here via a symlink/junction. |
| `--locale=xx` | Language of this run's output (e.g. `pt-BR`). Defaults to the panel setting, then to the forum's `default_locale`. |

Scan order: **newest discussions first** (by discussion id, newest posts first
inside each), so a run with a budget localizes what readers open today before
it reaches the threads from 2010.

What makes re-running safe:

- Every URL processed is recorded in **`mybb_migrated_images`**. Successful ones
  are re-pointed without touching the network — that is the "skip images already
  populated" behaviour. Dead ones are remembered as `failed` and are not retried
  unless you ask.
- A **transient** failure is a different thing from a dead image, and is stored
  as `deferred`: HTTP `429`/`5xx`, a timeout, a connection reset. Those come back
  on their own next run — no `--retry-failed` needed. (Runs from before this
  distinction existed are reclassified by a migration, so URLs that only ever
  failed with `429`/timeout are queued again.)
- Local filenames are a hash of the source URL, so the same remote image always
  maps to the same local file; nothing is ever downloaded twice.
- The map is never loaded whole into memory: each page of 200 posts fetches
  only the rows for the URLs it contains, so a table with a million URLs costs
  the same RAM as one with a hundred.
- After `mybb:rebuild-formatting` (which re-derives posts from MyBB and brings
  the remote URLs back), run `php flarum mybb:images --force --relink-only` to
  re-apply the whole map in seconds.

Hosts that do not answer (dead DNS, refused connections) do not stall the scan:

- The first connection failure for a URL sends it to a **pending queue** instead
  of burning the inline retries; the scan moves on. When the scan is over, the
  queue is retried once more with the normal retries/backoff, and the posts
  whose images came back are rewritten then.
- Two consecutive connection failures on the same host **trip** it for the rest
  of the run: every further URL on that host is skipped instantly (no network)
  and stored as `deferred`. A domain like `s20.postimg.org` with 300 images
  costs two failed connections, not 300 × 6 retries. `--no-defer` restores the
  old inline behaviour.
- Hosts that **changed URL scheme** are rewritten before download. postimg is
  the known case: `http://s20.postimg.org/65kcb53xp/sotd.jpg` (2016, dead host)
  is tried as `https://i.postimg.cc/65kcb53xp/sotd.jpg` first, the original
  URL last. Other legacy postimg/postimage hosts (`sNN.postimg.cc`, `.io`,
  `postimage.org`) follow the same rule; page URLs (`/image/<id>/`) cannot be
  translated because they do not carry the file name.
- When a real server answered but the answer was no good — a `404`, imgur's
  `removed.png`, HTML instead of an image, or a `429` that ended the direct
  attempts — the same URL is retried through up to three **third-party
  mirrors**: DuckDuckGo's image proxy (`external-content.duckduckgo.com`), the
  **Wayback Machine** (`web.archive.org`, the only one able to serve an image
  the original host has since deleted) and `serveproxy.com`. Each is a
  different host from the original, so a `429` against imgur — or a rate
  limit against one of the mirrors themselves — does not block the others.
  The **order rotates per image**, so the same mirror is not hit first every
  time. `serveproxy.com` is skipped for imgur specifically: it re-encodes
  everything to AVIF, including the `removed.png` placeholder, in a way that
  leaves no trace in the response URL — that placeholder is caught by a
  byte-hash check regardless of which mirror served it. A pure connection
  failure (dead DNS, refused connection) does **not** reach the mirrors: that
  is what the deferred/host-trip handling above already covers, and retrying
  through a mirror would reuse the same broken network path.

imgur with an API Client-ID (Images tab, or `--imgur-client-id`):

- Register a free application at <https://api.imgur.com/oauth2/addclient> and
  paste the Client-ID. Each imgur image is then resolved with **one**
  authenticated call to `api.imgur.com/3/image/<id>` that returns the right
  direct link — instead of up to five guesses at `i.imgur.com` that get
  rate-limited. A `404` from the API is a definitive `failed`; downloading the
  returned link does not count against the API quota.
- The **daily cap** (default 10000, below imgur's ~12500/day per application)
  is counted per UTC day and persisted in `settings`, so it survives across
  runs and processes; the Images tab shows how much of today's quota is used.
  Once reached, the remaining imgur URLs are stored as `deferred` and picked up
  by a run on the next day. `X-RateLimit-ClientRemaining: 0` from imgur ends
  the day early as well — and that header is also imgur's answer to an
  **unknown Client-ID** (HTTP 429), so the console says which of the two it was.
- imgur's API does not answer over IPv6: those calls force IPv4 and skip IPv6
  exit interfaces from the rotation.

Dead-image handling worth knowing about:

- Redirects are followed, but the **final response is validated**: if it is HTML,
  the file is gone. `i.imgur.com/<id>.jpg` redirects to the `imgur.com/<id>` page
  when the stored object is actually a PNG, so the fetcher retries the other
  extensions of the same id before giving up.
- imgur's `removed.png` placeholder is treated as a failure rather than saved as
  a grey "image removed" tile.
- The MIME type comes from the **bytes** (finfo / magic numbers), never from the
  URL extension or the declared `Content-Type`.

#### Rate limits and slow hosts

An old forum concentrates hundreds of images on a handful of hosts, so
downloading them as fast as possible is the reliable way to earn `HTTP 429` in
bulk. The fetcher therefore:

- keeps a **minimum gap between requests to the same host** (`--host-delay`,
  350 ms by default) and a **penalty that doubles on every 429** for that host —
  halved again on each success, so one bad patch does not slow the whole run
  forever;
- **retries** transient failures with exponential backoff plus jitter, honouring
  `Retry-After` when the server sends it;
- treats `--timeout` as an **idle** timeout (cURL low-speed) instead of a hard
  deadline, so `postimg.cc` handing over 100 kB in 20 s is no longer killed
  mid-transfer — and if it does die, the retry **resumes** with `Range:` from the
  bytes already received;
- **does not burn the imgur extension variants on a 429.** Those `.png`/`.jpeg`
  guesses exist for the "wrong extension" case; firing them at a host that is
  already refusing us would just quintuple the refused traffic.

#### Optimization on import (WebP)

Forum images from 2010 are camera JPEGs: 3000 px and 2 MB to be shown at 700 px.
Every downloaded image is re-encoded **before** it is written, which typically
removes 80-90 % of the disk it would otherwise take. This is the only cheap
moment to do it — afterwards, changing the image format means rewriting the XML
of thousands of posts.

- resized so the longest side fits `--max-dim` (1600 px by default), EXIF
  orientation applied first so camera photos do not land sideways;
- converted to **WebP** at `--quality` (82 by default), transparency preserved;
- without WebP support in GD, the source format is optimized instead (JPEG
  re-encoded, PNG at maximum compression, BMP promoted to PNG);
- **left exactly as downloaded** whenever re-encoding would make things worse:
  animated GIF/WebP, SVG, AVIF, an image bigger than 25 MP, bytes that will not
  decode, or a result that is not at least 5 % smaller.

The file name carries the real format (`mybb-<hash>.webp`), and attachments keep
their original name with the new extension (`holiday.jpg` → `holiday.webp`), so
a download never lies about what is inside. Non-image attachments (zip, pdf) are
copied byte for byte.

#### Console language

The output of these steps is what the admin panel's console shows, so it is
translated like the rest of the extension — `locale/en.yml` and
`locale/pt-BR.yml`, under `ramon-mybb-migrator.cli`. The language is picked, in
order, from `--locale=xx`, the **Console output language** field on the
Connection tab (`mybb-migrator.cli_locale`), and the forum's `default_locale`.

If a run ever prints raw keys (`ramon-mybb-migrator.cli.…`) instead of text, the
compiled catalogue under `storage/locale` is stale — delete that directory's
contents (`cache:clear` does not touch it) and the next run rebuilds it.

#### Optimizing what is already localized

`mybb:optimize-media` walks the files already in `mybb_migrated_images` and
re-encodes them with the same rules — for forums migrated before optimization
existed, or downloaded with `--no-optimize`. Per file, in this order, so a post
never points at a file that is gone:

1. the new file is written (the old one is still there);
2. the `fof_upload_files` row is repointed, base name included;
3. the posts are rewritten — a literal replace of the file *name* inside the XML,
   which covers the `<IMG src>` and the `[img]` token in one pass;
4. the map row is updated;
5. only then is the old file deleted (`--keep-old` skips this).

Files stored outside the document root (restricted tags) are re-encoded on their
own side and stay there. `--dry-run` reports the whole balance without writing
anything; `--kind=image|attachment` and `--limit=N` narrow the run.

Three sweeps, each repointing a different place — the map (`fof_upload_files` +
posts), files on disk with no map row, and **avatars** (`users.avatar_url`),
which are usually the biggest pile of leftover JPEGs in a migrated forum. Avatar
`@2x`/`@3x` variants change format together with their base file or not at all,
because the core derives their path from it.

| Option | Meaning |
| --- | --- |
| `--all` | Every image in the forum: map + orphan files + avatars. This is what the panel's "optimize ALL images" step runs. |
| `--include-orphans`, `--include-avatars`, `--skip-map` | Pick the sweeps one by one. |
| `--dry-run` | Report only — nothing written, repointed or deleted. |
| `--limit=N` | Max files this run. `0` = all. |
| `--kind=X` | `image`, `attachment` or `all` (default). |
| `--keep-old` | Leave the pre-optimization file on disk after repointing. |
| `--quality`, `--max-dim`, `--min-gain`, `--no-webp` | Same meaning as on `mybb:images`. `--min-gain=0` keeps the WebP whenever it is not bigger. |

#### Restricted tags: files are written outside the document root, not moved later

`public/assets/files` is served by the web server without PHP ever running, so
while a file sits there **no permission of any kind applies to it**. For a forum
imported with restricted tags that matters: the images of a private area would be
readable by anyone holding the URL.

`ramon/dfs` solves this by keeping tag-scoped uploads in `storage/dfs-private-uploads`
and serving them through a permission-checked route. This extension does **not**
reimplement any of that — it just makes sure the bytes never land on the wrong
side to begin with:

- before writing, the discussion is checked with Flarum's own
  `Discussion::whereVisibleTo(new Guest())` — the same call `ramon/dfs` makes, not
  a second reading of the tag rows;
- if a guest cannot see it, the file is written straight into the private store and
  registered in `dfs_private_uploads`;
- at the end of the step, every touched file is handed to `ramon/dfs` for
  reclassification, which is what settles the case of one image appearing in both
  an open and a restricted discussion (its rule is the least restrictive one).

Without `ramon/dfs` installed all of this switches off and files are written
publicly, which is the only possible destination in that case.

**Choosing where that private store actually lives** (`--private-dir=PATH`, or
the "Private uploads folder" field on the Images tab, only shown when
`ramon/dfs` is detected): `storage/dfs-private-uploads` is a hardcoded constant
in `ramon/dfs`'s own code, not a setting — it has to be exactly there for the
gated route to find the files. So instead of writing somewhere else, this
extension turns that path into a symlink pointing at the folder you chose —
handy when the forum's storage disk is small, or you'd rather keep these files
on a separate volume or backup schedule. `ramon/dfs` keeps reading from
`storage/dfs-private-uploads` exactly as before and never notices the
difference. On Windows, creating a *directory* symlink needs Developer Mode or
an elevated process; when that's not available, nothing is shelled out to work
around it — the run tells you the exact `mklink /J` command to run by hand in
an elevated prompt instead. Nothing here is destructive: a folder that already
exists at the canonical path **with files in it** is left untouched and the
run just says why linking was skipped, rather than moving production data
around on its own.

The URL frozen into the post is `/assets/files/…` either way — that is precisely
what `GatePrivateUploads` looks for when it rewrites a render to the gated route.
Only the location of the bytes differs.

`fof/upload` is optional: without it the files are still downloaded and the posts
do point at the local copies — they just won't appear in the media manager. With
it installed, each file is also registered in `fof_upload_files` and linked to
its post. The insert is schema-introspective, so it works across fof/upload
versions (which have moved columns around several times).

Attachments are **appended to the end of the post** — the `[attachment=N]` tokens
were dropped during content migration, and MyBB itself renders non-inlined
attachments at the bottom. The post is rewritten through unparse → text → parse,
the same path Flarum uses when a post is edited, so the resulting XML is always
valid.

All of this is also driven from the **Images & attachments** tab of the
extension's admin page. The tab opens with the URLs to localize and the uploads
folder already filled in by auto-detection, and adds a **"Localize this
discussion"** box: paste a discussion URL and only its images are fetched. Both
steps run detached in the background, reporting a **live progress bar** —
a real percentage when the total is cheap to know (a single discussion, the
attachment table), and an indeterminate bar with the running count otherwise.
Counting 273k posts up front just to draw a percentage would cost more than the
work itself, so the bar says "unknown" instead of inventing one.

### Phase 3 — Content clean-up / fidelity passes (run as needed)

These are **idempotent fix-up passes** over already-migrated content. They were
created to repair specific artifacts found in this forum's data (Tapatalk emoji,
mojibake, literal BBCode that didn't parse, quote/mention styling, signatures).
Run only the ones you need; safe to re-run.

> **Do not run them all blindly.** They are specific to your dataset and some are
> *opposites* of each other (e.g. `restore-quote-mentions` ↔ `revert-quote-mentions`,
> `fix-quotes` ↔ `compact-quotes`) — running everything would undo itself. Migrate
> Phases 1–2 first, look at the live forum, then apply only the passes you actually
> need. The most commonly needed ones are `fix-charset`, `fix-smilies`,
> `fix-emojis`, `normalize-bbcode`, `fix-user-mentions` and `fix-signatures`.

```bash
php flarum mybb:fix-charset        --force   # repair mojibake in posts/titles
php flarum mybb:fix-smilies        --force   # textual smilies (:rolleyes:) -> Unicode
                                             # (posts, discussion titles AND signatures)
php flarum mybb:fix-emojis         --force   # [emojiN] (Tapatalk) -> Unicode
php flarum mybb:fix-tapatalk-emoji --force   # re-fix mis-mapped Tapatalk emoji

php flarum mybb:normalize-bbcode   --force   # re-parse size/font/align/hr/php
php flarum mybb:fix-size-bbcode    --force   # literal [size=X] -> <SIZE>
php flarum mybb:fix-font-bbcode    --force   # strip literal [font=...]
php flarum mybb:strip-orphan-bbcode --force  # remove orphan literal BBCode markers
php flarum mybb:rebuild-formatting  --force  # re-derive markdown-broken posts from source:
                                             #  - inline BBCode split across blank lines
                                             #    (orphan [/b][/size], lost colors)
                                             #  - TAB / 4-space lines -> accidental code box
                                             #  - `#` / setext (--, ==) -> accidental heading
                                             #  - \r\r\n -> doubled spacing
                                             # Re-parses from source, so re-run the Phase-3
                                             # content passes you use AFTER it (see note below).
php flarum mybb:fix-spacing         --force  # restore faithful MyBB nl2br spacing on ALREADY
                                             # migrated posts. MyBB renders every newline as a
                                             # <br> and never collapses blank lines; litedown
                                             # merges consecutive blank lines into one paragraph
                                             # break, so migrated posts lost vertical spacing.
                                             # Re-derives affected posts from source with the
                                             # fixed Converter (blank lines -> invisible U+200B
                                             # markers -> <br>). Try --dry-run first; re-parses
                                             # from source, so re-run the Phase-3 content passes
                                             # you use AFTER it (see note below).
php flarum mybb:revert-md-strike-sub --force # undo ~~/~ markdown that were MyBB separators
php flarum mybb:revert-ispoiler     --force  # <ISPOILER> -> literal ||text||

php flarum mybb:fix-quotes          --force  # inject POSTMENTION into migrated quotes
php flarum mybb:restore-quote-mentions --force
php flarum mybb:revert-quote-mentions  --force
php flarum mybb:compact-quotes      --force  # compact quote style (POSTMENTION only)
php flarum mybb:fix-user-mentions   --force  # @username text -> clickable USERMENTION
php flarum mybb:fix-mention-slugs    --force # add slug attr to existing USERMENTIONs

php flarum mybb:fix-signatures      --force  # clean users.bio (signatures)
php flarum mybb:reimport-signatures  --force # re-import signatures BBCode -> s9e XML
php flarum mybb:fix-usernames        --force # remove invalid chars from usernames
php flarum mybb:apply-nicknames      --force # old_username -> nickname + kebab slug

php flarum mybb:fix-pm-parse         --force # re-parse old fof/byobu PM posts left as raw BBCode
php flarum mybb:recover-protected    --force # rebuild posts with literal PROTECTED_N
```

> **About `mybb:rebuild-formatting`.** Because it re-reads each affected post from
> the MyBB source and re-parses it, it overwrites `posts.content` and therefore
> drops any earlier Phase-3 edits on *those* posts (smilies, mentions, quote
> styling, strike/spoiler reverts). After running it, re-run the idempotent
> Phase-3 passes you use — typically `fix-smilies`, `fix-quotes` (or your chosen
> quote-style pass), `fix-user-mentions`, `fix-mention-slugs`, and any
> `revert-md-strike-sub` / `revert-ispoiler` — to restore them. The converter
> itself is now fixed, so a *fresh* `mybb:content` migration no longer produces
> these markdown artifacts in the first place.

### Helpers / diagnostics

```bash
php flarum mybb:test-credentials --force   # generate test login pairs (1 per hash algorithm)
php flarum mybb:test-bio-render             # render a users.bio and print resulting HTML
```

---

## 5. How passwords keep working

MyBB stores either the **classic** hash `md5(md5(salt) . md5(password))` or, with
the *DVZ Hash* plugin, a **bcrypt** hash (`$2y$...`, sometimes bcrypt over the
classic md5).

1. `mybb:users` copies each original hash/salt/algorithm into the companion table
   **`mybb_legacy_passwords`** (created by this extension's migration).
2. A custom Flarum **password checker** (`mybb-legacy`, see
   `src/Auth/MybbPasswordChecker.php`) intercepts logins:
   - if a legacy row exists, it verifies the password the *MyBB* way
     (`src/Support/MybbPassword.php`);
   - on success it **re-hashes to Flarum bcrypt**, saves, and **deletes** the
     legacy row — so each user is upgraded transparently on first login.

No password resets, no e-mails — users log in with their existing credentials.

---

## 5.1. Old MyBB links (301 redirects)

Because every id is preserved, an old MyBB link points straight at the
migrated content. The extension answers those URLs itself with a **301** to
the Flarum address, so external links, bookmarks and search engines keep
working after the switch (no lookup table, no SEO extension):

| Old MyBB URL | Goes to |
|---|---|
| `showthread.php?tid=12`, `thread-12.html`, `thread-12-page-3.html`, `printthread.php?tid=12`, `archive/index.php/thread-12.html` | `/d/12-title` |
| `showthread.php?pid=34`, `thread-12-post-34.html`, `post-34.html` | `/d/12-title/{post number}` |
| `showthread.php?tid=12&action=lastpost`, `thread-12-lastpost.html` | `/d/12-title/{last post}` |
| `forumdisplay.php?fid=5`, `forum-5.html`, `forum-5-page-2.html`, `archive/index.php/forum-5.html` | `/t/{tag slug}` |
| `member.php?action=profile&uid=7`, `user-7.html` | `/u/{username}` |

The target respects what the visitor can see: the title (slug) only goes in
the URL when they can see the discussion; a hidden one redirects to `/d/12`,
and a restricted tag or user falls through to the normal 404, so no name leaks
in the `Location` header. Anything else is untouched.

**nginx:** the `.html` forms already reach Flarum through the usual
`try_files ... /index.php?$query_string`. The `.php` forms only do if nginx
hands them to Flarum's `index.php` instead of looking for the file. Add this
before your `location ~ \.php$` block (or your old rewrites for MyBB, which
this replaces):

```nginx
location ~ ^/(showthread|forumdisplay|member|printthread|archive/index)\.php {
    rewrite ^ /index.php last;
}
```

## 6. Architecture

```text
src/
  Auth/MybbPasswordChecker.php     # legacy login + transparent bcrypt upgrade
  Support/MybbPassword.php         # MyBB classic + DVZ Hash verification
  Support/Charset.php              # mojibake / charset repair
  Support/TapatalkEmoji.php        # Tapatalk emoji -> Unicode map
  Support/ImageFetcher.php         # remote download: redirects, imgur fallbacks, size caps
  Support/ImageStore.php           # writes to the right side + registers in fof_upload_files
  Support/PrivateUploadBridge.php  # guest-visibility check before writing (ramon/dfs, optional)
  Support/UploadVisibilityBridge.php # end-of-step reclassification handoff to ramon/dfs
  Gui/MediaDetector.php            # ranks image hosts from the posts; finds & proves MyBB's uploads dir
  BBCode/Converter.php             # MyBB BBCode -> Flarum (s9e) conversion
  MybbDatabase.php                 # buffered/unbuffered PDO reader for the MyBB DB
  LegacyPassword.php               # Eloquent model for mybb_legacy_passwords
  Console/                         # all mybb:* commands (see migration order)
migrations/
  2026_05_29_100001_create_mybb_legacy_passwords_table.php
  2026_08_17_100001_create_mybb_migrated_images_table.php   # remote URL -> local file map
  2026_08_17_100002_add_progress_to_mybb_migration_steps.php # live progress for the panel's bar
  2026_11_20_100001_create_mybb_migrated_dialogs_table.php  # what mybb:messages created (safe re-runs)
extend.php                         # registers the password checker + all commands
```

Design notes:

- Reads MyBB with a **buffered** cursor for small sets and an **unbuffered**
  cursor (`MybbDatabase::cursor()`) for large tables to keep memory flat.
- Writes in **batches** (200–2000 rows) with `FOREIGN_KEY_CHECKS=0` around bulk
  inserts.
- `mybb:content` self-cleans the Flarum content tables before re-importing, so it
  can be re-run safely.
- The admin panel paints from a **cheap status call** (~10 ms) and loads the
  source/target counts afterwards: those are `COUNT(*)` over large InnoDB tables
  (~13 s on the reference forum) and used to hold the whole page hostage. They
  are cached for `mybb-migrator.counts_ttl` seconds (default 300) and recomputed
  on demand — automatically once a step finishes, or via the **Recount** button.

---

## 7. Caveats

- The fix-up passes in Phase 3 are **data-specific**: they target artifacts seen
  in this particular forum (Tapatalk, DVZ Hash, double-UTF-8 mojibake). Review
  each before running on a different dataset; always try `--dry-run` first where
  available, and back up the Flarum DB.
- **Avatar** files are not copied by this extension (`mybb:avatars` only points
  `users.avatar_url` at files you already placed in `public/assets/avatars`).
  Post **images and attachments** *are* handled — see the media section above —
  but only when you run those steps explicitly, with a budget.
- `mybb:wipe` is destructive (clears Flarum content). It keeps schema, core
  groups and settings, but use it only on a throw-away/staging install.

---

## 8. License

MIT.
