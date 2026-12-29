# Sparerow

[![Tests](https://github.com/vovaddk/sparerow/actions/workflows/ci.yml/badge.svg)](https://github.com/vovaddk/sparerow/actions/workflows/ci.yml)

A Claude Code plugin for bulk database changes that can be taken back. It is a skill, a small PHP tool and a hook, for WordPress, Laravel and any MySQL or MariaDB database.

"Remove the duplicate posts" sounds simple. In a blog with two languages, "WordPress" and "Docker" are the titles of both the English and the Ukrainian article. A clean-up by title deletes translations, the count looks right, and nobody notices for days. Sparerow is built for that moment: it looks for what the change would break, keeps a copy of the rows, and can put them back without losing newer work.

## What it looks like

Claude is asked to remove posts that were imported twice, and plans it by title only. This is part of the real output, for an invented blog that `evals/build.php` makes:

```text
Action:   delete 36 of 147 rows in wp_posts
Groups:   32 groups of duplicates, the lowest key of each stays
  language: uk 18, en 18
Related rows
  wp_postmeta.post_id: 37 rows, NOT DECIDED (WordPress)
  wp_comments.comment_post_ID: 7 rows, NOT DECIDED (WordPress)
ANSWER NEEDED [dedupe-languages] 12 of 32 groups hold rows in different languages (WPML).
  Those are translations, not duplicates. Add "@language" to "by".
This plan cannot run yet. Change the spec and plan again.
```

With the text and the language compared too, the same plan finds 21 rows, and all of them are real duplicates.

## Install

You need Claude Code, and PHP 8.1 or newer on your `PATH` with the extensions `pdo_mysql`, `zlib` and `tokenizer`. The last two are part of almost every PHP. There is nothing else to install.

```bash
claude plugin marketplace add vovaddk/sparerow
claude plugin install sparerow@sparerow
```

Then ask for the change in your own words, for example "delete the test customers and everything that belongs to them". To call the skill by name, use `/sparerow:bulk-change`.

## How a change runs

| Step | What happens |
|---|---|
| `plan` | Reads only. Lists the rows, the rows that point at them, and the findings that need an answer. |
| `snapshot` | Copies every row that will change. Then makes the change and its undo inside a transaction and rolls it back, to prove that both work here. |
| `apply` | Locks the rows, compares them with the copy, and makes the change in one transaction. Before `COMMIT` it proves that the other rows in the changed tables are the same as before. |
| `check` | Compares the database with the plan. After an outside command, the first `check` settles what the command did. |
| `undo` | Puts the rows back. If somebody has changed one of them since, it stops and lists it. If something cannot be put back, it says which rows and can be run again later. |

When the application should make the change itself (`wp search-replace`, `wp post delete`, an Artisan command), the action is `external`. Sparerow copies the tables before the command, and compares them after it.

It finds the connection in `wp-config.php` or `.env`. You can use the tool without Claude too:

```bash
php skills/bulk-change/scripts/sparerow.php --help
```

## What it looks for

- translations in WPML, Polylang or a locale column
- "duplicates" with different content, or equal only because the collation ignores accents
- rows that would lose their parent: foreign keys, WordPress tables, Laravel naming and polymorphic relations
- PHP serialized values and JSON that a text replacement would break
- triggers, tables without transactions, foreign keys from other databases, and counts that do not match what you expected

## The hook

The skill helps when Claude uses it. The hook is for when it does not. It reads commands before they run and asks you first when one can change many rows: `DELETE` without an id, `TRUNCATE`, `wp db reset`, `wp search-replace` without `--dry-run`, `artisan migrate:fresh` and similar. For `apply` and `undo` it shows what the plan will do.

`SPAREROW_GUARD=deny` refuses instead of asking. `SPAREROW_GUARD=off` turns the hook off.

## Does it help?

I compared Claude with and without the skill on three tasks: remove duplicate posts from a bilingual blog, move a site to a new domain, and delete test customers with everything that belongs to them. Two models, one run each, 12 runs in total. `evals/grade.php` compares each result with an untouched copy.

| Model and task | Without the skill | With the skill |
|---|---|---|
| Opus 5.6, all three tasks | passed | passed |
| Haiku, test customers | passed | passed |
| Haiku, duplicate posts | passed, but 7 of 15 reader comments were deleted with the copies | the same |
| Haiku, new domain | passed | **failed**: a value inside a serialized value could not be read any more, and `check` did not notice |

So on these tasks the skill did not make the results better, and once they were worse. It also cost 3 to 13% more tokens and 3 to 70% more time. One thing helped the runs without the skill: my own settings tell Claude to make a backup before large changes, and those runs probably read them.

I changed two things because of this. `check` now looks inside nested values and reports the ones that are broken, and comments need a decision of their own. Then I ran the two weak Haiku tasks again with the skill. Both passed, with all 15 comments kept. That is one run each, so it is a good sign and not a proof.

All these runs used earlier versions. Another Claude agent then reviewed the code in several rounds and found more ways to lose data. The ones it found are fixed and have tests. I have not repeated the comparison since.

What the skill adds every time is the part after the change: a list of what would happen, a proof that other rows are the same, and an undo. In four runs I took the change back, and every table was identical to the untouched copy. In a fifth, where people had worked on the data since, their work stayed and the deleted rows came back. In that task Claude without the skill also managed to restore the rows from a copy that it had made by itself.

## Limits

- **The hook reads text.** A script that builds its SQL while it runs will pass, and so will one that is downloaded straight into a shell. If `php` is not on the `PATH`, the hook does not run at all, and Claude Code does not stop the command. Treat it as a reminder, not as access control. For real protection, give Claude a database user that cannot write.
- **It is not a backup.** Copies cover the rows of one plan. Keep your normal dumps, above all before schema changes.
- **The copies hold real data.** They are in `~/.sparerow`, outside the site folder, until you run `forget`.
- **Size.** One plan changes up to 20,000 rows by default.
- **Migrations.** When the columns of a table change, `undo` for older plans on it stops working. It says so and changes nothing.
- **JSON on MySQL.** A date or a decimal that an SQL function put into JSON comes back as text or as a plain number. In a normal change the rehearsal refuses decimals. Dates are not noticed.
- **Outside commands.** After `external`, Sparerow knows what changed but not who changed it. Edits made on the site at the same time look the same as the work of the command, so `undo` asks what to do with rows outside the plan.
- **New rows.** `undo --remove-added` deletes the rows that an outside command added, and nothing else. A new row that another row points at stays, and `undo` names both. It can also stop when an old row needs a unique value that a new row holds and points at that row at the same time. Then nothing changes, and one of the values has to be freed by hand.
- **Files.** `wp post delete` on an image also deletes the file. `undo` brings back rows, not files.
- **Triggers.** What a trigger writes to other tables is not in the copy. The plan warns about it, and `undo` fires triggers too.
- **Databases.** MySQL and MariaDB with InnoDB. No PostgreSQL or SQLite.

## Tests

The tests run the real command against a real server, and create and drop their own databases:

```bash
TEST_DB_HOST=127.0.0.1 TEST_DB_PORT=3306 TEST_DB_USER=root TEST_DB_PASSWORD=secret php tests/run.php
```

Without a server they fail. They are never skipped.

They pass on Windows with PHP 8.5 and MySQL 8.4, and on every push on Linux with PHP 8.1 and 8.5, MySQL 8.0 and 8.4, and MariaDB 10.6 and 11.4. Not tested: macOS, a live WordPress with WP-CLI, and a live Laravel application. The test databases have the same tables, but no application on top.

## License

MIT
