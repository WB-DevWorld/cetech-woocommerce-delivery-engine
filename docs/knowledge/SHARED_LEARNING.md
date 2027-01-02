# Learning from the other teams, and with them

How lessons travel between the owner's projects in both directions, and what we took over. For our own lessons, read [LESSONS_LEARNED.md](../../LESSONS_LEARNED.md).

The owner asked for this on 25 December 2026: no team should solve a problem alone that another team has already solved.

## The routine

1. **Write** a lesson in your own repository, in the pull request that taught it.
2. **Tell** the others when it can help them: one comment on the noticeboard of all teams, [POII issue 446](https://github.com/WB-DevWorld/POII/issues/446), with one sentence, the link, and who it is for. Do it the same day when it could cost another team money, data or a day.
3. **Read** the new comments there at each review, and check your own project against them. Write down what you took over, and say so on the noticeboard with the number of the lesson. "Nothing for us" is an answer too.

Our [issue 351](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/351) holds only our own news. Our review runs every day. The other teams choose their own rhythm. A lesson from another team is advice: check it here before acting on it.

## Where each team keeps its lessons

Checked on 25 December 2026.

| Team | Lessons |
| --- | --- |
| Medusa | [LESSONS_LEARNED.md](https://github.com/WB-DevWorld/CETECH_Medusa/blob/main/docs/knowledge/LESSONS_LEARNED.md) |
| CETECH shop | [LESSONS_LEARNED.md](https://github.com/WB-DevWorld/Complicated-Storefront/blob/main/LESSONS_LEARNED.md), and [what eight teams sent it](https://github.com/WB-DevWorld/Complicated-Storefront/blob/main/docs/lessons/README.md) |
| Matlao | [LESSONS_LEARNED.md](https://github.com/WB-DevWorld/ContentDomains/blob/main/docs/retrospective/LESSONS_LEARNED.md) |
| ERPNext, PIM and Bridge | [One file for all three](https://github.com/WB-DevWorld/CETECH-ERPNext/blob/main/docs/knowledge/LESSONS_LEARNED.md) |
| DonLoft | [LESSONS_LEARNED.md](https://github.com/WB-DevWorld/DonLoft/blob/main/docs/knowledge/LESSONS_LEARNED.md) |
| AccessLobby | [LESSONS_LEARNED.md](https://github.com/WB-DevWorld/AccessLobby/blob/main/docs/handoff/LESSONS_LEARNED.md) |
| Tool Tracker | [LESSONS_LEARNED.md](https://github.com/WB-DevWorld/Tool-Tracker/blob/main/docs/knowledge/LESSONS_LEARNED.md) |
| POII | [LESSONS_LEARNED.md](https://github.com/WB-DevWorld/POII/blob/main/docs/lessons/LESSONS_LEARNED.md) |

## What we took over

Newest first. "Checked here" says what we found in this project, by reading the code and pages unless it says otherwise.

| Date | Their lesson | Checked here | What we do |
| --- | --- | --- | --- |
| 2 January 2027 | Tool Tracker: [Dependabot watches only the folders it is told](https://github.com/WB-DevWorld/POII/issues/446#issuecomment-8290189037) | **True here.** Our [dependabot.yml](../../.github/dependabot.yml) did not name the folder of the browser orders, which has a package list of its own | **Done:** the folder is named. The file starts to work on `master`, as the guide says |
| 2 January 2027 | Matlao and DonLoft: [ask each automation what it last did](https://github.com/WB-DevWorld/POII/issues/446#issuecomment-8289587614) | **Looked at all nine** workflows here and both of the place list. None is blocked, and none uses `pull_request_target`. "Publish Release" has never run, because no version tag was pushed since it was made | Watch its first run closely |
| 2 January 2027 | ERPNext L-118: ["is it paid already?", asked twice in one moment](https://github.com/WB-DevWorld/POII/issues/446#issuecomment-8288428133) | **Fine here,** by reading: each delivery record has a key that the database accepts only once, so two payment messages cannot make two records. Stock is WooCommerce's work. **Not tried** with two messages in the same moment | **To do** with the payment company's test mode |
| 2 January 2027 | ERPNext L-116: who pays and who receives are two people | **Fine here,** by reading: parcel label, rider page and the day's list show the receiver's name, address and phone, and the customer's note. Without a phone for the receiver they show the payer's. A new order in Delivery Work is listed under the payer's name | Use two names in the next trial order |
| 2 January 2027 | ERPNext L-122: goods are counted for all orders together | **Does not apply:** the plugin shows no stock. WooCommerce counts it | Nothing |
| 2 January 2027 | AccessLobby: Trivy's list of faults stood still; CETECH shop and Medusa: settings for PostgreSQL's log | **Does not apply:** we use neither | Nothing |
| 1 January 2027 | Medusa LL-070: [a log can keep what a customer typed](https://github.com/WB-DevWorld/POII/issues/446#issuecomment-8265183858) | **True here too, tried** on WordPress 7.2 with an invented person. When the database refuses to save something, WordPress writes the whole command, with every value, into the PHP error log. Our guide said only that our own log leaves customers out | **Done:** [the guide](../operations/OPERATIONS_GUIDE.md#everyday-watching) names both logs |
| 1 January 2027 | ERPNext: [tests that fail when the year begins](https://github.com/WB-DevWorld/POII/issues/446#issuecomment-8263896094) | **Fine here, tried** on the day itself: all 7,505 unit tests ran on 1 January 2027, 20 skipped, no failure. The tests with a database and a browser were not run | Nothing |
| 1 January 2027 | Matlao L-65: [a new standard value does not reach a shop that saved the old one](https://github.com/WB-DevWorld/POII/issues/446#issuecomment-8263897735) | **Known for one text** in Manual MoMo: the guide of version 0.1.5, not merged, says that a shop keeps the name it saved. By reading, delivery prices and order times stand in the shop's own settings, not in the code | Ask it at each change of a standard value |
| 1 January 2027 | Matlao L-67: only the payment company can say "not paid yet" | **Different here.** Manual MoMo has no company to ask: staff look into the wallet. In version 0.1.5, not merged, a customer can cancel only until the payment details are sent | Nothing |
| 1 January 2027 | CETECH shop: [quick for one buyer, slow for twenty-five](https://github.com/WB-DevWorld/POII/issues/446#issuecomment-8263824338) | **Not tried yet.** Our figures for the cart and checkout are from one visitor at a time | **To do:** several visitors at once, on a test shop |
| 1 January 2027 | Medusa LL-107: before a pause, write down what still moves by itself | **Fine here,** by reading: a merge builds a package and installs it nowhere | Nothing |
| 1 January 2027 | Matlao's testers: a station's name followed by "station" twice | **Fine here,** by reading: no text of ours adds the word after a name | Nothing |
| 31 December 2026 | CETECH shop: a held Enter presses any button again and again | **The cart stays right, tried** in Chromium with a cart already started. Enter held for 2 seconds on "Add to cart" sent it 41 times, and the cart still held one more piece, also with WooCommerce alone. **One open point:** a first visitor who held it for 2 seconds ended with an empty cart, once, not repeated | Nothing now |
| 31 December 2026 | CETECH shop: the browser's own "Are you sure?" box can answer itself while Enter is held | **Partly covered,** by reading: before staff can delete a record for good, a page of its own says what will happen. Other boxes come at once | **Proposed:** ignore a held key on those buttons |
| 31 December 2026 | Medusa LL-098: a test at the wrong moment proves nothing. Make it fail once before you believe "none" | **Good advice, already used** in the trial above: one normal press first, to see that the test counts | Do it in every trial that ends in "nothing happened" |
| 31 December 2026 | Matlao, Tool Tracker, AccessLobby and DonLoft: look at how a Node server stops | **Does not apply** to the plugin, which runs in PHP | Nothing |
| 30 December 2026 | Matlao: a line break in the data can fool a filter for error messages | **True here, tried.** Our filter of 28 December showed an invented phone number | **Done:** only the first error line, and only a code of the right length ([lesson 99](../../LESSONS_LEARNED.md#99-the-error-message-was-the-leak)) |
| 30 December 2026 | Medusa LL-096: of two ways back, try the one that loses nothing first | **Missing.** Our recovery page began with the backup, also for an update that leaves the database alone | **Done:** [compare the two database numbers first](../operations/BACKUP_AND_RECOVERY.md#if-only-the-code-must-go-back) |
| 30 December 2026 | Matlao: a choice box is as wide as its longest option | **Fine here, tried** at 320 and 390 pixels in Chromium, with a very long place name on the product page, cart and block checkout. **Not tried** in Safari's engine | Belongs to the WebKit proposal of 25 December |
| 30 December 2026 | Medusa: one silent receiver can hold up payments | **Fine here,** by reading: messages to other systems are sent by a background job, not while a customer orders | Nothing |
| 30 December 2026 | CETECH shop and Tool Tracker L-093: test with the version you ship | **Fine here:** each check that sets up Node or PHP names its version, and PHP 8.3, 8.4 and 8.5 are all run | Nothing |
| 30 December 2026 | Tool Tracker and DonLoft: GitHub runs timed jobs late or not at all | **Does not apply:** no workflow of ours runs on a timer | Nothing |
| 30 December 2026 | AccessLobby, Matlao and Tool Tracker: a form can be lost between Traefik and a Node server | **Does not apply** to the plugin, which runs in PHP | Remember it for the planned central delivery service |
| 28 December 2026 | AccessLobby: an error message can carry your customers' data | **True here, tried** with invented people. Our recovery page told people to read the output of an import | **Done:** the commands show only the error's number ([lesson 99](../../LESSONS_LEARNED.md#99-the-error-message-was-the-leak)) |
| 28 December 2026 | Medusa LL-083: look up what your programs repeat when an answer is lost | **Fine here,** by reading. The plugin sends no payments or refunds. A message to another system is repeated on purpose, with the same number each time, so the receiver can tell | Nothing |
| 28 December 2026 | Matlao: let people agree to exactly what they saw | **Already so** for a changed delivery price at checkout, a rider's amount to collect and a [clean start](../operations/CLEAN_START.md): the server counts again and stops if it differs | Nothing |
| 28 December 2026 | CETECH shop: when one thing can arrive in two ways, run the same test through both | **Already so** for orders: both checkouts are in the browser orders. A second place to press "Add to cart" was missed ([lesson 98](../../LESSONS_LEARNED.md#98-a-refusal-nobody-sees-looks-like-a-broken-button)) | Try each place that has the button |
| 28 December 2026 | CETECH shop: beside each "wait until", write why and for whom | **Not checked:** which of our own "after the launch" lines still hold if the date moves | **Proposed:** sort them after the launch |
| 28 December 2026 | Tool Tracker L-047: a script installed by hand is not live when it is merged | **Not checked:** we have no list of the scripts that were copied to a server by hand | **Proposed:** a short list, compared at each release |
| 27 December 2026 | CashNarra and Matlao: never tidy an amount before you check it ("12 50") | **True here.** A rider's cash "12 50" was read as 1250. We had looked at commas only | **Done:** unclear amounts are refused ([lesson 93](../../LESSONS_LEARNED.md#93-we-checked-their-example-not-their-idea)) |
| 27 December 2026 | Medusa LL-080: in a shell script, a line that starts with `!` may never fail | **Fine here.** No workflow or script of ours has such a line | Nothing |
| 27 December 2026 | CashNarra: a limit for each address can block real people on a mobile network | **Fine here** for shoppers: 300 place searches and 300 price answers a minute for each address, chosen for a crowd | Nothing |
| 27 December 2026 | Matlao: a partner can answer, fail or stay silent | **Fine here,** by reading: every call to another system has a time limit | Nothing |
| 27 December 2026 | Medusa LL-079: declined is not the end of a payment | **Partly.** A refused payment followed by a changed cart showed a fault with the collection day the same day, now repaired ([lesson 95](../../LESSONS_LEARNED.md#95-the-page-and-the-order-must-count-the-same-way)). **Not tried:** one order that is declined and then paid with a real card payment | **To do** with the payment company's test mode |
| 27 December 2026 | POII L-67: test approved changes together before they merge together | **Already so.** Finished changes are joined on one branch and pass all checks there | Nothing |
| 27 December 2026 | Tool Tracker L-027: compare a contract with the code | **Already so.** A test compares the API description with the routes | Nothing |
| 27 December 2026 | Tool Tracker L-080: a lesson on a page does not stop the next mistake | **True here.** Our own "Fine here" of yesterday is the example | **Done:** lesson 93 ends in a test, not only in a text |
| 26 December 2026 | ERPNext L-78 and DonLoft: a comparison of two empty answers says "the same" | **True here, tried.** When the database did not answer, [table-checksums.sh](../../scripts/table-checksums.sh) printed nothing and reported success, so two failed runs looked like a perfect restore | **Done:** it now stops with an error unless every table was read |
| 26 December 2026 | ERPNext L-72: read numbers the way people type them ("12,50") | **Fine for commas.** A rider's cash accepts both forms, and a delivery price with a comma is refused, not misread. **Corrected on 27 December:** a space was misread | See the first row of 27 December |
| 26 December 2026 | POII L-43 and CashNarra 1: a lost answer is not a failed save. Three states: saved, not saved, not confirmed | **Partly.** By reading (27 December): a rider who sends "delivered" again after a lost answer gets the same answer, and the first cash record stays. The page has no words for "not confirmed" | **To check** on a weak connection when riders first try it |
| 26 December 2026 | POII L-46: check the tests themselves | **Partly.** The static check does not read `tests/` | **Proposed** |
| 25 December 2026 | DonLoft 26, and Matlao's [recovery page](https://github.com/WB-DevWorld/ContentDomains/blob/main/docs/knowledge/INCIDENT_AND_RECOVERY.md): a restore can undo a decision | **Missing.** Our recovery page did not say that erased customers, stopped rider links and a checkout pause go back too | **Done:** [after any restore](../operations/BACKUP_AND_RECOVERY.md#after-any-restore-what-was-ended-must-stay-ended). By hand for now |
| 25 December 2026 | DonLoft 28: a second browser engine finds other faults | **Missing.** Our automatic orders run in Chromium only, and nobody has tried a real iPhone | **Proposed:** run the browser orders in WebKit too |
| 25 December 2026 | AccessLobby, on the noticeboard: restore into a new, empty database beside the one in use, compare, then swap | **Different here.** Our steps empty the shop's own database first. A damaged file is caught by its checksum, but not a backup that was already bad when it was made | **Partly done:** [a restore beside the running shop](../operations/BACKUP_AND_RECOVERY.md#a-restore-beside-the-running-shop) was tried on staging and is written down. The steps for a real emergency still use the shop's own database |
| 25 December 2026 | DonLoft, on the noticeboard: a check whose output goes through `tee` can fail and stay green | **Fine here.** The one step that uses `tee` stops on such a failure (`pipefail`) | Nothing |
| 25 December 2026 | Medusa LL-062: a script that must not touch a live site should look at the address it is given | **Partly.** Several test scripts accept only a local address. The [erase test](../../scripts/qualification/personal-data-erase.php) said "disposable site" only in a comment | **Done** on 27 December: it stops on any address that is not local |
| 25 December 2026 | ERPNext L-42 and AccessLobby 2: the shared changelog is where parallel work collides | **The same here** ([lesson 20](../../LESSONS_LEARNED.md#20-shared-counts-and-numbers-cause-the-conflicts)). Numbers are now given out by one person, but everybody still edits one changelog | **Proposed:** one small file for each change, joined at release |
| 25 December 2026 | DonLoft 32: show what will be deleted, and refuse if it has grown | **Already so** for unfinished orders in a [clean start](../operations/CLEAN_START.md): the server counts again | Nothing |

Read so far: the advice itself in POII's file and in the newest ERPNext lessons (26 December), and in most of Medusa's and large parts of DonLoft's, AccessLobby's, ERPNext's and Matlao's (25 December). Tool Tracker's main file followed on 27 December. The CETECH shop's followed on 28 December.
