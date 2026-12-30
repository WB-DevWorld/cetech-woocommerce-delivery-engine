# Backup and recovery

How to go back after a bad update, and how to rebuild after losing a site or a computer.

**Two facts decide everything here (VERIFIED):** migrations only go forward, and an older plugin cannot read some newer records. So the safe way back is the plugin folder **and** the database, from the same moment.

## What to back up

| What | Why | How |
| --- | --- | --- |
| Whole database | Orders, shipments and settings refer to each other | `wp db export` |
| Plugin folder | It must match the database version | archive of `wp-content/plugins/cetech-woocommerce-delivery-engine` |
| `uploads/cetech-delivery-engine/` | Location pack files | archive. They can also be downloaded again |
| `wp-config.php` | Its keys and database login. With other keys, everybody is signed out and the public references of delivery groups change | copy, kept private: it holds passwords |
| Settings alone | A readable copy, or a copy for another site | `wp cetech-de config export --file=...` This is **not** a backup: it holds no orders or shipments. Files made before `dev.26` lack the price rules of the Delivery Charges |

The file that a [clean start](CLEAN_START.md) makes is not a backup of the shop: it holds only what that run removed.

Take one before every install, and daily on a live shop. Keep a copy away from the server.

A database backup holds customers' names and addresses. Never put it in a folder that the web server can show.

```bash
# In the WordPress folder. BACKUP is a new, private folder outside it.
umask 077; mkdir -p "$BACKUP"
wp db export "$BACKUP/db.sql"
tar -C wp-content/plugins -czf "$BACKUP/plugin.tar.gz" cetech-woocommerce-delivery-engine
tar -C wp-content/uploads -czf "$BACKUP/packs.tar.gz" cetech-delivery-engine   # only if the folder exists
cp wp-config.php "$BACKUP/"
( cd "$BACKUP" && sha256sum * > SHA256SUMS )
```

## Go back after a bad update

