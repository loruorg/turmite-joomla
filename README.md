# Turmite for HikaShop and VirtueMart

Take Bitcoin, Monero, USDT, USDC and other coins in your Joomla shop through your own [Turmite](https://turmite.com) server. Turmite is a free, open source crypto payment gateway that you host yourself.

The customer selects "Crypto" at checkout and pays on the invoice page of your server. Turmite sends signed payment updates (IPN) to the shop, and the plugin changes the order status.

The plugins hold no keys and no funds. They send requests only to your Turmite server, and they have no tracking.

## Requirements

- HikaShop 6 on Joomla 5.4 or 6, or VirtueMart 4.8 on Joomla 5.4
- PHP 8.1 or later
- A Turmite server, an API key and the IPN secret of a Turmite project

## Install

1. Download `pkg_turmite.zip` from the [latest release](https://github.com/loruorg/turmite-joomla/releases).
2. In the Joomla administration, open System > Install > Extensions, and upload the zip. It installs one payment plugin for each shop and turns them on.
3. Add the payment method:
   - HikaShop: Components > HikaShop > System > Payment methods > New > Turmite Crypto Payments for HikaShop
   - VirtueMart: Components > VirtueMart > Payment Methods > New. Select "Turmite Crypto Payments for VirtueMart", save, and open the Configuration tab
4. Fill in the settings and publish the payment method.

## Settings

| Setting | Value |
|---|---|
| Turmite URL | The site URL of your Turmite server, for example `https://pay.example.com`. It can have a path |
| API key | An API key of your project. It starts with `tm_` |
| IPN secret | The IPN secret of the same project |
| Order statuses | The status of an order that is paid, on hold, expired or refunded |

The name and the text at checkout are the name and the description of the payment method. Customers see it when the URL, the key and the secret are set.

## Order status

These are the defaults. You can select other statuses in the payment method.

| Turmite status | HikaShop | VirtueMart |
|---|---|---|
| Order placed, no payment yet | Created | Pending |
| `waiting`, `confirming`, `confirmed` | No change | No change |
| `partially_paid` | Pending | Pending, with a note |
| `finished` | Confirmed | Confirmed |
| `expired` | Cancelled | Cancelled |
| `refunded` | Refunded | Refunded |

A payment that does not agree with the order (amount, currency or invoice) puts the order on hold. The history of the order has each payment update.

The [documentation](https://turmite.com/docs/joomla/) has the details and help for problems.

## Test

Connect the shop to a Turmite server with `TURMITE_MODE=testnet` and pay an order with testnet coins. To run the tests of the plugins, see [AGENTS.md](AGENTS.md).

## License

[GNU GPL v2 or later](LICENSE). The source of the server is in [loruorg/turmite](https://github.com/loruorg/turmite).
