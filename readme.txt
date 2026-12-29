=== TranslateSense – AI Translation for Polylang ===
Contributors: dragwyb, aniketji007, alkesh7
Tags: translation, polylang, multilingual, ai translation, automatic translation
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

All-in-one AI translation for Polylang. Translate posts, products, taxonomies, media, custom fields, plugin and theme strings, and menus.

== Description ==

TranslateSense is an all-in-one AI translation plugin for Polylang. Translate your WordPress website from one place instead of relying on separate plugins for page content, WooCommerce products, plugin and theme strings, and menu synchronization.

Translate posts, pages, WooCommerce products, custom post types, taxonomy terms, media, custom fields, and supported plugin and theme strings into multiple languages. Use individual editor translation or bulk translation to process large sets of blog posts and products in the background.

Choose from multiple AI translation options, including OpenAI, Google Gemini, DeepSeek, Google Translate, Claude (Anthropic), and supported browser-based AI. Claude is integrated through WordPress AI Connectors and requires WordPress 7.0 or later.

Translate content directly in Gutenberg, Elementor, or the Classic Editor. Review and edit translated strings before applying them. Large bulk jobs are processed in the background. Failed translations are automatically retried up to five times, and you can manually retry items that remain unsuccessful.

Translate WooCommerce product titles, slugs, descriptions, attributes, variations, purchase notes, downloadable file names, featured images, and galleries. Keep supported upsells, cross-sells, and grouped product relationships synchronized between translated products.

Discover and register plugin and theme strings for Polylang String Translation. Translate registered strings on the frontend and in the WordPress admin area using separate controls. You can also synchronize translated WordPress menus and menu items across languages.

TranslateSense brings your main WordPress translation workflows together in one plugin, while Polylang continues to manage your languages and translated content relationships.

== Resources ==

