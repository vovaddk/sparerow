---
name: bulk-change
description: Makes bulk changes to MySQL or MariaDB data so that they can be taken back - removing duplicates, deleting or updating many rows, search and replace, bulk status changes, cleanups, imports, re-seeds. Plans the change, finds what it would break (translations that share a title, orphans, cascades, serialized data), copies the rows, proves the result and can undo it. Use this skill before any command or script that changes more than a few database rows, in WordPress, WooCommerce, Laravel or plain SQL, even when the request sounds simple ("remove the duplicate posts", "set all old orders to closed", "clean up the test users", "replace the old domain") and even when a database dump already exists.
argument-hint: "[what to change]"
allowed-tools: Read Grep Glob
---

# Bulk change

A bulk change usually goes wrong quietly. The query runs, the count looks right, and days later somebody finds that 562 "duplicates" were translations. So the work here is mostly before the change: find out what the rows are, show it to the person, and keep a way back.

The tool is `sparerow.php`. It needs PHP 8.1 or newer with `pdo_mysql`, `zlib` and `tokenizer`, and nothing else:

```bash
php "${CLAUDE_SKILL_DIR}/scripts/sparerow.php" --help
```

If PHP says that `pdo_mysql` is missing, try `php -d extension=pdo_mysql "…/sparerow.php"`. The tool finds the connection in `wp-config.php` or `.env` in the current folder. Otherwise pass `--wp=PATH`, `--env=PATH`, or `--database=` with `--host=`, `--port=`, `--user=`, `--prefix=` (the table prefix, if there is one) and the `SPAREROW_PASSWORD` variable. If it refuses a `wp-config.php` that sets the database inside a condition, find out which database the site really uses, for example with `wp db query "SELECT DATABASE()"`. Do not print passwords.

## 1. Look at the data before you write a condition

Read some of the rows the request is about, and count them. Ask what makes them the rows the person means. Words like "duplicate", "old", "test" and "unused" are guesses until you have seen the rows. Look for:

- **Languages.** Translations often share a title, a slug or a SKU. Check for WPML (`icl_translations`), Polylang (the `language` taxonomy) or a `locale` column.
- **Which copy is in use.** The older of two duplicates may be the one that menus, links and orders point at, or it may be the empty one.
- **What the application does on delete.** WordPress functions, Laravel observers and soft deletes do work that SQL skips.

## 2. Write the spec and plan

Put the request in a JSON file outside the project's tracked files, then run `plan FILE`. Planning only reads.

```json
{
  "title": "Remove posts imported twice",
  "table": "wp_posts",
  "action": "delete",
  "where": "post_type = 'post'",
  "dedupe": { "by": ["post_title", "post_type", "@language"], "keep": "lowest" },
  "expect": 40
}
```

- `action` is `delete`, `update` (with `set` for values or `set_sql` for expressions), or `external`.
- Use `dedupe` for duplicates instead of your own `GROUP BY`. It checks what a `GROUP BY` hides: mixed languages, different content, letters the collation treats as equal, empty values.
- Set `expect` when the person named a number, or when you counted the rows another way. A different count is the cheapest warning there is.

Choose `external` when the application should make the change itself: `wp post delete`, `wp search-replace`, an Artisan command, an importer. Sparerow then copies whole tables before the command and compares them after it. For WordPress posts this is usually the better choice, because plugins clean up after themselves through hooks.

All fields: [references/spec.md](references/spec.md). Read [references/wordpress.md](references/wordpress.md) or [references/laravel.md](references/laravel.md) first when the project is one of those.

## 3. Answer the findings honestly

| Label | What to do |
|---|---|
| `STOP` | The plan cannot run. Fix the cause. |
| `ANSWER NEEDED` | Find out whether it is a real problem. If it is, change the spec. If not, add the id to `accept` with the reason. |
| `DECISION NEEDED` | Related rows would lose their parent. Choose `delete` or `keep` in `related`. |
| `NOTE` | Pass it on to the person. |

A reason in `accept` is a claim that you checked, and the person sees it before the change. If you do not know the answer, ask the person instead of writing a reason that sounds right. "The user asked for it" is not a reason, because the user has not seen the finding.

## 4. Show the plan and wait

Tell the person, in their language and in a few lines: which database and environment, how many rows, what they are (with examples), what else goes with them, and every accepted finding. Then ask whether to go on. The request that started the work does not count as this answer, because the person did not know these numbers yet.

If the person has already said to go on without asking, go on when every finding is settled by something you checked in the data. Put the same summary in your report. If a finding is still open, or nobody has said that you may go on, stop here and report the plan with its id. The change can wait. A wrong one costs more.

## 5. Snapshot, apply, check

```bash
php …/sparerow.php snapshot ID   # copies the rows, rehearses the change and the undo, rolls both back
php …/sparerow.php apply ID      # one transaction, proven before COMMIT
php …/sparerow.php check ID
```

For `external`, run `snapshot`, then your command, then `check`. If `check` reports rows outside the plan, tell the person at once and offer `undo`. Either your command changed them, or somebody worked on the site meanwhile, and only a look at the rows tells which. If it reports `BROKEN` values, run `undo` and repair your command: the site can no longer read them. The first `check` settles what your command did, so run it right after the command. Later differences count as other people's work. Only when you ran the command again, use `check ID --recheck`. It lists the rows that count as the work of your command from then on, the first 20 of them unless you add `--json`. Read the whole list: a person's edit in it would be lost with `undo`.

The rehearsal makes the change and its undo for real and then rolls back, so it locks the rows while it runs: well under a second for hundreds of rows, several seconds near the limit. On a busy production site, say so and pick a quiet time.

When `snapshot` or `apply` exits with `STOPPED`, the data is as it was before that command. The message says so when it is different: after a broken connection, or in a table without transactions. Read it and plan again. Do not get around it with raw SQL: the stop means that the database is not what the plan described.

## 6. Finish

- Look at the result the way a user would: open a page, run the project's tests, count again.
- Clear what the database change left stale. The references list the commands.
- Tell the person the plan id, the undo command, and that the copy in `~/.sparerow` holds real data. Run `forget ID` when they say the result is good, not before.

`undo ID` puts the rows back, also weeks later, as long as the columns of the table are the same. It stops when somebody has changed a row since, and lists those rows. After an `external` change it also stops when rows outside the plan differ, because they may be somebody else's work: `--outside=leave` keeps them as they are, `--outside=restore` puts the old values back. Rows that changed after the `check` stay in both cases, and `undo` names them. It stops as well when rows changed after the `check`: if your command did that, use `check ID --recheck` first. Ask the person before you use `--outside=restore`, `--conflicts=overwrite` or `--remove-added`, because all three can destroy newer work.

An undo that exits with 3 is not finished. It names the rows that are not back. Remove the cause and run `undo` again: rows that are already back are left alone.

## When this does not fit

- **More rows than the limit** (20,000 per plan, 300,000 watched): split the work with `where`, or take a full dump and say that there is no row-by-row undo.
- **Schema changes** (`ALTER`, `DROP`, migrations): take a dump. Sparerow copies rows, not tables.
- **A migration is coming** for a table you just changed: after it, `undo` refuses, because the copy has other columns. Say so before the migration runs.
- **One or two rows by id**: just change them.
- **PostgreSQL or SQLite**: the tool does not support them. Keep the same order by hand: look, count, copy the rows to a table, change in a transaction, compare, then commit.
