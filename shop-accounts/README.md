# CETECH Shop Accounts

A small WooCommerce plugin, separate from the Delivery Engine. It tells customers how long an unused shop account is kept, warns them before it is deleted, and keeps every account with something still open.

**State on 2 January 2027:** version 0.1.0 is on the CETECH shop and its staging shop. Version 0.1.1 was tried on a throwaway shop only.

It is for shops that sell physical goods. It never touches a sign-in at AccessLobby. Matlao is left out of the rule (the owner, 2 January 2027).

## The rule

The owner decided it on 2 January 2027: **an account is deleted after 24 months without signing in or visiting while signed in.** Buying isn't needed to keep it.

| When | What happens |
| --- | --- |
| A customer joins | The registration form and WooCommerce's welcome email say the rule. Where the registration form is switched off, the rule stands under the sign-in form of My account instead (0.1.1). An account made by a sign-in service gets no such email. It sees the rule once on its first shop or cart page, or pinned if it starts on the account page |
| Any time | The rule is pinned above every page of My account. It can't be closed |
| 30 days before the end of the period | The customer gets an email that names the day. An account that is already overdue gets the full 30 days too |
| They sign in, or visit signed in | The 24 months start again |
| An order is open, or a return | The account is kept. When all is finished, a new warning starts |
| The day in the email has come | The account goes, with its saved addresses. Past orders stay as guest orders |

**Open** means every order status except Completed, Cancelled, Refunded and Failed, and every return in the Delivery Engine that is not completed or cancelled. Money that is still owed on a finished order, outside a return, is not recorded in WooCommerce, so the plugin can't see it. Another plugin can keep an account with the filter `cetech_shop_accounts_has_open_business`.

**Never deleted:**

- accounts with any other role than Customer or Subscriber, such as staff and trade buyers. They don't see the notice either
- accounts without a recorded visit. WooCommerce leaves them alone too
- accounts whose warning could not be sent

## Apps that do more than sell goods

Nothing of this is built, and Matlao doesn't use it. The owner keeps it as the standard for any later app that needs the rule:

1. The rule never deletes the app's account, its content, messages or paid plans, nor anybody's AccessLobby sign-in.
2. It may clear shop details only, such as saved addresses.
3. Any visit to the app counts as activity, not only a visit to its shop part.
4. A customer record shared by several shops or with a paid plan is never deleted because one of them was unused.
5. The warning, and the protection for open orders, returns and refunds, are the same as above.

## Set up

1. Install the ZIP and activate it. The plugin comes first, because WooCommerce alone deletes without a warning.
2. **WooCommerce > Settings > Accounts & Privacy > Retain inactive accounts:** 24 months. This is the only place for the period. If it is empty, nothing is deleted and no notice is shown.
3. Run `wp cetech-accounts check`. It counts who would be warned or deleted now, and changes nothing.
4. Put `[cetech_account_rule]` on the shop's privacy page. The text then follows the setting.
5. **WooCommerce > Settings > Emails > Unused account will be deleted:** read it. If it is switched off, no account is deleted.

The round runs once a day with WooCommerce's own clean-up, so the site's scheduled tasks must run. It sends at most 200 emails, and deletes at most 200 accounts, a day. Each round is noted in WooCommerce > Status > Logs, `cetech-shop-accounts`, in numbers without names.

**Without this plugin the setting still works, but without a warning and without a look at orders.** Before you switch the plugin off, empty the setting.

## How it works

- It answers WooCommerce's filter `woocommerce_delete_inactive_account_roles` with a role that nobody has, so WooCommerce's own deletion finds nobody. It then does the same work itself, with the same setting, the same roles and the same record of visits (`wc_last_active`).
- The last visit is read again just before each step, because the customer may be back.
- A warning is stored on the account with the visit that it is about. After a new visit it no longer counts.
- All words for customers come from `Notices::sentences()` and `WarningEmail::lines()`.

## Build and test

```bash
# from the repository's root, from a commit
git archive --format=zip --prefix=cetech-shop-accounts/ -o /tmp/cetech-shop-accounts-0.1.1.zip HEAD:shop-accounts \
  cetech-shop-accounts.php uninstall.php src README.md
vendor/bin/phpunit --testsuite Shop-Accounts
# on a throwaway shop only, because it deletes accounts
wp eval-file scripts/shop-accounts/check.php --use-include --user=1
```

**Tried on a throwaway shop** (WordPress 7.2, WooCommerce 11.4.1, Storefront, 2 January 2027): every row of the table above, a failed email, an account with a second role, an order opened during the warning, and the notices in a browser at phone width.

**Tried on the CETECH staging shop** with 0.1.0 (WoodMart, 2 January 2027): warning and deletion of a test customer, and the notice on the account pages at 390 and 1366 pixels.

**Not tried:** 0.1.1 with WoodMart, a first sign-in through AccessLobby, real email, and the block themes. The texts are in English only.
