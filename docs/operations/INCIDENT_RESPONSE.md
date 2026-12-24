# Incident response

What to do when a live or staging shop misbehaves, or when private information may have leaked. The plugin has not run in a live shop yet, so this page is a **RECOMMENDED** plan built from faults seen on test sites. Names of the people on duty are not decided.

## Shop trouble

### How serious is it?

| Level | Example | Act |
| --- | --- | --- |
| 1 | Nobody can order. Wrong prices are charged. One shopper sees another's data | Now. Pause checkout |
| 2 | Some products or one checkout type cannot be bought | The same day |
| 3 | An admin screen, a text, an email | Issue, next package |

### First fifteen minutes

1. **Write down** the time, the site, the version and what the shopper saw, including the "Reference".
2. **Stop harm.** Wrong price or leaked data: pause checkout (`wp cetech-de pause start --reason="..." --user=<login>`), or switch the feature off in Settings.
3. **Look**: Needs Attention, `wp cetech-de doctor`, the WooCommerce log, the PHP error log.
4. **What changed last?** An install, a setting (the audit log and `pause history` name the person), a theme, a cache or another plugin.
5. **Tell the owner** what is known, what is not, and what you suggest.

### Then choose

| Cause | Usual answer |
| --- | --- |
| Old files after an install | Clear all caches |
| A new feature | Switch it off. Data is kept |
| A setting | Put it back. For an import, `wp cetech-de bulk rollback <job> --user=<login>` |
| The new version | [Go back](BACKUP_AND_RECOVERY.md#go-back-after-a-bad-update), with the owner's yes |
| Another plugin | Test on staging before you switch it off on the live shop |

Changing a live shop needs the owner's approval, also in an emergency, except for a pause that the owner has allowed in advance. **Decision needed:** who may pause checkout without asking?

## Leaked secret or personal data

1. Treat it as public from the first second. **Change the key or password first**, then clean up.
2. Remove it from the current files. Older commits, forks and caches keep it, and shared history is not rewritten here without a decision.
3. Do not repeat the value in an issue, a pull request, a log or a chat.
4. Write down what was exposed, since when, and who could have seen it.
5. If it was about customers, the owner decides with legal advice whether people or the Data Protection Commission must be told. See [SECURITY_AND_PRIVACY.md](SECURITY_AND_PRIVACY.md#personal-data).

A weakness in the code follows [SECURITY.md](../../SECURITY.md): report it privately, fix it, then publish the lesson without a recipe.

## Afterwards

Within a few days, and without blame: what happened, when it was noticed, the cause, what fixed it, and what would have shown it earlier. Add a lesson to [LESSONS_LEARNED.md](../../LESSONS_LEARNED.md), a row to [TROUBLESHOOTING.md](../engineering/TROUBLESHOOTING.md) and a test.
