# Laravel

## SQL or Eloquent?

Look at the model first:

- **Observers and events** (`#[ObservedBy]`, `booted()`, `$dispatchesEvents`): SQL skips them. If they matter (search index, files, mail), use `external` with an Artisan command. If they would send mail for every row, SQL is the better way.
- **SoftDeletes**: "delete" means that `deleted_at` gets a time. Use `update` with `"set": {"deleted_at": "2026-01-31 12:00:00"}`, in the zone of `config/app.php` (UTC by default; `NOW()` is the clock of the database server), and add `deleted_at IS NULL` to `where`. Foreign key cascades do not run then.
- **Casts**: a column cast to `array`, `encrypted` or an enum holds a special format. `set` writes the raw value, so write what the cast would write. Do not change `encrypted` columns with SQL.
- **Global scopes** (tenants): SQL sees the rows of every tenant. Put the tenant in `where`.

`.env` can be overruled by a cached config. If the tool shows another database than you expect, look at `php artisan config:show database.connections.mysql` and leave out the password when you report it.

## Links without foreign keys

Sparerow finds foreign keys, columns such as `customer_id`, and morph pairs such as `commentable_type` with `commentable_id`. It cannot see ids inside JSON columns, custom morph map names or pivot columns with unusual names. Search the models for `belongsTo`, `morphTo` and `belongsToMany` when you decide about `related`.

## Seeders and imports

A second run of a seeder is a bulk change. Read what it does: `truncate()` commits at once and cannot be rolled back, `updateOrCreate()` overwrites edits, `create()` makes duplicates. Use `external` with the tables it writes in `watch`.

## Afterwards

```bash
php artisan cache:clear
php artisan scout:import "App\Models\Post"   # only with Scout
```

Restart queue workers if they keep models in memory. After `undo` do the same again.