📖 [Documentation](https://docs.dragwyb.com/ai-automatic-translation-addon-for-polylang/?utm_source=wpplugin&utm_medium=readme&utm_campaign=translatesense) | ✨ [TranslateSense](https://dragwyb.com/product/ai-automatic-translation-addon-for-polylang/?utm_source=wpplugin&utm_medium=readme&utm_campaign=translatesense)

== ✨ Features ==

* 🌍 **All-in-One WordPress Translation:** Translate website content, WooCommerce products, taxonomies, media, custom fields, plugin and theme strings, and menus from one plugin.
* 🤖 **Multiple AI Translation Providers:** Choose from OpenAI, Google Gemini, DeepSeek, Google Translate, Claude (Anthropic), and supported browser-based AI. Claude is available through WordPress AI Connectors on WordPress 7.0+.
* 📚 **Bulk Translation:** Select multiple posts, pages, custom post types, WooCommerce products, media items, or taxonomy terms and translate them into one or more languages.
* ⚙️ **Background Bulk Translation:** Process large blog and product translation batches in the background, with progress tracking.
* 🔄 **Automatic Retry and Manual Recovery:** Automatically retry failed translation jobs up to five times. Manually retry failed items when the automatic retry limit is reached.
* 🔎 **Polylang String Translation:** Discover and register plugin and theme strings, then translate registered strings with AI.
* 🖥️ **Frontend and Admin String Translation:** Translate registered plugin and theme strings on the frontend and WordPress admin area, with separate settings.
* 🔗 **Automatic Menu Synchronization:** Synchronize translated WordPress menus and menu items across Polylang languages.
* 🛒 **WooCommerce Product Translation:** Translate product titles, slugs, descriptions, short descriptions, global and product attributes, variations, purchase notes, and downloadable file names.
* 🔄 **WooCommerce Product Synchronization:** Keep supported upsells, cross-sells, and grouped product relationships connected between translated products.
* 🖼️ **WooCommerce Image Translation:** Translate supported product featured images and gallery images as part of product translation workflows.
* 🗂️ **Media Library Translation:** Select and bulk translate supported media items into target languages.
* 🏷️ **Automatic Taxonomy Translation:** Translate categories, tags, and supported custom taxonomy terms, including terms linked to translated posts and products.
* ✏️ **Supported Editors:** Translate content in Gutenberg, Elementor, and the Classic Editor while preserving supported content structures.
* 🧩 **ACF and Custom Fields:** Translate supported Advanced Custom Fields, including Repeater, Flexible Content, Group, and supported relationship and media fields.
* 📈 **SEO Translation:** Translate supported SEO titles, meta descriptions, and metadata from Yoast SEO, Rank Math, and SEOPress.
* 🔗 **Internal Link Translation:** Update supported internal links and media references to their available translated versions.
* 🧠 **Translation Memory:** Reuse saved translations to reduce repeated AI requests and help maintain translation consistency.
* 🔄 **Re-Translation (Pro):** Detect updated source content and show the Re-Translate button in Free. Re-Translation is available in Pro.

The availability of individual fields and integrations depends on the active plugins, configured fields, provider capabilities, and supported translation mappings.

== 🤖 AI Translation Providers ==

TranslateSense supports these translation options:

* **OpenAI**
* **Google Gemini**
* **DeepSeek**
* **Google Translate**
* **Built-in Browser AI** (supported Google Chrome and Microsoft Edge browsers)
* **Claude (Anthropic)** (available through WordPress AI Connectors on WordPress 7.0+)

OpenAI, Gemini, and DeepSeek require the API credentials specified by their providers. Claude (Anthropic) is accessed through WordPress AI Connectors and requires WordPress 7.0 or later with a compatible connector configured. Provider availability and usage limits are determined by each provider.

== 🧩 Supported Editors and Integrations ==

= Gutenberg =

* Supports WordPress Core blocks and supported third-party blocks.
* Includes preconfigured rules for supported blocks and integrations, with fallback extraction for supported unmapped block content.
* Supports nested blocks and their translatable content, including relevant block attributes.

= Elementor =

* Supports Elementor core widgets and supported widget content.
* Supports nested widgets, repeater content, and supported Elementor controls.
* Includes cross-editor protection to help avoid unintended changes to content from other editors.

= Classic Editor =

* Supports post titles, slugs, excerpts, and content.
* Extracts supported HTML content and accessibility or interface attributes while preserving markup.

= Advanced Custom Fields (ACF) =

Supports common ACF fields, including text, WYSIWYG, repeater, flexible content, group, relationship, and media fields where supported.

= SEO Plugins =

Translate supported SEO metadata from:

* Yoast SEO
* Rank Math
* SEOPress

= WooCommerce =

Translate supported WooCommerce product data, including:

* Product titles, slugs, descriptions, and short descriptions.
* Product attributes, including global product attributes.
* Product variations and supported variation content.
* Purchase notes and downloadable file names.
* Featured images and product gallery images.
* Upsells, cross-sells, and grouped product relationships.

Media and product relationship synchronization depends on the related content being available and supported by the connected translation setup.

== 🛠️ Translation Tools ==

= Bulk Translation =

1. Open a supported Posts, Pages, Custom Post Types, WooCommerce Products, or Taxonomy list in WordPress.
2. Select the items you want to translate and click **Bulk Translate**.
3. Choose one or more target languages and your preferred translation provider.
4. Start translation and follow the progress from the progress window. Supported large batches continue processing in the background.
5. Review failed items and use the retry option if a translation still needs attention.

TranslateSense automatically retries failed jobs up to five times. You can manually retry failed items after the automatic retry limit is reached. Existing translations and the configured publishing workflow are taken into account.

= Page Editor Translation =

1. Open a post or page in Gutenberg, Elementor, or the Classic Editor.
2. Click on Auto Translate button in editor.
3. Choose the target language and provider.
4. Review, search, and edit the translated content.
5. Apply the translation, then save the post in your editor.

Applying a translation does not automatically save the post.

= Polylang String Translation =

Use TranslateSense to find and translate strings used by supported plugins and themes.

1. Open the Polylang Strings page in WordPress.
2. Click on **Discovery Strings** Button Choose the plugin or theme you want to scan.
3. Start string discovery to find available translatable strings.
4. Review the discovered strings and select the strings you want to make available in Polylang.
5. Register the selected strings with Polylang.
6. Use the TranslateSense string translation option by clicking on **Translate Strings** button to choose target languages and a translation provider, then translate the registered strings.

You can work with all registered strings or focus on strings that are missing translations. String discovery finds strings that supported plugins and themes have made available for translation.

= Frontend and Admin String Translation Settings =

Configure frontend and WordPress admin string translation separately in TranslateSense settings. Enable the areas where you want registered plugin and theme strings to be translated automatically. You can also enable or disable string scanning and string translation independently.

= Menu Synchronization =

1. Open TranslateSense settings.
2. Find the Menu Synchronization option.
3. Enable it to synchronize supported menus and menu items between Polylang languages, or disable it if you prefer to manage translated menus manually.
4. Save your settings.

= Taxonomy Translation =

1. Open a supported category, tag, or custom taxonomy list in WordPress.
2. Select the terms you want to translate.
3. Click **Bulk Translate**, choose the target language and provider, and start translation.

TranslateSense can also translate supported taxonomy terms associated with posts and products during bulk translation.

= Media Translation =

1. Open the WordPress Media Library.
2. Select the supported media items you want to translate.
3. Choose the TranslateSense bulk translation option, target language, and provider.
4. Start translation and follow the progress.

Supported featured images and product gallery images can also be translated during bulk post and product translation.

= Translation Memory =

TranslateSense can reuse saved translations when matching source text is encountered again, helping maintain consistency and reduce repeated translation requests.

== ⚙️ Plugin Settings ==

Open TranslateSense settings to configure your translation workflow:

* **AI Provider:** Select your preferred provider and add the required API credentials or connect the supported provider. Claude (Anthropic) is available through WordPress AI Connectors on WordPress 7.0 or later.
* **Translation Context:** Set your preferred translation options and Translation Context Awareness.
* **Menu Synchronization:** Enable or disable automatic synchronization of supported menus and menu items across languages.
* **Plugin and Theme String Translation:** Configure string discovery and registration options, and choose whether registered strings should be translated automatically on the frontend, in the WordPress admin area, or both. These areas have separate controls.

Save your settings after making changes. Provider charges, quotas, and rate limits are determined by the selected provider.

== No Paid Upgrade Required ==

The features described in this readme are available without a paid TranslateSense upgrade. TranslateSense does not impose an artificial translation quota. External AI providers may charge for API usage and enforce their own quotas and rate limits. Browser-based translation depends on browser and device support.

== Screenshots ==

1. Automatic AI Translation for WordPress Pages
2. Bulk Translate Pages into Multiple Languages
3. Monitor Translation Progress in Real Time
4. Choose Your AI Translation Provider
5. Configure AI Providers and Translation Models
6. Customize Translation Context and AI Performance
7. Discover Static Strings in Plugins and Themes
8. Translate Plugin and Theme Strings with Polylang

== External Services ==

TranslateSense uses the following external services for translation and feedback:

- **OpenAI:** Post content is sent to OpenAI for translation. [Terms](https://openai.com/policies/terms-of-use/) | [Privacy](https://openai.com/policies/privacy-policy/)

- **Google Gemini:** Post content is sent to Google for translation. [Terms](https://ai.google.dev/gemini-api/terms) | [Privacy](https://policies.google.com/privacy)

- **DeepSeek:** Post content is sent to DeepSeek for translation. [Terms](https://www.deepseek.com/) | [Privacy](https://www.deepseek.com/)

- **Google Translate:** Post content is sent to Google for translation. [Terms](https://policies.google.com/terms) | [Privacy](https://policies.google.com/privacy)

- **Claude (Anthropic):** Post content is sent to Anthropic through WordPress AI Connectors. Requires WordPress 7.0+ and a compatible connector. [Terms](https://www.anthropic.com/legal/consumer-terms) | [Privacy](https://www.anthropic.com/legal/privacy)

- **Browser AI:** Uses the browser's built-in AI for translation without sending content to external services.

- **Dragwyb Feedback Service:** Feedback submitted through the plugin is sent to [Dragwyb](https://feedback.dragwyb.com). [Privacy Policy](https://dragwyb.com/privacy-policy/?utm_source=wpplugin&utm_medium=readme&utm_campaign=translatesense) | [Terms](https://dragwyb.com/terms/?utm_source=wpplugin&utm_medium=readme&utm_campaign=translatesense)

== Installation ==

1. If Polylang is not already installed, go to **Plugins → Add New Plugin**, search for **Polylang**, then install and activate it.
2. Install **TranslateSense** from **Plugins → Add New Plugin**.
3. Activate TranslateSense from the Plugins page.
4. Go to **TranslateSense → Settings** and select your preferred AI translation provider.
5. Add and validate the required API credentials, if needed.
6. Configure your translation settings and start translating your website.

**Manual Installation:** Download TranslateSense, upload the `translatesense` folder to `/wp-content/plugins/`, and activate it from the WordPress Plugins page.

== Frequently Asked Questions ==

= Do I need separate plugins to translate pages, products, strings, and menus? =

No. TranslateSense brings supported WordPress content translation, WooCommerce product translation, taxonomy and media translation, plugin and theme string translation, and menu synchronization together in one plugin. Polylang is still required for language management and translated content relationships.

= Does TranslateSense require Polylang? =

Yes. TranslateSense is an addon for Polylang and requires Polylang to manage languages and translated content.

= Which AI providers does TranslateSense support? =

TranslateSense supports OpenAI, Google Gemini, DeepSeek, Google Translate, Claude (Anthropic), and built-in browser AI in compatible Google Chrome and Microsoft Edge browsers. Claude is accessed through WordPress AI Connectors and requires WordPress 7.0 or later.

= How do I use Claude (Anthropic) with TranslateSense? =

Claude is available through WordPress AI Connectors and requires WordPress 7.0 or later, with a compatible connector configured.

= Are translations free? =

TranslateSense does not impose an artificial translation quota or require a paid upgrade for the features described here. External providers may charge for API usage and apply their own quotas and rate limits. Browser-based translation depends on browser and device support.

= How do I configure an AI provider? =

Open TranslateSense settings and select your preferred provider. Enter and validate the required credentials for providers such as OpenAI, Google Gemini, or DeepSeek. Claude is available through a compatible WordPress AI Connector on WordPress 7.0 or later. Browser-based AI uses your supported browser and does not require those API keys.

= Which WordPress content types can I translate? =

TranslateSense supports posts, pages, supported custom post types, WooCommerce products, taxonomy terms, supported media, and configured custom fields. Available content types depend on Polylang and the active integrations.

= Can I bulk translate large blogs and WooCommerce stores? =

Yes. Select multiple supported posts, pages, custom post types, products, or taxonomy terms and choose one or more target languages. Supported bulk jobs run in the background, so you can monitor progress while larger batches are processed.

= What happens when a translation job fails? =

TranslateSense automatically retries failed jobs up to five times. If an item still fails after the automatic retry limit, you can manually trigger another attempt for that failed item.

= Does TranslateSense translate WooCommerce products? =

Yes. It supports product slugs, titles, descriptions, short descriptions, attributes, variations, purchase notes, downloadable file names, featured images, and gallery images where supported.

= Does TranslateSense synchronize WooCommerce product relationships? =

TranslateSense can keep supported upsells, cross-sells, and grouped product relationships connected between translated products.

= How do I enable menu synchronization? =

Open TranslateSense settings, find Menu Synchronization, enable or disable it according to your needs, and save your settings. When enabled, supported menus and menu items are synchronized across Polylang languages.

= How do I discover and register plugin and theme strings? =

Open the Polylang Strings page and choose the plugin or theme you want to scan. Start string discovery, review the results, select the strings you want to use, and register them with Polylang. You can then translate the registered strings using TranslateSense.

= How do I configure frontend and admin string translation? =

Open TranslateSense settings and find the plugin and theme string translation options. Enable frontend translation, admin translation, or both. These settings are separate, so you can choose where registered strings should be translated. You can also control string discovery and translation from the available settings.

= Which editors are supported? =

TranslateSense supports Gutenberg, Elementor, and the Classic Editor. It also supports configured ACF fields and supported SEO integrations.

= Does TranslateSense support Advanced Custom Fields (ACF)? =

Yes. TranslateSense supports configured ACF fields, including Repeater, Flexible Content, and Group fields, along with supported relationship and media ID mapping.

= Which SEO plugins are supported? =

TranslateSense supports translation of configured SEO metadata from Yoast SEO, Rank Math, and SEOPress.

= Can I review translations before publishing? =

Yes. Page Editor Translation lets you review and edit translated strings before applying them to your content. Applying translations does not automatically save the post; save it in the editor. Bulk Translation follows the publishing workflow configured in the plugin settings.

= Does browser-based AI work when I close the tab? =

No. Browser-based translation requires the relevant browser tab to remain open while the translation is running.

= How does Translation Memory work? =

TranslateSense saves translated strings and package mappings in your WordPress database. When the same source text is encountered again, it can reuse a saved translation instead of sending another request to the AI provider.

== Special Thanks ==

Special thanks to the team behind [Polylang](https://wordpress.org/plugins/polylang/) for creating and maintaining a great multilingual foundation for WordPress.

== Source Code and Contributions ==

TranslateSense is open source under the GPLv2 or later license. Explore the source code, report issues, or contribute on GitHub:
[GitHub Repository](https://github.com/Dragwyb/translatesense)

== Changelog ==

= Version : 1.2.0 =
* **New:** Added Google Translate support to page, bulk, and string translation workflows.
* **New:** Added DeepSeek as an AI translation provider.
* **New:** Added Claude (Anthropic) support through WordPress AI Connectors on WordPress 7.0+.
* **New:** Added automatic synchronization of supported Polylang menus and menu items across languages.
* **New:** Added Polylang String Translation to discover, review, register, and translate supported plugin and theme strings.
* **New:** Added separate settings for translating registered strings on the website frontend and in the WordPress admin area.
* **New:** Detect updated content and show the Re-Translate button in Free. Re-Translation works in Pro.
* **Fixed:** Google Translate handling when the source and target languages are the same.
* **Fixed:** Issues with detecting and updating strings that were already translated.
* **Fixed:** Duplicate items in bulk translation and handling of posts or taxonomy terms deleted during processing.
* **Fixed:** Content extraction and translation update issues affecting supported editors and custom fields.
* **Fixed:** Media and internal link replacement issues, including incorrect image size references and encoded URLs.
* **Improved:** Background bulk translation reliability, including recovery of interrupted jobs and handling of failed items.
* **Improved:** Automatic retry handling for provider errors and rate limits, with manual retry available for items that remain unsuccessful.
* **Improved:** Translation progress, provider selection, review, and cancellation workflows.
* **Improved:** Translation support for complex Gutenberg blocks, Elementor widgets, and supported ACF fields.
* **Improved:** Dashboard, provider cards, navigation, translation modals, and overall admin experience.
* **Improved:** Security checks for translation requests, permissions, and supported provider access.
* **Improved:** Compatibility with newer WordPress and PHP versions.

= Version :  1.0.1 =
* **New:** Added a Translation Context Awareness setting and removed the Prompt Customization setting.
* **New:** Added confirmation alerts when clicking outside a modal or its overlay, helping prevent accidental modal closures.
* **Fixed:** An issue with translated post slugs containing encoded characters.
* **Fixed:** An issue affecting bulk translation of WYSIWYG field content.
* **Fixed:** An issue where WooCommerce product variation downloadable file names were not translated.
* **Fixed:** An issue where HTML content inside `code` tags was translated when using browser-based translation providers.
* **Fixed:** An issue where shortcode content was not translated correctly. Only the content between shortcode opening and closing tags is now translated.
* **Fixed:** An issue where saved translation settings for supported content were incorrectly removed when updating another block's or widget's configuration.
* **Fixed:** An issue where the Bulk Translate button appeared on the Trash page.
* **Fixed:** An issue where `post_excerpt` was not translated in the Elementor editor.
* **Fixed:** JavaScript errors affecting Bulk Translation, Editor Translation, and the dashboard.
* **Fixed:** Security issues when processing saved content and metadata. (@alkesh7)
* **Fixed:** A PHP warning caused by accessing dynamic properties on `$feedback_data` in the feedback notice. (@shailu25)
* **Fixed:** A language handling issue affecting Traditional Chinese in browser-based AI translation. (@shailu25)
* **Improved:** Background processing for WooCommerce bulk translations.
* **Improved:** WooCommerce linked product deletion synchronization.
* **Improved:** TranslateSense dashboard loading and overall user experience.
* **Improved:** Bulk translation performance and processing.
* **Improved:** Error handling in Bulk Translation and Editor Translation.
* **Improved:** The styling of the Bulk Translation language and provider selection modal.
* **Improved:** The Feedback Notice interface.
* **Improved:** Elementor content handling.
* **Improved:** Code formatting and compatibility with WordPress coding standards. (@alkesh7)
* **Improved:** Internationalization by making admin, Bulk Translation modal, and Editor Translation modal strings translatable. (@alkesh7)
* **Other:** Removed unused code and optimized existing implementations.
* **Other:** Tested compatibility with WordPress 7.2.

= Complete Release History =
View changelogs for previous TranslateSense versions on our [Documentation Site](https://docs.dragwyb.com/translatesense-release-history/?utm_source=wpplugin&utm_medium=readme&utm_campaign=translatesense).
