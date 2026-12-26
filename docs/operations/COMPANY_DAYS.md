# Following the company's days in ERPNext

A shop can take the days on which its company closes, or keeps open, from the company's ERPNext. New in `1.0.0-m3.0-dev.44`, asked for by the owner on 26 December 2026.

**It is optional and off.** A shop without ERPNext needs nothing from this page: its own [Holidays](HOLIDAYS.md) decide alone, and its screens don't mention ERPNext outside the switch in Settings. It needs no upgrade of the database.

## Who decides

The owner decided on 26 December: a shop that is not connected is changed by its own admins; for a connected shop, the ERPNext admins have the final say.

| The day in ERPNext | In the shop |
| --- | --- |
| Closed | No deliveries, whatever the shop's list or a Delivery Area says |
| Open | Deliveries, also on a Sunday, on a day in the shop's list and on a day that a date rule closes |
| Neither | The shop decides: its list, its choices per Delivery Area, the days and closures of its date rules |

The Holidays page shows this beside each line. Cut-off times, days of the week and "same day included" are still set in the shop; ERPNext sends them, and a later version will read them. Collection days are the shop's own.

## Set it up

1. The people who manage ERPNext need the CETECH Commerce Bridge app with company settings for shops. They give the shop its own API key and secret ([their page](https://github.com/WB-DevWorld/cetech_commerce_bridge/blob/main/docs/COMPANY_SETTINGS_FOR_SHOPS.md)). Send a key privately, never by GitHub or email lists.
2. In **Delivery Engine → Settings**, under Advanced settings, tick **Follow the company's closed days in ERPNext** (`enable_company_days`). The Activate button leaves it off.
3. In **Delivery Engine → Holidays**, under **Connection to ERPNext**, enter the address, the key and the secret, and press **Save and read**. The page then lists the days.

It works on promised dates, so it needs those on and a published rule, like the holiday list. **Stop following ERPNext** deletes the key and the days. Switching the switch off keeps them, unused.

## When something goes wrong

The shop reads once an hour in the background, and when staff press **Read now**. It never reads while a customer waits. If a reading fails, the last good days stay in force and customers go on ordering. The Holidays page says what happened, and turns the reading's time into a warning after two days.

| Message | What to do |
| --- | --- |
| ERPNext refused the API key | Ask for a new key |
| This shop may not read the days yet | In ERPNext, the shop's connection must be allowed to read company settings |
| Doesn't offer the days at this address | Check the address, or update the Bridge app |
| Did not answer | ERPNext needs a public `https` address. A redirect is not followed |
| Can't be used on this site | The shop was copied or moved. Enter the key again |

## Limits

- ERPNext sends today and the next 60 days. For later days the shop's own list counts.
- Days that differ by country are not read yet. The page warns when ERPNext has some.
- The time zone is only compared, and the page warns when it differs.
- A change in ERPNext can take an hour to arrive. Dates on placed orders stay.
- The connection and the days are not part of the configuration export. A [clean start](CLEAN_START.md) keeps them.

## How it is built

The format was agreed with the Bridge team in [issue 285](https://github.com/WB-DevWorld/cetech-woocommerce-delivery-engine/issues/285). `CompanyDaysReader` asks `/api/method/cetech_commerce_bridge.company_settings.for_shops.read`; `CompanyDays` reads the shop's own entry whole and never joins it with the general one (`*`). An older document is ignored, a value that can't be read is passed over, and a missing list changes nothing. `ShopDeliveryDays` joins the company's days with the shop's list, and `PromiseHolidayOverlay` applies both to copies of the rule's calendar. The key is encrypted and bound to the shop's address, like the WhatsApp token. [Decision 56](../knowledge/TECHNICAL_DECISIONS.md) has the reasons.
