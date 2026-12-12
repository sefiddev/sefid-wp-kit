# Sefid WP Kit

The WordPress and WooCommerce plugin for [Sefid](https://sefid.dev), the AI chat assistant: an on-page chat widget, product sync for in-chat search, order tracking, and the live store for WooCommerce shops, spoken in [DCP](https://github.com/sefiddev/dcp) (the Duplex Commerce Protocol).

افزونه‌ی وردپرس و ووکامرس سفید.

## Install

1. Download this repository as a ZIP (or the latest release) and upload it in WordPress under Plugins › Add New › Upload.
2. Activate «Sefid WP Kit».
3. Paste the public key and secret key from your Sefid panel and save.

Updates reach your site from Sefid itself, like any WordPress plugin update. Full description, requirements and changelog: [`readme.txt`](readme.txt).

## The live store (DCP)

Your shop publishes a signed document at `/.well-known/open-action.json` and answers Sefid, and any agent you trust, with 16 tools over WooCommerce's own data:

| Tools | What they do |
|---|---|
| `products.search`, `products.get` (up to 20 at once), `products.related` | the catalog; a substitute for a product out of stock, cross-sells, similar |
| `cart.get`, `cart.add`, `cart.remove`, `cart.clear`, `cart.coupons` | the customer's own WooCommerce cart, with coupons checked by WooCommerce |
| `addresses.form`, `addresses.list`, `addresses.add` | your address form (your countries and states as lists) and the customer's saved addresses |
| `delivery.options`, `checkout.quote`, `checkout.start` | your shipping methods with their cost; a quote WooCommerce builds as a draft order and your shop signs; the order on exactly those terms, with your own payment page |
| `orders.mine` | the customer's orders, with typed totals, parcels and refunds |
| `signin.revoke` | the customer cuts an agent off at your shop |

## Security

- **Sealed, post-quantum.** Every message between your shop and an agent is encrypted and authenticated beyond TLS, with a hybrid X25519 + ML-KEM-768 handshake and Ed25519 + ML-DSA-65 signatures. Your keys stay on your server; the agent's key is pinned on first contact, and a change of key is taken only when the old key vouches for it.
- **Nothing kept per agent.** An agent carries its session as a sealed ticket; the ticket keys are random, one per hour, and erased after two days. Reads are not remembered; orders and new addresses run once, even when retried, and only with an idempotency key.
- **The customer decides.** An agent acts only for a customer signed in at your shop, may be limited to reading orders, and can be cut off. No card or payment detail ever passes through an agent: the customer pays on your own checkout page.
- **Light.** On a one-vCPU WooCommerce host, a day of a million agent operations costs 16.6 CPU hours with DCP ([measured](https://github.com/sefiddev/dcp#lightness-on-a-cheap-woocommerce-host)).
- Product sync to Sefid is signed with HMAC-SHA256; the secret key never reaches the browser. All outbound calls are non-blocking, with a circuit breaker. Uninstalling removes every option and key the plugin made.

Not on WordPress? Any store can speak DCP with the Go, TypeScript or PHP SDK: [sefiddev/dcp](https://github.com/sefiddev/dcp).

## License

GPLv2 or later, like WordPress itself.
