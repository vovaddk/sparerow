# The spec file

| Field | Needed | Meaning |
|---|---|---|
| `title` | yes | What the change is for. Shown to the person and used in the plan id. |
| `table` | yes | The table whose rows you choose, with its prefix. It needs a primary key. |
| `action` | yes | `delete`, `update` or `external` (another command makes the change). |
| `where` | this or `dedupe` | An SQL condition. Subqueries work. For every row write `1 = 1`. |
| `dedupe` | this or `where` | See below. Together with `where`, only matching rows are compared. |
| `set` | update | Column to new value: `{"status": "closed", "note": null}`. |
| `set_sql` | update | Column to SQL expression: `{"price": "price * 1.2"}`. The values are worked out once, at the snapshot, and exactly those are written. |
| `expect` | no | The number of rows you think will match. Another number stops the plan. |
| `related` | when asked | Link id to `delete` or `keep`. `"*": "delete"` covers rows that belong to their parent, such as post meta. It never covers links between equals, such as a parent page, or what people wrote, such as comments. Where a foreign key says `SET NULL`, the rows stay without a parent unless you choose `delete`. |
| `accept` | when asked | Finding id to the reason why it is fine. `STOP` findings cannot be accepted. |
| `watch` | external | More tables to copy and compare whole. The table itself and linked tables are always included. As a list, nothing in them should change: `["wp_options"]`. As an object, the condition names the rows that should: `{"wp_options": "option_value LIKE '%old.example%'"}`. |

## dedupe

```json
{ "by": ["title", "@language"], "keep": "lowest", "exact": true, "compare": ["body"] }
```

- `by`: columns that must be equal. `@language` stands for the row's language from WPML, Polylang or a locale column.
- `keep`: `lowest` or `highest` primary key in each group.
- `exact`: compare byte by byte. Without it the collation decides, and it can treat `é` and `e`, or `й` and `и`, as equal.
- `compare`: columns that should also be the same if the rows are real duplicates. By default, every column except keys, dates and slugs.

To keep something other than the lowest or highest key, such as the copy that has orders, find those ids yourself and use `where` with `id IN (…)`.

## Findings

| Id | Meaning |
|---|---|
| `dedupe-languages` | Groups mix languages. Add `@language`. |
| `dedupe-content` | Rows in a group differ in other columns. |
| `dedupe-collation` | Equal for the collation, different as text. Set `exact`. |
| `dedupe-empty` | Equal because both are empty. Exclude them in `where`. |
| `languages` | The rows are in more than one language. |
| `translations` | Translations of these rows stay behind. |
| `related:…`, `orphans:…` | Rows elsewhere point at rows that would be deleted. |
| `serialized:…`, `json:…` | The change would break stored PHP or JSON data. |
| `trigger:…` | A trigger runs, and its writes are not in the snapshot. |
| `engine:…` | The table has no transactions (MyISAM). |
| `clock` | The key contains a `TIMESTAMP`, so times in the condition are read as UTC. |
| `database:…` | A table in another database hangs on these rows with a foreign key. Its rows cannot be copied. |
| `unused:…` | An id in `related` that this plan does not have. Look for a typing mistake. |
| `whole-table`, `large-share`, `expect`, `empty`, `too-many` | The number of rows is suspicious. |

## Time

`where` and `set_sql` see the clock of the database server, as a plain client would. The one exception is a table whose key contains a `TIMESTAMP`: the finding `clock` says so. The plan prints that clock when the condition uses `NOW()` or the table has `TIMESTAMP` columns. An application can use another time zone: Laravel writes UTC unless `config/app.php` says otherwise. When hours matter, write the time out instead of `NOW()`.

## Exit codes

0 done, 1 error, 2 the plan has open questions, 3 stopped because something was not as expected. `--json` prints the raw plan or result.
