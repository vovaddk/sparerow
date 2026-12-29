# WordPress and WooCommerce

## SQL or WP-CLI?

Prefer `external` with WP-CLI for posts, terms, users, comments and orders. `wp post delete` also removes meta, comments and term links, updates counts, and lets WPML, Polylang, WooCommerce and SEO plugins clean their own tables. Direct SQL skips all of that.

1. Plan with `"action": "external"` and the same `where` or `dedupe`.
2. `snapshot ID`.
3. Take the ids from the plan, not from a new query:
   `php …/sparerow.php show ID --json` has them in `keys`.
4. Run the command, for example `wp post delete 21 22 23 --force`. Without `--force` posts go to the trash, which is a softer choice worth offering. It then shows as `changed` in `check`.
5. `check ID`.

Deleting a post sets `post_parent` of its children to its own parent, so attachments show as changed. That is expected. `wp post delete` on an attachment also deletes the files on disk, and `undo` cannot bring files back. Copy the files first.

Use `update` or `delete` directly for large sets of plain data: orphaned meta, expired transients, revisions, one column in one table.

## Search and replace

Never use SQL `REPLACE()` on `wp_options` or meta tables. Serialized strings carry their length, and a new length breaks the whole value. Use `external` with `wp search-replace OLD NEW --dry-run` first, then without `--dry-run`. Without WP-CLI your own script has to unserialize, replace and serialize again at every depth: widgets and page builders keep serialized strings and JSON inside serialized arrays, and `str_replace` on such an inner string leaves its old length. `check` compares every level and reports `BROKEN`; then `undo`, fix the script and start with a new plan. Put every table it reports into `watch`, with the condition that finds the old address in it, so that `check` can tell planned changes from others. Page builders store JSON with escaped slashes (`http:\/\/old.example`), so search for that form too. Leave `guid` alone when only the domain changes: feed readers use it as an id.

## What looks like a duplicate but is not

- Translations in WPML or Polylang. Titles like "WooCommerce" are the same in every language.
- Revisions, autosaves and `inherit` attachments. Always limit `post_type` and `post_status`.
- WooCommerce variations (`product_variation`) that share a title with their product.
- Comments on the copies are not copies. Readers wrote them once, so move them to the post that stays before you delete (`update` on `wp_comments`, then `wp comment recount ID` for the posts that got them).
- Synced patterns, menu items and templates (`wp_block`, `nav_menu_item`, `wp_template`).

## WooCommerce orders

Find out where orders live: `wp option get woocommerce_custom_orders_table_enabled`. With `yes` they are in `wc_orders`, otherwise in `posts` as `shop_order`. With compatibility mode on they are in both, so use WP-CLI and watch both. Orders are accounting records: check with the person before you delete rather than change the status.

## Afterwards

```bash
wp cache flush
wp transient delete --all
wp term recount category post_tag
wp rewrite flush
```

Also clear the page cache of the caching plugin or the host. For WooCommerce product changes run `wp wc tool run regenerate_product_lookup_tables --user=1`.
After `undo` run the same commands again.
