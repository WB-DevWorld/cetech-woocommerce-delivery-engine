# Glossary

Words used in the code, the documents and the team. Staff words on the screens are in the [training glossary](../training/08-GLOSSARY.md) and the [admin language guide](../ADMIN-UI-LANGUAGE-GUIDE.md).

| Word | Meaning |
| --- | --- |
| Acceptance list | The customer and staff cases that a version must pass with real people |
| Activate Delivery Engine | The button that switches on the shopper-facing features together |
| Batch | The branch `batch/m3-m8-2026-11`, with everything newer than M2 |
| Classic, Blocks | The two kinds of WooCommerce cart and checkout. Separate code, both must be tested |
| Coverage group | Places inside a Delivery Area |
| Delivery Area | A group of places with the same treatment. In code: *destination zone* |
| Delivery Charge | A price for an option in an area. In code: *rate card* |
| Delivery group | Cart lines that travel and are priced together. Its id contains `\|` |
| Delivery HQ | A separate plugin in `hq/` for a future central delivery service |
| Delivery Option | What a customer picks, such as Standard Delivery. In code: *delivery offer* |
| dev.N | Development build `1.0.0-m3.0-dev.N` |
| Effective configuration, ECR | The settings that apply to one product after inheritance, and the resolver that finds them |
| Embeds | Shortcodes and blocks |
| Fail closed | Refuse when something cannot be confirmed, instead of guessing |
| FLAIROC | A CETECH shop that was used as an early test target |
| Fulfilment availability | Where goods come from: In Store, In Warehouse, International |
| HPOS | WooCommerce's own order tables |
| Idempotency key | A value a caller sends so that a repeated request does the work once |
| Location pack | A country's list of places |
| Logistics profile | Handling facts of goods. Private |
| M1 to M8 | Milestones from October. M2 was accepted. The plan for M3 to M8 was withdrawn on 20 December |
| Needs Attention | The staff list of things that need a decision |
| Outbox | The table where events wait until they are sent |
| PDP | Product page |
| Promise | The delivery date range told to a shopper, saved on the order |
| Quote | A saved, locked price from October. Not in use |
| rc.N | Release candidate `1.0.0-rc.N` |
| Ruleset | GitHub's branch and tag protection |
| Schema | The number of the database version |
| Snapshot | The copy of delivery details on an order. Never rewritten |
| Staging, training | The two shared test sites. Staging has the shop's real plugins, training is for staff practice |
| Switch, flag | A setting that turns a feature on. Off in the code by default |
| WS1, WS2, WS3 | Areas of responsibility: shopper screens, WooCommerce and orders, core and releases |
