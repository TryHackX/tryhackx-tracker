# What breaks when it is changed without knowing

The code carries no comments. These are the places where a reasonable change would open a hole or damage data, one sentence each.

## Who gets in

- `api.php` works out the endpoint before it opens a session: the calls under `v1/` come from other servers and must never start one.
- `adminCredentialsValid()` grants nothing. With a second factor the panel's session may exist only after both halves.
- `twofaPendingActive()` leads to a new session id once more: the id that carried the password must not be the one that is signed in.
- `adminPanelSessionDrop()` ends only the panel's part of a session that a member opened it from; destroying the whole session would sign them out of the site too.
- The failures of a sign-in are read and written under one lock (`rateLimitWrite()`, `adminReauth()`). Reading first and writing later loses a failure, and the lockout never comes.
- `authBridgeHandleRoute()` lets a partner sign a member in. It must never open the panel, whatever group the member has.
- `api/user_reset_request.php` answers first and looks for the account afterwards. The other way round the time of the answer tells which addresses have accounts.
- `api/check_block.php` never says that a report exists. "Not blocked" is the answer until somebody has decided.
- `cspHostOk()` ends its pattern with `\z`. A `$` lets a line break through, and with it a header of somebody's own.
- `getClientIp()` and `requestIsHttps()` believe a header only from an address in *Trusted proxies*. Reading it from anybody lets everybody choose their address.
- `verifyUnsubscribeToken()` refuses when the HMAC key is empty: a signature under an empty key is one that anybody can make.

## Locks and orders

- An endpoint that only reads calls `session_write_close()` before its queries. A slow query under the session's lock stops every other request of the same browser.
- `apiRateLimit()`: in its `UPDATE` the count comes before the start of the window. MariaDB works through `SET` from left to right, and the count reads the old start.
- `antispamCheck()` books a write in advance. Whoever refuses the words afterwards has to call `antispamRelease()`, or the next try waits for nothing.
- After a deadlock MariaDB has undone the whole transaction. Whoever catches it must not go on in the same transaction: half of the work would stay.
- `imagesStore()` draws the smaller copies before it locks anything: that takes seconds, and another upload would wait for them.
- The list of the tracker is written beside the old one and put in its place in one move. Its lock is a file of its own, because a lock on a file that is replaced locks nothing.
- `indexSearchOutside()` runs once at a time in the whole site: a full-text index puts every match into memory before `LIMIT` sees the first one.

## The database

- `WL_SERVED_SQL` is the only place that says which torrents the tracker serves. A query of one's own beside it serves what a moderator has turned down.
- Every step that changes data runs in one transaction with the schema's number (`trackerSchemaDataMigrations()`), so it has to bear being run again after a failure.
- `schemaDeferHeavy()` takes the steps that rebuild `index_hashes` and `index_files`. Outside of it a visitor's request would wait for them for minutes.
- `SCHEMA_LEFT_COLUMNS`: a column that the code has stopped using is dropped by the upgrade after that one, never in the same release, because `tools/upgrade.sh --rollback` puts the older code back on the newer database.
- `contentCreditsLikeFor()` looks for a person in stored JSON with `LIKE`. Changing how `contentCreditsEncode()` writes it hides their own texts from them.
- `indexRowsCount()` counts. Whatever decides about deleting asks it, and never the numbers kept for showing.

## Texts of people

- The renderer (`includes/richtext.php`) escapes everything first and marks its finished pieces with the bytes 0 to 6. A text must lose those bytes before it comes in, or somebody writes a piece of finished HTML of their own.
- `htmlsafe.php` builds a new document out of what it allows. Taking away what is forbidden is not the same.
- Every script of a public page has its line in `includes/pagescripts.php`, and every prefix of its texts in `LANG_JS_PUBLIC`. Without the second the page shows the names of the texts.
- A pattern marked TWIN has its other half in PHP or in JavaScript, and both change together.

## The machine

- `api/admin/backup_action.php` calls the name of the database `$dbName`. The file runs in the router's own scope, where `$db` is the connection: writing over it leaves the restore out of the log.
- `TRACKER_VERSION` stays a line of its own in `includes/functions.php`, written out: the `tools/upgrade.sh` of the release before reads it there with `sed`.
- `siteLoad()` reads the files of `config/` inside a function: a plain variable set in one of them is seen by nobody else. Constants and functions are.
- `rootHelperRun()` reads the last line that is JSON. Whatever a helper prints after it is taken for its answer.
- `ipListMerge()` takes out the addresses that a wider entry covers. nftables refuses a set in which two ranges meet, and with it every load of the rules.
- `hsts_max_age` may be 0. That is how a browser is told to forget, while the switch only stops sending the header.
- `config/` holds the password of the database. No web server may serve it, and no archive of the site for somebody else may hold it.
- A Font Awesome Pro package belongs to whoever bought it. It never goes into the repository, a fork or a release.