1. Decide: did the update change the database number? If not, [the plugin folder alone](#if-only-the-code-must-go-back) may be enough, and no order is lost. If it did: is the fault worse than losing the orders placed since the backup? If not, switch the feature off or pause checkout, and fix forward.
2. Pause checkout or put the shop in maintenance.
3. Save the present state too, in another folder. You will need it to enter newer orders again. Note the highest order number.
4. Check that the backup files are undamaged (first command below).
5. Restore the plugin folder **and** the whole database from the same backup, with the commands below.
6. Raise the next order number, so that new orders do not take the numbers of the orders that are gone.
7. Clear all caches.
8. End again what was ended after the backup: [the list](#after-any-restore-what-was-ended-must-stay-ended).
9. Check `wp cetech-de status` (M2 does not have this command: use `wp option get cetech_de_db_version`), open an old order and its shipment, and place a test order.
10. Enter orders and payments since the backup by hand, from the saved state and the payment provider.
11. Write down what happened.

```bash
# In the WordPress folder, as the user that owns the site's files:
( cd "$BACKUP" && sha256sum -c SHA256SUMS )
rm -rf wp-content/plugins/cetech-woocommerce-delivery-engine
tar -C wp-content/plugins -xzf "$BACKUP/plugin.tar.gz"
tar -C wp-content/uploads -xzf "$BACKUP/packs.tar.gz"
wp db clean --yes                            # removes every table of this shop
wp db import "$BACKUP/db.sql" > "$BACKUP/import.log" 2>&1   # never on the screen, see below
grep -m1 -oE '^(Error:|ERROR( [0-9]{4} \([0-9A-Z]{5}\))?( at line [0-9]+)?)' "$BACKUP/import.log" || echo "no error line"
rm "$BACKUP/import.log"
wp db query "ALTER TABLE wp_posts AUTO_INCREMENT = 5000"   # your prefix, and a number above the last order
wp cache flush
```

**Do not leave out `wp db clean`.** An import puts back the tables that are in the backup and leaves every other table as it was. Going back from the M3 line to M2 left 19 newer tables behind. After the next upgrade the plugin used their old rows: 12 new orders got the numbers of lost orders, and no delivery event was recorded for them. `wp db clean` removes only tables with this shop's prefix. `wp db reset` removes everything in the database, also what belongs to another site.

**`wp db import` says "Success" even when the SQL breaks halfway** (WP-CLI, seen on 25 December 2026). Look for a line that starts with `ERROR`, as the commands above do, and compare the tables as described below.

**When an import breaks, the database client prints the rows it was working on: customers' names, addresses and phone numbers.** So its output goes into the private backup folder, only the error's number and line are shown, and the file is deleted. Don't open it on a shared screen, paste it into a chat, or let a build log or an AI session read it. Tried on 28 December 2026 with 500 invented people and MariaDB's client 10.11: a double row, a syntax error and a cut-off file each printed hundreds of them ([lesson 99](../../LESSONS_LEARNED.md#99-the-error-message-was-the-leak)).

If the database itself is gone, make an empty one first (`wp db create`, or the host's panel) and leave out `wp db clean`.

To prove that everything is back, run [`scripts/table-checksums.sh`](../../scripts/table-checksums.sh) just before the backup and just after the import, while orders are paused, and compare the two results with `diff`. If the script reports an error, there is no result to compare. Do it before step 6 and before anybody opens the shop.

**Never** restore single tables, edit `cetech_de_db_version`, or put an older plugin on a newer database as a lasting fix.

### After any restore: what was ended must stay ended

A backup is a picture of its moment. It brings back everything that somebody ended, erased or stopped since then. Compare with the saved present state (step 3), and do this **before the shop opens again**:

| Ended after the backup | What the restore does | Do |
| --- | --- | --- |
| A customer was erased | Their details are back | Erase them again under Tools > Erase Personal Data. Keep the list of erase requests outside the database |
| A rider's link was stopped, or a rider left | The old link opens again until its own end time | Press **Stop this link**, and untick **Delivers for the shop** if they left |
| Checkout was paused | It is open again | Pause it again if the reason still holds |
| A switch was turned off, or a price or rule was changed | The old one counts again | Set it again |
| A WooCommerce API key or a user was removed | It works again | Remove it again |

If the database itself was lost, there is no present state to compare with. Then only notes kept elsewhere can tell. **Read from the code on 25 December 2026, not tried in a drill.** We took the idea from the DonLoft and Matlao teams.

### If only the code must go back

**First compare the two database numbers** (`wp option get cetech_de_db_version`, and `TARGET` in `src/Core/Versioning/SchemaVersion.php` of the version you go back to). If they are the same, putting back only the plugin folder loses no orders. Pause checkout, take a backup, change the folder, clear the caches, then open an old order and place a test order. This was tried on a test shop on 28 December 2026, between two versions with the same number: data and settings stayed as they were. Try it on a copy first for other versions, because a new setting can also be something an older version does not know.

If the numbers differ, restore folder and database together, as above.

Code alone across different numbers was tried from version 14 to dev.2: its screens opened and it took an order, but its shipment list failed as soon as a shipment held a newer status. Set such shipments to an old status first (`wp cetech-de shipment set-status`).

### On the training site

Run the [Training operations](../../scripts/training-ops/README.md) workflow with `rollback`, the backup's name, and `restore_db=true`. It removes the site's tables before it loads the backup, saves and restores the location files, and puts everything back if the backup cannot be loaded. This was tried on a throwaway shop on 25 December 2026, not yet on the training site itself.

## After an upgrade from M2

Every switch that is new since M2 stays off. The upgrade does not start recording store pickups, pickup hours or shipment status emails: switch them on in Settings if the shop wants them. M2 needs a delivery method in WooCommerce's zone for places not covered by your other zones, or it refuses pickup orders.

## What has been tried

| Exercise | Result | Status |
| --- | --- | --- |
| Upgrade dev.2 to dev.4, dev.5, dev.6, dev.6 to dev.7, and dev.7 to dev.8, on a throwaway shop | Every row kept | **VERIFIED**, [record](../m3-m8/RUN-STATE.md) |
| Restore folder and database to dev.2 | Everything back, a new checkout worked | **VERIFIED** |
| **25 December 2026, on the staging server, with a copy of a staging shop's database**: import into a separate database and compare. Details [below](#a-restore-beside-the-running-shop) | Every table came back. A few differed, most of them because the shop was in use | **VERIFIED**, database only |
| The same with a copy of the live shop | | **Not done.** Do it before going live |
| **25 December 2026, tried on a throwaway shop**, not on staging or live: upgrade, restore and way back with about 300 orders. Details below | Everything back, nothing lost | **VERIFIED** |
| **27 December 2026, tried on a throwaway shop**: upgrade from `1.0.0-rc.5` straight to dev.54 (database version 4 to 16), with two orders, one of them with a paid delivery and its shipment | Under 1 second. Every row of the old tables was still there, fees unchanged. New orders in both areas went through. Way back by restoring the database and the old plugin folder: rc.5 took a new order | **VERIFIED** |
| Staging restored over itself, files and database | | **Not done** |
| Restore of a live shop from its host's backup | | **UNKNOWN** |

### The drill of 25 December 2026

WordPress 7.2, WooCommerce 11.4.1, MariaDB 10.11, PHP 8.3, order tables (HPOS), the real Ghana location pack (15,634 places), and test orders that were placed over the web through both checkouts. The database file was 10 MB.

| Step | Time | Result |
| --- | --- | --- |
| Back up database, plugin folder and location files | under 1 second | |
| Upgrade M2.8 to M3 dev.11 (database version 6 to 14) | under 1 second, on the first page request | 275 orders and 193 shipments unchanged, 19 new tables. Opening more pages changed nothing. Twelve first requests at once: the upgrade ran once |
| Upgrade M3 dev.7 to dev.11 (no database change) | under 1 second | 290 orders and 252 shipments unchanged |
| Delete the database, plugin folder and location files, then restore | 2 seconds | All 99 tables and all plugin files identical |
| Way back from dev.11 to M2.8, files and database | 2 to 4 seconds | All 80 tables and all plugin files identical |
| New orders after every step | | Accepted, with an address on the cart line. See below |

These are machine times on a fast computer. A real restore also takes the time to decide, to find the backup, to copy it, and to enter newer orders by hand.

In dev.11 a delivery order was refused until the address was also saved on the item in the cart. That is the same before and after an upgrade.

Not proven in this drill: a real shop's size and data, other plugins, an object cache such as Redis, a page cache, MySQL, a backup made while customers order, and the host's own backup.

### A restore beside the running shop

This shows whether a backup can really be read, how long that takes, and whether the plugin works on it, without touching the shop. Do it with a copy of the live shop before going live, and again from time to time.

1. Make an empty database on the same server, with its own user. The shop's own user must not be needed.
2. Make a private folder outside every web folder (`umask 077`), with a copy of WordPress and the plugins, and a `wp-config.php` that names the new database. Turn off email, scheduled jobs and outgoing connections there **before** the first command. Otherwise the copy can write to real customers or call the payment provider. Don't give it a web address. If the shop uses Redis, leave the object cache out, or the copy and the shop share one.
3. Import the backup with its output in a private file, and show only the error's number, as in the [commands above](#go-back-after-a-bad-update). The output of a broken import holds customers' details.
4. Run `wp cetech-de status`, and read some open orders and their shipments. Place no orders.
5. Compare with [`scripts/table-checksums.sh`](../../scripts/table-checksums.sh). A shop in use keeps changing, so some tables will differ. Look at each one that does: sessions, scheduled jobs and logs are normal, orders and shipments need an explanation.
6. Delete the database, its user, the folder and the backup copy. They hold customers' names and addresses.

Tried on 25 December 2026 on the staging server, with the database of a shop with many plugins:

| Step | Time |
| --- | --- |
| Import the database | 80 seconds |
| WordPress starts for the first time | 62 seconds |
| Checksums of all tables | 9 seconds |
| Read the open orders | 3 seconds |

No table was missing. Of the few that differed, most were explained by the shop being in use; the rest were not examined, so this is no proof that every row was equal. Files were not restored, and it was staging's data, not the live shop's. The steps above were written down afterwards, so not every one was tried in exactly this form.

No target exists for how much data may be lost or how long a restore may take. **RECOMMENDED:** the owner decides both before going live. A daily backup means up to a day of orders entered by hand.

## If something bigger is lost

| Lost | Get it back from |
| --- | --- |
| Server or site | Host backup, then the steps above. The plugin ZIP: a GitHub release, or build the same commit again |
| A package | Releases hold rc.4, rc.12, m2.4 and m2.5. Other packages **expire after 30 or 90 days**. A rebuilt ZIP has the same content but may have another checksum |
| The GitHub repository | Any clone holds the full history. Issues and pull request texts exist on GitHub only |
| A developer's computer | Everything that was pushed. Local notes, stashes and private archives are gone unless they were copied |
| The owner's private archive | Its second copy. Keep at least two on different devices |
| Location data | Download again. Staff spellings and own areas are in the database backup |

[REPOSITORY-AND-WORKTREE-GUIDE.md](../REPOSITORY-AND-WORKTREE-GUIDE.md#recovering-work) explains bundles and stashes, and the [September recovery report](../recovery/POST-RC9-LOCAL-RECOVERY-REPORT.md) shows a real case.
