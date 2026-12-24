# Backup and recovery

How to go back after a bad update, and how to rebuild after losing a site or a computer.

**Two facts decide everything here (VERIFIED):** migrations only go forward, and an older plugin cannot read some newer records. So the safe way back is the plugin folder **and** the database, from the same moment.

## What to back up

| What | Why | How |
| --- | --- | --- |
| Whole database | Orders, shipments and settings refer to each other | `wp db export` |
| Plugin folder | It must match the database version | archive of `wp-content/plugins/cetech-woocommerce-delivery-engine` |
| `uploads/cetech-delivery-engine/` | Location pack files | archive. They can also be downloaded again |
| Settings alone | A readable copy, or a copy for another site | `wp cetech-de config export --file=...` This is **not** a backup: it holds no orders or shipments |

The file that a [clean start](CLEAN_START.md) makes is not a backup of the shop: it holds only what that run removed.

Take one before every install, and daily on a live shop. Keep a copy away from the server.

## Go back after a bad update

1. Decide: is the fault worse than losing the orders placed since the backup? If not, switch the feature off or pause checkout, and fix forward.
2. Pause checkout or put the shop in maintenance.
3. Save the present state too. You will need it to enter newer orders again.
4. Restore the plugin folder **and** the whole database from the same backup.
5. Clear all caches.
6. Check `wp cetech-de status`, open an old order and its shipment, and place a test order.
7. Enter orders and payments since the backup by hand, from the saved state and the payment provider.
8. Write down what happened.

**Never** restore single tables, edit `cetech_de_db_version`, or put an older plugin on a newer database as a lasting fix.

### If only the code must go back

Tried from version 14 to dev.2: its screens opened and it took an order, but its shipment list failed as soon as a shipment held a newer status. Set such shipments to an old status first (`wp cetech-de shipment set-status`).

### On the training site

Run the [Training operations](../../scripts/training-ops/README.md) workflow with `rollback`, the backup's name, and `restore_db=true`.

## What has been tried

| Exercise | Result | Status |
| --- | --- | --- |
| Upgrade dev.2 to dev.4, dev.5, dev.6, dev.6 to dev.7, and dev.7 to dev.8, on a throwaway shop | Every row kept | **VERIFIED**, [record](../m3-m8/RUN-STATE.md) |
| Restore folder and database to dev.2 | Everything back, a new checkout worked | **VERIFIED** |
| The same with a copy of real data | | **Not done.** Do it before going live |
| Staging restore | | **Not done** |
| Restore of a live shop from its host's backup | | **UNKNOWN** |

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
