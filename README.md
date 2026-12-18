# LastLayer AI — Live 3D Avatar & Chat for WordPress & WooCommerce

Official WordPress & WooCommerce plugin for **[LastLayer](https://lastlayer.dev)** (`https://sys.lastlayer.dev`).

Turn your WordPress pages, blog posts, documentation, and **WooCommerce** product catalog into an instant **Quick-Mode ChromaDB RAG Cognitive Layer**, and embed an **AI Sales & Customer Support Chat** + **Live 3D Talking Avatar** on your site in minutes.

---

## Features

- **1-Click Account Connect + Manual API Key**: Authorize your WordPress site directly with `https://sys.lastlayer.dev` via OAuth-style code exchange, or paste an `lls-live_...` API key.
- **User-Controlled Content Sync (Quick-Mode RAG Default)**:
  - Choose which post types (`Pages`, `Posts`, `Products`, and public Custom Post Types) to sync.
  - Exclude specific post IDs or toggle inclusion per post/page/product in the WordPress editor sidebar.
  - **Continuous Live Auto-Sync** on `save_post`, `wp_trash_post`, `before_delete_post`, and `woocommerce_update_product`.
- **8 Default Stock 3D Avatars Out of the Box**:
  - Includes 4 Male and 4 Female diverse 3D WebGL talking hosts (**Clara, Ethan, Priya, Mateo, Mei, Kenji, Amara, Malik**) with real-time 52-channel ARKit lip-sync and studio US English voices — plus full support for custom 3D avatars from your LastLayer account.
- **Bidirectional `Website Chat <-> Live 3D Avatar` Switching**:
  - Open in Website Chat (with a **Live Avatar** switcher), open in Live 3D Avatar (with a **Website Chat** switcher), or run either mode standalone.
- **Full WooCommerce Store Intelligence**:
  - Rich product catalog RAG indexing (pricing, sale prices, SKUs, categories, attributes, and size/color variations).
  - 3 signed live store REST tools (`wc_search_products`, `wc_get_product_details`, and `wc_lookup_order_status` verified by both Order Number + Billing Email).
  - Automatic product-page context awareness (`window.LastLayerPageContext`) so visitors can ask *"Is this available in Medium?"* on any product page.
- **Shortcodes**:
  - `[lastlayer_avatar_button label="Talk to Live 3D Product Advisor"]`
  - `[lastlayer_chat_button label="Ask Customer Support"]`

---

## Installation

1. Download or build `lastlayer-ai.zip` (or clone this repository into `wp-content/plugins/lastlayer-ai`).
2. Activate **LastLayer AI** in **WordPress Admin -> Plugins**.
3. Open **LastLayer AI** in the WordPress Admin menu, connect your LastLayer account, select your 3D Avatar & content types, and click **Save Settings, Provision App & Sync Content to RAG**.

---

## License

Released under the **GNU General Public License v2.0 or later (`GPL-2.0-or-later`)**. See `https://www.gnu.org/licenses/old-licenses/gpl-2.0.html`.
