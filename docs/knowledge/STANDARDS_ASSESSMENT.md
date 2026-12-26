# Standards and good practice

How this project compares with common standards. **It is a self-assessment from code, settings and records on 24 December 2026.** The project holds no certificate, and nothing here claims compliance.

Status: **Good**, **Partly**, **Weak**, or **Not applied**.

| Standard | Why it matters here | Status | Evidence | Gap and next step | Priority |
| --- | --- | --- | --- | --- | --- |
| [OWASP Top 10:2025](https://owasp.org/Top10/2025/0x00_2025-Introduction/) | Checkout and customer data | Partly | Table below | An outside review | High |
| OWASP ASVS | A checklist for that review | Not applied | None | Use level 1 for API, webhooks and admin actions | Medium |
| [WCAG 2.2](https://www.w3.org/TR/WCAG22/) AA | Shoppers must be able to order with a keyboard or screen reader | Partly | Question 6 in the pull request template, labels and radio buttons in the code. No test record of the whole journey | One manual test with keyboard and screen reader, then automatic checks | High |
| Personal data law (Ghana Act 843, others by country) | Addresses and phone numbers | Partly | Little data is stored. Export, erase and a keep time cover it. The owner chose 5 years and 3 months; no shop is set to it yet | Legal advice, a privacy notice: [privacy](../operations/SECURITY_AND_PRIVACY.md#personal-data) | High |
| Automated tests and CI | Every change goes through it | Good | [Testing](../engineering/TESTING_STRATEGY.md) | Purchases in a browser, four forgotten classes | High |
| Secure development and DevSecOps | One pipeline builds what customers run | Partly | Reviews, secret scan, protected tags, checksums | Dependabot, actions pinned by commit, code scan, list of parts (SBOM) | Medium |
| [Semantic Versioning](https://semver.org/) | Shops must know what they run | Good | [Version rules](../engineering/CI_CD_AND_RELEASE.md#version-numbers) | Before 1.0, a new `dev` build may change anything | Low |
| [Conventional Commits](https://www.conventionalcommits.org/) | Readable history | Partly | Most commits since October | Not checked. Do not add a gate until people miss it | Low |
| GitHub practice | Shared, public work | Partly | Templates, code owners, rulesets, eight checks | A regular second reviewer, and one set of branch rules instead of two | High |
| ISO/IEC 25010:2023, product quality | A common language for quality | Partly | Table below | Speed and ease of use are not measured | Medium |
| ISO/IEC/IEEE 12207, life cycle | Shows missing processes | Partly | Requirements, design, tests, releases and maintenance are described | Operation and retirement were thin until now | Low |
| ISO/IEC 27001, information security management | About an organisation, not a plugin | Not applied | None | Only if CETECH wants it as a company | Low |
| Twelve-Factor App | Written for hosted services | Partly fits | No secrets in code, logs as a stream, equal test databases | Settings live in the WordPress database by design | Low |
| Infrastructure as code | Sites are set up by hand | Weak | Docker test shop and the training workflow only | Script for staging installs and cache clearing | Medium |
| SOLID, DRY, KISS | Cost of change | Partly | Layers, one resolver, small classes | `Plugin.php`, unused engines, four editors for one address | Medium |

Only the sources with a link were opened during this review. ISO texts are not free, so those rows rest on their public summaries. The current edition of 12207 was not confirmed.

## OWASP Top 10:2025, line by line

| Category | Our state |
| --- | --- |
| A01 Broken access control | Capability and nonce on admin actions, separate rights for private costs, sellers kept out. No outside test |
| A02 Security misconfiguration | API, webhooks and embeds are off by default. The package ships internal documents |
| A03 Software supply chain failures | No runtime packages. Actions pinned by tag, alerts off, test tools with known advisories |
| A04 Cryptographic failures | Webhook secrets encrypted, messages signed. Everything else rests on the shop's HTTPS |
| A05 Injection | Prepared statements and an extra SQL guard. Output is escaped |
| A06 Insecure design | Server decides, missing price is refused, pause for emergencies |
| A07 Authentication failures | WordPress and WooCommerce sign-in only. WooCommerce keys on our own API proven on a clean shop and on staging, not on the live one |
| A08 Software or data integrity failures | Checksums, protected tags, build from a named commit. No signature on packages |
| A09 Security logging and alerting failures | Changes and refused checkouts are logged. Refused checkouts show in Needs Attention. **No message is sent to anyone** |
| A10 Mishandling of exceptional conditions | Checkout stops when it cannot be sure. Some errors were swallowed in the past ([lesson 3](../../LESSONS_LEARNED.md#3-test-data-must-look-like-real-data)) |

## ISO/IEC 25010:2023, in our words

| Quality | Our view |
| --- | --- |
| Functional suitability | Strong in the core, unused parts beside it |
| Performance efficiency | Faults of size were fixed. Nothing measures it |
| Compatibility | Good with WooCommerce, unknown with much of the real plugin set |
| Interaction capability | Improved in December. Accessibility and staff acceptance are open |
| Reliability | Refuses rather than guesses. No live record yet |
| Security | See above |
| Maintainability | Clear layers, one start-up file that is too big |
| Flexibility | Not tied to a country, theme or host |
| Safety | Not relevant beyond wrong promises to customers |
