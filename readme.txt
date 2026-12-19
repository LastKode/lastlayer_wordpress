=== LastLayer AI — Live 3D Avatar & Chat for WooCommerce ===
Contributors: lastlayer
Tags: ai, chatbot, woocommerce, live-avatar, rag
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Turn your WordPress content and WooCommerce catalog into a RAG Cognitive Layer with AI Sales & Support Chat and a Live 3D Talking Avatar.

== Description ==

**LastLayer AI** connects your WordPress website or WooCommerce store to LastLayer's ChromaDB RAG Cognitive Layers, giving visitors an instant **AI Sales & Customer Support Chat** and a **Live 3D Talking Avatar** with bidirectional switching (`Website Chat <-> Live 3D Avatar`).

= Key Features =

* **1-Click Account Connect or API Key**: Connect your site in seconds via 1-Click browser authorization or paste a LastLayer API key.
* **User-Controlled Content Sync (Quick-Mode RAG by Default)**: Choose which post types (`Pages`, `Posts`, `WooCommerce Products`, and custom post types) to index, exclude specific IDs, or toggle individual posts directly inside the WordPress editor.
* **Continuous Auto-Sync**: Automatically updates or removes RAG documents whenever a post, page, or WooCommerce product is published, edited, or deleted.
* **8 Default Stock 3D Avatars Included**: Launch a WebGL 3D Talking Avatar immediately with 8 built-in diverse stock hosts (4 male and 4 female voices & characters) or any custom 3D avatar from your LastLayer account.
* **Bidirectional Chat & Live Avatar Switching**: Visitors can start in Website Chat and click **Live Avatar** to speak face-to-face, or start in Live Avatar and switch to **Website Chat** to browse links and transcripts.
* **Deep WooCommerce Store Intelligence**:
  * Indexes product descriptions, categories, SKUs, pricing, sale prices, attributes, and size/color variations into ChromaDB RAG.
  * Attaches 5 signed live WooCommerce callback tools (`wc_search_products`, `wc_get_product_details`, `wc_lookup_order_status`, `wc_get_cart`, `wc_get_customer_orders`) so your AI assistant always quotes live inventory, real-time prices, live shopping cart items/totals, and verified customer order statuses.
  * Sends current product page context so shoppers can ask *"Does this come in Medium?"* right on any product page.

== External Services ==

This plugin connects to the **LastLayer Cloud Platform** (`https://sys.lastlayer.dev`) to index selected site content into your Cognitive Layer, synthesize AI chat and 3D avatar voice/lip-sync responses, and load the frontend widget (`https://sys.lastlayer.dev/widget.js`).

* **What data is sent and when**:
  1. During admin setup and content sync: your site URL, site title, and the public text/metadata of the WordPress posts, pages, and WooCommerce products you explicitly choose to sync are sent to `https://sys.lastlayer.dev/api/v1/integrations/wordpress/*`.
  2. When visitors open and interact with the enabled frontend widget: visitor messages, current page URL/title (and public WooCommerce product metadata on product pages), the visitor's WooCommerce session key (`wc_session_key`, used solely so the signed `wc_get_cart` callback tool can read that visitor's live shopping cart), and optional visitor contact email (if entered for support follow-up) are sent to `https://sys.lastlayer.dev`.
  3. When a logged-in user interacts with the widget (if enabled in settings): their display name, email, username, and WordPress user ID are sent so the signed `wc_get_customer_orders` callback tool can retrieve their own recent orders.
  3. When WooCommerce Live Tools are enabled and a visitor asks about live product availability or their order status: LastLayer makes a signed HTTPS request to your site's `/wp-json/lastlayer/v1/wc/*` REST endpoints.
* **Service Provider**: LastLayer (`https://lastlayer.dev`)
* **Terms of Service & Privacy Policy**: `https://lastlayer.dev/terms.html`

== Installation ==

1. Upload the `lastlayer-ai` folder to `/wp-content/plugins/`, or install the plugin ZIP through **Plugins -> Add New -> Upload Plugin**.
2. Activate **LastLayer AI** through the **Plugins** screen in WordPress.
3. Navigate to **LastLayer AI** in the WordPress admin sidebar.
4. Click **Connect with LastLayer (1-Click)** (or paste an API key), pick your **3D Talking Avatar** and **Sales / Support** role, select your content types, and click **Save Settings, Provision App & Sync Content to RAG**.

== Frequently Asked Questions ==

= Do I need to upload a photo to use the Live 3D Avatar? =
No. LastLayer AI includes 8 ready-to-use Default Stock 3D Avatars (4 male, 4 female across diverse backgrounds) with matched studio voices, and also supports custom 3D avatars created in your LastLayer account.

= Can visitors switch between text chat and the Live 3D Avatar? =
Yes. You can configure the widget to open in Chat first (with a 1-click switch to Live Avatar), open in Live Avatar first (with a 1-click switch to Website Chat), or run either mode standalone.

= How are WooCommerce customer orders protected? =
The live order status tool (`wc_lookup_order_status`) requires a secret-authenticated server-to-server request AND verifies in constant time that both the order number and the customer's exact billing email match before returning order status details.

== Changelog ==

= 1.0.0 =
* Initial release with 1-Click LastLayer Connect, Quick-Mode ChromaDB RAG sync, 8 Default Stock 3D Avatars, bidirectional Website Chat <-> Live 3D Avatar widget switching, and full WooCommerce live product & order status tools.
