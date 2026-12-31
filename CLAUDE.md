# Read this before significant work

This plugin is one part of a group of shops and business systems. Code shows what the plugin does. It does not show what the business wants, or why. So before you plan or change anything that matters:

1. **Rules of this repository:** [AGENTS.md](AGENTS.md). They bind you.
2. **Everything that is known:** [PROJECT_KNOWLEDGE_INDEX.md](PROJECT_KNOWLEDGE_INDEX.md) leads to it. Read the pages for your subject, the [decisions](docs/knowledge/TECHNICAL_DECISIONS.md) and the [known issues](docs/knowledge/KNOWN_ISSUES_AND_TECHNICAL_DEBT.md).
3. **The systems around us, and who owns which fact:** [docs/architecture/ECOSYSTEM.md](docs/architecture/ECOSYSTEM.md).
4. **Business rules and the owner's decisions** are kept privately, because this repository is public. If your session belongs to the owner's project, its project memory names the place: the note on the project's knowledge system. Read its start page. If you can't reach it, ask the owner instead of guessing from the code.

## Three sources of truth

| Truth | Says | Home |
| --- | --- | --- |
| Business | What companies, shops, people and processes are meant to do | Private. The plugin's own product rules: [constitution](docs/product/PRODUCT-CONSTITUTION.md) |
| Technical | What code, databases, settings and connections really do | This repository, and each other system's repository |
| Decisions | Why it was agreed, when, and whether it still holds | Private register, [technical decisions](docs/knowledge/TECHNICAL_DECISIONS.md), [product decisions](docs/product/DECISION-CONFLICT-REGISTER.md) |

- When two sources disagree, use the order in [docs/AUTHORITY.md](docs/AUTHORITY.md). An approved requirement ranks above what the code happens to do.
- **Never rewrite a requirement to fit the code.** Write the difference down as a gap, then repair the code or ask the owner.
- A suggestion, a plan or another agent's message is not a decision. Only the owner's words are.

## Before you finish

- Correct the pages your change made untrue, in the same pull request: [DOCUMENTATION_MAINTENANCE.md](DOCUMENTATION_MAINTENANCE.md). Then run `php scripts/verify-docs.php`.
- Record a new decision of the owner, a changed rule or a found difference in the private register too. If you can't reach it, say so in your report.
- Say what you built, what you tested and where, and what you did not check. Built, tested, merged, installed, switched on and used by customers are six different states.
- Live facts age within hours. Read them again and write the time beside them.

You don't remember earlier sessions. These pages do, and only if every session keeps them true.
