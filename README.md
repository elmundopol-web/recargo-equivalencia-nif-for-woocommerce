# Fiskalyn – Recargo de Equivalencia y NIF/CIF for WooCommerce

Free WooCommerce plugin for Spanish B2B stores:

- Applies **Recargo de Equivalencia** (5.2 % on the 21 % VAT rate) to retail customers by role or per user, only in Peninsular Spain and the Balearic Islands (Canary Islands, Ceuta and Melilla are excluded automatically).
- Validates Spanish **NIF, NIE and CIF** tax IDs algorithmically at checkout and blocks Recargo de Equivalencia for corporate CIFs (Art. 149 LIVA).
- Works with both the **Checkout Block** and the classic checkout, and stores order data through the HPOS-compatible `WC_Order` API.

The plugin lives in [`fiskalyn-recargo-equivalencia-for-woocommerce/`](fiskalyn-recargo-equivalencia-for-woocommerce/). See its [`readme.txt`](fiskalyn-recargo-equivalencia-for-woocommerce/readme.txt) for full details.

## Requirements

- WordPress 6.2+ (tested up to 7.1)
- WooCommerce 8.0+ (tested up to 11.3)
- PHP 7.4+

## Installation

Download this repository as a ZIP, or copy the `fiskalyn-recargo-equivalencia-for-woocommerce` folder to `wp-content/plugins/`, then activate it and go to **WooCommerce → Fiscalidad España**.

## Pro add-on

Live fiscal regime selector in the Checkout Block, multi-rate Recargo de Equivalencia (21/10/4 %), IRPF withholding and PDF invoice integration are available in the separate Pro add-on: <https://payhip.com/b/qKVUM>.

## Disclaimer

This plugin is a technical tool to help configure taxes in WooCommerce. It is not tax or legal advice: each store must validate its tax setup with its own advisor.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
