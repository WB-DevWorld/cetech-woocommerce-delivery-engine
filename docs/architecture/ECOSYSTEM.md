# The systems around the plugin

Where the plugin stands among the other systems, who owns which fact, and what happens to an order across them. Read from the public repositories on 31 December 2026. Company relations, prices between companies, servers and people are not on this page, on purpose.

## Who does what

| System | Repository | Does | Never does |
| --- | --- | --- | --- |
| Delivery Engine | this one | Delivery and pickup choices, prices, dates and shipment records in WooCommerce | Payments, product prices, stock |
| Manual MoMo | [manual-momo/](../../manual-momo/README.md) | A payment method that staff confirm | Decide by itself that money came |
| Delivery HQ | [hq/](../../hq/README.md) | Later: one home for delivery prices for all shops | Installed nowhere yet |
| ERPNext set-up | [CETECH-ERPNext](https://github.com/WB-DevWorld/CETECH-ERPNext) | Stock, buying, sales orders, books; decisions between systems | Decide delivery prices |
| Product system (PIM) | [cetech_pim](https://github.com/WB-DevWorld/cetech_pim) | Product facts, pictures, approval | Talk to a shop directly |
| Commerce Bridge | [cetech_commerce_bridge](https://github.com/WB-DevWorld/cetech_commerce_bridge) | Moves products, prices, stock and orders between ERPNext and the shops | Invent a delivery price |
| Medusa | [CETECH_Medusa](https://github.com/WB-DevWorld/CETECH_Medusa) | Catalogue, basket, checkout and payment of the newer shops | Use this plugin |
| Matlao | [ContentDomains](https://github.com/WB-DevWorld/ContentDomains) | A shop front on Medusa, with bookings | |
| New CETECH shop | [Complicated-Storefront](https://github.com/WB-DevWorld/Complicated-Storefront) | A shop front on Medusa, with a store dashboard | |
| AccessLobby | [AccessLobby](https://github.com/WB-DevWorld/AccessLobby) | Sign-in for the apps | |
| DonLoft | [DonLoft](https://github.com/WB-DevWorld/DonLoft) | Files | |
| Data platform | [DataPlane](https://github.com/WB-DevWorld/DataPlane) | Sales and search figures | Change a source |

Shops on WooCommerce use this plugin. Shops on Medusa use Medusa's own flat delivery choices until Delivery HQ exists.

```mermaid
flowchart LR
  P[PIM and ERPNext] --- B[Commerce Bridge]
  B <-->|products, stock, orders| M[Medusa]
  M --- F[Matlao and new CETECH shop]
  B <-.->|orders, status; products and stock optional| W[WooCommerce shops]
  W --- D[Delivery Engine]
  D -.-> H[Delivery HQ, later]
  H -.-> M
```

Solid lines are built and in use at least on staging. Dotted lines are optional, switched per shop, or planned.

## Who owns which fact

| Fact | Owner | Our part |
| --- | --- | --- |
| Product words, pictures, codes, weight and size | PIM, for connected shops. Otherwise WooCommerce | Read weight and size |
| Stock and product prices | ERPNext, for connected shops. Otherwise WooCommerce | None |
| Order as the customer placed it | WooCommerce or Medusa | Keep a copy of the delivery promise on it |
| Whether an order is paid | Payment provider, or the person who checked | Never decide it |
| Delivery areas, prices, options, dates on WooCommerce | **Delivery Engine** | Own |
| The same on Medusa | Medusa's settings, later Delivery HQ | Keep both in step by hand until then |
| Holidays and cut-offs | The shop, or its company when the shop [follows it](../operations/COMPANY_DAYS.md) | Own list, works without ERPNext |
| Shipment and pickup status on WooCommerce | **Delivery Engine** | Own. The Bridge may write by the [API](../api/README.md) |
| Accounts and invoices | ERPNext | None |
| Place names | [cetech-open-places](https://github.com/WB-DevWorld/cetech-open-places) and GeoNames | Import |

The plugin must work with WooCommerce alone. Everything else here is optional for it.

## One order, from choice to books

| Step | System | Handed on |
| --- | --- | --- |
| Place, choice, price and day | Delivery Engine | A choice on the cart line |
| Checkout: address must fit the chosen place, changed price or date is confirmed | Delivery Engine in WooCommerce | An order with a frozen delivery record |
| Payment | Payment plugin | Processing, or On hold until staff confirm |
| Shipment record | Delivery Engine | Parcel or pickup for staff |
| Reading the order | Commerce Bridge, if connected | Draft sales order that a person submits |
| Packing, sending, collecting | Staff, in WooCommerce or through ERPNext | Status by screen or API |
| Return | Delivery Engine record; refund by a person in WooCommerce | Credit note in ERPNext |

If the Bridge is down, the shop still sells, and the orders wait to be read.

## Connections

What is proven for each connection of the plugin is on [Integrations](INTEGRATIONS.md). For the connections of ERPNext and the Bridge, with trigger, retries, alerts and state, use their [connection register](https://github.com/WB-DevWorld/CETECH-ERPNext/blob/main/docs/CONNECTIONS.md). Don't copy it here.

Other teams' decision lists: [ERPNext](https://github.com/WB-DevWorld/CETECH-ERPNext/blob/main/docs/adr/README.md) (0001 to 0015 are decided; read there which later ones are only proposed), [PIM](https://github.com/WB-DevWorld/cetech_pim/blob/main/docs/DECISIONS.md), [Medusa](https://github.com/WB-DevWorld/CETECH_Medusa/blob/main/docs/handover/DECISION-REGISTER.md), [new CETECH shop](https://github.com/WB-DevWorld/Complicated-Storefront/blob/main/docs/decisions/README.md).

## Known differences between intention and reality

- Delivery rules have two homes, this plugin and Medusa. A price that changes must be changed in both.
- Choosing a product's delivery settings works on screen and by CSV, not by API. The API only reads them.
- "Free if paid before a time" is checked by the time of the order ([decision 30](../knowledge/TECHNICAL_DECISIONS.md)).
