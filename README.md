# Lista Inteligente Plugin

Compares a store's prices with the supermarkets of its province in Argentina
(official price program Precios Claros / SEPA) and lets the store publish them in
[Lista Inteligente](https://www.listainteligente.com.ar), a free price-comparison app.

## What it adds

- **Lista Inteligente** in the top menu and in Office: a page that explains what is sent, asks for
  consent once, and has a **Compare with supermarkets** button. It opens the
  comparison in a new tab (no sign-up needed). Publishing is a separate, opt-in step
  on that page.
- **Automatic updates** (optional, off by default, in the plugin settings): on
  `item_saved` and `item_deleted` the items are only queued (one small insert), so
  saving never waits for the network. A timer in the browser sends the queue in
  the background, at most once per minute; after a failure it waits 5 minutes and
  nothing is lost. The server ignores updates until the store has published at
  least once. The plugin page shows what is waiting and the last error.

## Data sent

Only **barcode, item name, final retail price and OSPOS item id** of active items,
with or without a barcode (if Tax Included is off, the item's taxes are added, as at
checkout), and barcode, name and item id of deleted items. Never costs, stock, customers
or sales. Data is sent only to `https://compra-inteligente.duckdns.org` (fixed in
`Libraries/Envio.php`), and only after explicit consent.

## Requirements

- OSPOS configured for Argentina: currency **ARS** or an `America/Argentina/*`
  timezone (Office → Configuration → Localization). Otherwise the page shows a
  notice and nothing is sent.

## Installation

1. Copy the `ListaInteligentePlugin` folder into `app/Plugins/`.
2. Enable it in the Plugins menu.
3. Open **Lista Inteligente** in the top menu or in Office.

## Uninstalling

Disable, then Uninstall in the Plugins menu (removes its settings, menu entry and
its queue table `listainteligente_cola`), and delete the folder.

Support: listacomprarinteligente@gmail.com (not the opensourcepos project).
