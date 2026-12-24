# What we would do differently

If we started again tomorrow. Each part says what we did, why it was less effective, what we would do, and what it would give. The last column of the table says whether to change it now or later.

## At a glance

| Area | Change | When |
| --- | --- | --- |
| Planning | One usable path first, engines only when it needs them | Now, for all new work |
| Workflow | Merge small and switched off. No long stacks | Now |
| Testing | A real shop in CI, with real-size data | Partly now, the rest after go-live |
| Documentation | One page of truth, archive the rest | After go-live |
| Database | Two database makes from the first query | Done in December |
| Code organisation | Modules instead of one start-up file | Gradually, when files change |
| Releases | One line, one number per build | After the batch reaches `master` |
| Collaboration | Say what was read, and carry approvals word for word | Now |

## Architecture and planning

**We did:** a full requirement register, then the general engines behind it.
**Less effective because:** general engines need guesses about use. The saved quote was superseded by one answer from the owner.
**We would:** build one path end to end in the first two weeks: one shop, one area, one price, delivery or pickup, a placed order. Add a rule only when a real order needs it.
**Benefit:** the owner corrects direction in days, not months.
**When:** now. [#227](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/227) and [#228](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/228) should start this way.

## Code organisation

**We did:** clear layers, with everything registered in `src/Bootstrap/Plugin.php`.
**Less effective because:** each piece of work edited the same file.
**We would:** use the module list from [#206](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/206) on the first day, and split a file when it passes about 500 lines.
**Benefit:** fewer conflicts and reviews a person can finish.
**When:** later, a piece at a time. A large tidy-up before go-live adds risk.

## Workflow

**We did:** long stacks in October, waiting pull requests in November, a second line since October.
**Less effective because:** unmerged work gets old, and work on two lines is done twice.
**We would:** merge each step the day it is green, switched off. Never have more than two unmerged steps. Give each long-lived branch an end date.
**Benefit:** a change of plan costs a few days of work, not weeks.
**When:** now.

## Technology choices

**We did:** WordPress and WooCommerce with strict, modern PHP, and an exact PHP build from an outside archive.
**Less effective because:** strict types met loose hooks (#272), and the archive changed (#141, [#199](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/199), [#229](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/229)).
**We would:** keep the platform and the strictness, convert values at the WooCommerce edge, and host our own copy of tools.
**Benefit:** fewer error pages, and CI that fails only for our own mistakes.
**When:** edges now, hosting soon after go-live.

## Component design

**We did:** separate address and delivery editors for product page, classic cart, block cart and checkout.
**Less effective because:** the same fault returned in each. The block editor still asked for codes in December (#279, fault 8).
**We would:** write one description of the editor's behaviour (fields, order, what is kept on change) and run the same test on every surface.
**Benefit:** one fix, checked everywhere.
**When:** write the shared test now, merge the code later.

## Database

**We did:** careful migrations, tested on one database make with few rows.
**Less effective because:** real servers and real catalogues differ.
**We would:** test on MariaDB and MySQL with a large made-up catalogue from the first query, and log slow admin pages.
**Benefit:** faults such as [#192](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/192), [#196](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/196), [#234](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/234) and [#238](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/238) appear before a person sees them.
**When:** makes are done (#241, [#251](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/251)). The large catalogue should come now.

## API and integrations

**We did:** API, webhooks and commands in full, then waited for a user.
**Less effective because:** nobody outside has confirmed that they fit.
**We would:** agree on one call with one real system, and let it use that call before we write the next.
**Benefit:** a smaller API that is known to work.
**When:** now, with the first system that needs it.

## Security and performance

**We did:** strong checks on admin rights and data, then found cached shopper data (#268), unnamed bulk commands (#276) and slow pages (#192) late.
**Less effective because:** we checked each function and not the whole page as a stranger would see it.
**We would:** add three questions to each review: could a cache store this, who is recorded as having done it, and how many queries does it make on the full catalogue?
**Benefit:** these faults are cheap to avoid and expensive to find later.
**When:** now. The pull request template already has an experience check (#232) that can carry them.

## Testing

**We did:** hundreds of unit test files, with real shops used late.
**Less effective because:** the faults were at the edges that unit tests replace with fakes.
**We would:** keep unit tests for rules and calculations. For checkout, run ten real purchases in a browser on every package.
**Benefit:** green would mean "you can buy something".
**When:** [#236](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/pull/236) already installs the package on a throwaway site. Add purchases next.

## Documentation

**We did:** a document per stage, per package and per decision.
**Less effective because:** old and new looked alike, and nothing was removed.
**We would:** keep one status page, one decision list and one guide. Evidence stays in the pull request. Archive a page the day it stops being true.
**Benefit:** a new person is ready in an hour.
**When:** the archive move after go-live, the habit now.

## Priorities and time

**We did:** the hard, interesting parts first.
**Less effective because:** the live shop has not gained anything yet.
**We would:** ask each Monday, "what can a shopper or staff member do this week that they could not do last week?"
**Benefit:** unused work shows up after one week.
**When:** now.

## Collaboration

**We did:** rules for three editors, then many AI conversations at once.
**Less effective because:** approvals, stops and shared numbers were not visible to everyone.
**We would:** keep one coordinator, one keeper per shared thing (migration numbers, status page, version), and messages that quote the approval.
**Benefit:** the owner answers each question once.
**When:** now. Most of it began in the last days of December and worked.
