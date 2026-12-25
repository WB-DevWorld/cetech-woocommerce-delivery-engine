# Risks and mitigations

What could go wrong from here. Likelihood and impact are our judgement on 24 December 2026 (H high, M medium, L low). Faults that already exist are in [KNOWN_ISSUES_AND_TECHNICAL_DEBT.md](KNOWN_ISSUES_AND_TECHNICAL_DEBT.md).

| # | Risk | Likely | Impact | What reduces it now | What is still needed |
| --- | --- | --- | --- | --- | --- |
| 1 | Checkout fails with the real theme, cache or payment plugins | H | H | Tests on throwaway shops | Orders on staging before going live |
| 2 | Each merge into `master` waits for a reviewer and for the owner | H | M | Finished work collects in the batch first | A named second reviewer, and removing the outdated rule |
| 3 | One person approves everything and holds most access | H | H | Rules and records in Git | A deputy for approvals and access |
| 4 | Old copies in a cache after an install | H | M | Install steps say to clear caches | Automatic clearing on staging and live |
| 5 | Going back loses new orders | M | H | Backup and rehearsal on sample data | A rehearsal with real data, and a decision on acceptable loss |
| 6 | Refused checkouts are noticed late | M | H | Needs Attention lists them and its badge counts them. Log entries with a reference. From `dev.27`, an email to staff, off until an address is entered | Enter an address on the live shop, and turn it on |
| 7 | Private information reaches the public repository | M | H | Secret scan, documentation check, rules | Review of what the package and old commits show |
| 8 | A stolen login changes code or a site | L | H | Protected branch and tags | Two-factor login, a separate account for automation |
| 9 | An outside archive changes and stops CI | H | L | Pins and clear messages | Our own copy |
| 10 | Wrong delivery prices, because there is no cost data | M | M | Prices are easy to change, old orders are safe | Record real costs from the first order |
| 11 | Delivery tables grow without limit | M | M | None. The keep time empties customer details, it does not remove rows | A clean-up job for old rows, if the size ever matters |
| 12 | Personal data is kept longer than the law allows | M | H | Erase requests and a keep time cover [all delivery details](../operations/SECURITY_AND_PRIVACY.md#erase-export-and-keep-times). The keep time removes nothing until it is set on the shop; the owner chose 5 years and 3 months | Legal advice, and WooCommerce's own settings |
| 13 | Unused engines confuse people and slow every change | H | M | Labels in these pages | Remove or archive after going live |
| 14 | Documents drift from the code again | M | M | Generated reference and CI check | Reviews every three days |
| 15 | Parallel AI work collides or repeats itself | M | M | One keeper for numbers, one status page | Issues for every fault |
| 16 | The only full copy of the private archive is lost | M | M | Pushed work is safe on GitHub | A second copy on another device |

Review this page before every release and after every incident.
