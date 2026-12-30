# TranslateSense – AI Translation for Polylang

Translate your WordPress website with AI and Polylang. **TranslateSense** brings your main translation workflows together in one plugin. Translate posts, pages, custom post types, WooCommerce products, taxonomy terms, media, custom fields, plugin and theme strings, and menus into multiple languages.

Choose from OpenAI, Google Gemini, DeepSeek, Google Translate, Claude (Anthropic), and supported browser-based AI. Translate individual content in Gutenberg, Elementor, or Classic Editor, or process larger sets with background bulk translation. Review and edit translations before applying them, reuse saved translations with Translation Memory, and keep supported menus and product relationships synchronized across languages.

Polylang continues to manage your site languages and translated content relationships.

[Documentation](https://docs.dragwyb.com/ai-automatic-translation-addon-for-polylang/?utm_source=wpplugin&utm_medium=readme&utm_campaign=translatesense) | [TranslateSense](https://dragwyb.com/product/ai-automatic-translation-addon-for-polylang/?utm_source=wpplugin&utm_medium=readme&utm_campaign=translatesense)

---

## Table of Contents

- [Key Features](#key-features)
- [AI Providers](#ai-providers)
- [Supported Editors and Integrations](#supported-editors-and-integrations)
- [Translation Tools](#translation-tools)
  - [Bulk Translation](#bulk-translation)
  - [Page Editor Translation](#page-editor-translation)
  - [Polylang String Translation](#polylang-string-translation)
  - [Frontend and Admin String Translation](#frontend-and-admin-string-translation)
  - [Menu Synchronization](#menu-synchronization)
  - [Taxonomy Translation](#taxonomy-translation)
  - [Media Translation](#media-translation)
  - [Translation Memory](#translation-memory)
- [Plugin Settings](#plugin-settings)
- [Requirements](#requirements)
- [Installation](#installation)
- [Frequently Asked Questions](#frequently-asked-questions)
- [External Services](#external-services)
- [Special Thanks](#special-thanks)
- [Source Code and Contributions](#source-code-and-contributions)
- [License](#license)
- [Changelog](#changelog)

## Key Features

- **All-in-One WordPress Translation:** Translate website content, WooCommerce products, taxonomies, media, custom fields, plugin and theme strings, and menus from one plugin.
- **Multiple AI Translation Providers:** Choose OpenAI, Google Gemini, DeepSeek, Google Translate, Claude (Anthropic), or supported browser-based AI.
- **Bulk Translation:** Select multiple posts, pages, custom post types, WooCommerce products, media items, or taxonomy terms and translate them into one or more languages.
- **Background Bulk Translation:** Process supported large post and product translation batches in the background, with progress tracking and batch management.
- **Automatic Retry and Manual Recovery:** Automatically retry failed translation jobs up to five times, then manually retry items that remain unsuccessful.
- **Polylang String Translation:** Discover and register supported plugin and theme strings with Polylang, then translate registered strings using AI.
- **Frontend and Admin String Translation:** Configure automatic translation of registered plugin and theme strings separately for the website frontend and WordPress admin area.
- **Automatic Menu Synchronization:** Synchronize supported WordPress menus and menu items across Polylang languages.
- **WooCommerce Product Translation:** Translate product titles, slugs, descriptions, attributes, variations, purchase notes, downloadable file names, featured images, and galleries.
- **WooCommerce Product Synchronization:** Keep supported upsells, cross-sells, and grouped product relationships connected between translated products.
- **Media Library Translation:** Select and bulk translate supported media items into target languages.
- **Automatic Taxonomy Translation:** Translate categories, tags, and supported custom taxonomy terms, including terms linked to translated posts and products.
- **Supported Editors:** Translate content in Gutenberg, Elementor, and the Classic Editor while preserving supported content structures.
- **ACF and Custom Fields:** Translate supported Advanced Custom Fields, including Repeater, Flexible Content, Group, and supported relationship and media fields.
- **SEO Translation:** Translate supported SEO titles, meta descriptions, and metadata from Yoast SEO, Rank Math, and SEOPress.
- **Internal Link Translation:** Update supported internal links and media references to their available translated versions.
- **Translation Memory:** Reuse saved translations to reduce repeated AI requests and help maintain translation consistency.
- **XML Configuration:** Configure additional translation mappings for supported Gutenberg blocks, Elementor widgets, and custom fields.

The availability of individual fields and integrations depends on the active plugins, configured fields, provider capabilities, and supported translation mappings.

## AI Providers

TranslateSense supports the following translation options:

### OpenAI

- Connect using an OpenAI API key.
- Use OpenAI for page editor and supported bulk translation workflows.
- Provider models, usage limits, and charges are determined by OpenAI.

[OpenAI Terms](https://openai.com/policies/terms-of-use/) | [OpenAI Privacy](https://openai.com/policies/privacy-policy/)

### Google Gemini

- Connect using a Google Gemini API key.
- Use Gemini for page editor and supported bulk translation workflows.
- Provider models, usage limits, and charges are determined by Google.

[Google Gemini Terms](https://ai.google.dev/gemini-api/terms) | [Google Privacy](https://policies.google.com/privacy)

### DeepSeek

- Connect using a DeepSeek API key.
- Use DeepSeek in supported translation workflows.
- Provider usage limits and charges are determined by DeepSeek.

[DeepSeek](https://www.deepseek.com/)

### Google Translate

- Use the Google Translate integration in supported page, bulk, and string translation workflows.
- Text submitted for translation is processed by Google's translation service.
- Availability and usage are subject to Google's service terms.

[Google Terms](https://policies.google.com/terms) | [Google Privacy](https://policies.google.com/privacy)

### Claude (Anthropic)

- Available through WordPress AI Connectors.
- Requires WordPress 7.0 or later and a compatible connector configured on the site.
- Selected translation content is sent to Anthropic through the configured WordPress connector.

[Anthropic Terms](https://www.anthropic.com/legal/consumer-terms) | [Anthropic Privacy](https://www.anthropic.com/legal/privacy)

### Built-in Browser AI

- Uses supported browser-based AI capabilities in Google Chrome and Microsoft Edge.
- Does not require an external OpenAI or Gemini API key.
- Translation is performed using the browser's built-in AI capability.
- The active browser tab must remain open while a browser-based translation is running.

Browser AI availability depends on browser support, device capabilities, and the selected language pair.

## Supported Editors and Integrations

### Gutenberg (Block Editor)

- Supports WordPress Core blocks and supported third-party blocks.
- Includes preconfigured rules for supported blocks and integrations.
- Supports nested blocks and translatable content in supported block attributes.
- Includes fallback extraction for supported unmapped block content.

### Elementor

- Supports Elementor core widgets and supported widget content.
- Supports nested widgets, repeater content, and supported Elementor controls.
- Includes cross-editor protection to help avoid unintended changes to content from another editor.

### Classic Editor

- Supports post titles, slugs, excerpts, and content.
- Extracts supported HTML content and accessibility or interface attributes while preserving markup.

### Advanced Custom Fields (ACF)

Supports common ACF field types where configured and supported, including:

- Text and Textarea.
- WYSIWYG.
- Repeater.
- Flexible Content.
- Group.
- Supported Select, Checkbox, Radio, and Button Group fields.
- Supported relationship, post object, page link, image, file, gallery, and taxonomy fields with translated ID mapping where applicable.

### SEO Plugins

Translate supported SEO metadata from:

- Yoast SEO.
- Rank Math.
- SEOPress.

### WooCommerce

Translate supported WooCommerce product data, including:

- Product titles, slugs, descriptions, and short descriptions.
- Product attributes, including global product attributes.
- Product variations and supported variation content.
- Purchase notes and downloadable file names.
- Featured images and product gallery images.
- Upsells, cross-sells, and grouped product relationships.

Media and product relationship synchronization depends on the related content being available and supported by the connected translation setup.

### Polylang

TranslateSense works with Polylang for:

- Language management and translated content relationships.
- Translation of supported posts, pages, products, and taxonomy terms.
- Supported taxonomy and media translation workflows.
- Synchronization of supported menus and menu items.
- Registration and translation of supported plugin and theme strings through Polylang String Translation.

Additional Gutenberg block, Elementor widget, and custom field mappings can be configured through supported XML configuration.

## Translation Tools

### Bulk Translation

Translate multiple supported WordPress posts, pages, custom post types, WooCommerce products, media items, or taxonomy terms into one or more languages.

1. Open a supported WordPress admin list screen.
2. Select the items you want to translate and click **Bulk Translate**.
3. Choose one or more target languages and a translation provider.
4. Start translation and follow progress in the progress window.
5. Review failed, completed, skipped, and existing translation results. Retry failed items when needed.

Bulk Translation features:

- Select multiple supported content items.
- Choose one or more target languages.
- Select an available translation provider.
- Monitor translation progress.
- Review failed, completed, skipped, and existing translation results.
- Retry unsuccessful items.

#### Background Processing

Supported large post and product translation batches can continue processing in the background.

- Background job processing and progress tracking.
- Automatic retry of failed translation jobs up to five times.
- Manual retry for items that remain unsuccessful.
- Recovery and handling of interrupted or failed jobs.

Processing behavior depends on the selected provider and translation workflow. Browser-based AI requires the active browser tab to remain open.

### Page Editor Translation

Translate individual posts directly inside Gutenberg, Elementor, or the Classic Editor.

1. Open a post or page in a supported editor.
2. Click the **Auto Translate** button.
3. Choose the target language and provider.
4. Review, search, and edit the translated content.
5. Apply the translation, then save the post in your editor.

Features include:

- Review translated strings before applying them.
- Search and edit translated content.
- Retry supported failed or empty translations.
- Apply the reviewed translation to the editor.

**Applying a translation does not automatically save the post.** Review the result and save the post from your editor.

### Polylang String Translation

Discover and register supported plugin and theme strings with Polylang, then translate registered strings using TranslateSense.

1. Open the **Polylang Strings** page in WordPress.
2. Click **Discovery Strings** and choose the plugin or theme to scan.
3. Start string discovery.
4. Review the discovered strings and select the strings you want to register.
5. Register the selected strings with Polylang.
6. Click **Translate Strings**, choose target languages and a translation provider, and start translation.

You can work with all registered strings or focus on strings that are missing translations. Discovery is limited to strings made available by supported plugins and themes.

### Frontend and Admin String Translation

Configure automatic translation of registered plugin and theme strings separately for the website frontend and WordPress admin area.

- Enable or disable frontend string translation.
- Enable or disable WordPress admin string translation.
- Configure string discovery and string translation independently.
- Choose the areas where registered strings should be translated automatically.

These controls are separate, allowing you to enable frontend translation, admin translation, or both.

### Menu Synchronization

Synchronize supported WordPress menus and menu items across Polylang languages.

1. Open **Languages → TranslateSense** settings.
2. Find **Menu Synchronization**.
3. Enable the option to synchronize supported menus and menu items, or disable it if you prefer to manage translated menus manually.
4. Save your settings.

### Taxonomy Translation

Translate categories, tags, and supported custom taxonomy terms.

1. Open a supported taxonomy list in WordPress.
2. Select the terms you want to translate.
3. Click **Bulk Translate**.
4. Choose the target language and provider, then start translation.

TranslateSense can also translate supported taxonomy terms associated with posts and products during bulk translation.

### Media Translation

Translate supported media items from the WordPress Media Library.

1. Open the Media Library.
2. Select the supported media items.
3. Choose the TranslateSense bulk translation option, target language, and provider.
4. Start translation and follow the progress.

Supported featured images and product gallery images can also be translated during supported post and product translation workflows.

### Translation Memory

TranslateSense stores source strings, translated strings, and package mappings in your WordPress database.

When matching source text is encountered again, TranslateSense can reuse a saved translation instead of sending another request to the AI provider. This helps reduce repeated requests and maintain translation consistency.

## Plugin Settings

Manage TranslateSense from **Languages → TranslateSense** in your WordPress dashboard.

### AI Provider

- Select your preferred translation provider.
- Configure required API credentials or connect a supported provider.
- Claude is available through WordPress AI Connectors on WordPress 7.0 or later.
- Provider charges, quotas, and rate limits are determined by the selected provider.

### Translation Context

Configure Translation Context Awareness and the available translation preferences to help guide translation output.

### Menu Synchronization

Enable or disable automatic synchronization of supported menus and menu items across Polylang languages.

### Plugin and Theme String Translation

Configure string discovery and registration options. Choose whether registered strings should be translated automatically on the frontend, in the WordPress admin area, or both. Frontend and admin controls are separate.

Save your settings after making changes.

## Requirements

| Requirement | Minimum Version |
| --- | --- |
| WordPress | 5.8 or later |
| PHP | 7.4 or later |
| Polylang | Required |
| WordPress AI Connectors for Claude | WordPress 7.0 or later, with a compatible connector |
| PHP `mbstring` | Recommended |
| PHP `DOMDocument` | Recommended |

Configure at least two languages in Polylang before starting translations.

## Installation

1. Install and activate **Polylang** or **Polylang Pro**.
2. Configure at least two languages in Polylang.
3. Install and activate **TranslateSense**.
4. Go to **Languages → TranslateSense** in your WordPress dashboard.
5. Choose your preferred translation provider and configure the required credentials or connection.
6. Open a supported editor to translate an individual post, or select supported items from a WordPress admin list screen and click **Bulk Translate**.

## Frequently Asked Questions

<details>
<summary>What is TranslateSense?</summary>

TranslateSense is an all-in-one AI translation addon for WordPress that works with Polylang. It helps translate website content, WooCommerce products, taxonomy terms, media, custom fields, and supported plugin and theme strings. It also includes menu synchronization for supported menus.

</details>

<details>
<summary>Do I need Polylang to use TranslateSense?</summary>

Yes. TranslateSense is an addon for Polylang. Polylang manages your site languages and translated content relationships.

</details>

<details>
<summary>Which AI providers does TranslateSense support?</summary>

TranslateSense supports OpenAI, Google Gemini, DeepSeek, Google Translate, Claude (Anthropic), and supported browser-based AI. Claude is available through WordPress AI Connectors and requires WordPress 7.0 or later with a compatible connector configured.

</details>

<details>
<summary>Do I need an API key to translate content?</summary>

API credentials are required for providers such as OpenAI, Google Gemini, and DeepSeek. Google Translate and Claude use their respective integrations. Supported browser-based AI does not require an OpenAI or Gemini API key.

</details>

<details>
<summary>Does TranslateSense require a paid upgrade?</summary>

No paid TranslateSense upgrade is required for the features described here, and TranslateSense does not impose an artificial translation quota. External providers may charge for API usage and apply their own quotas and rate limits. Browser-based translation depends on browser and device support.

</details>

<details>
<summary>Can I bulk translate large WordPress websites?</summary>

Yes. Select multiple supported posts, pages, custom post types, WooCommerce products, media items, or taxonomy terms and choose one or more target languages. Supported large post and product batches can run in the background with progress tracking.

</details>

<details>
<summary>What happens when a translation job fails?</summary>

TranslateSense automatically retries failed translation jobs up to five times. If an item remains unsuccessful, you can manually retry it.

</details>

<details>
<summary>Which editors are supported?</summary>

TranslateSense supports Gutenberg, Elementor, and the Classic Editor. It also supports configured ACF fields and supported SEO integrations.

</details>

<details>
<summary>Can I translate WooCommerce products?</summary>

Yes. TranslateSense supports product titles, slugs, descriptions, attributes, variations, purchase notes, downloadable file names, featured images, and gallery images where supported. It can also synchronize supported upsells, cross-sells, and grouped product relationships.

</details>

<details>
<summary>Does TranslateSense support Advanced Custom Fields (ACF)?</summary>

Yes. TranslateSense supports configured ACF fields, including Repeater, Flexible Content, and Group fields, along with supported relationship and media ID mapping.

</details>

<details>
<summary>Which SEO plugins are supported?</summary>

TranslateSense supports translation of configured SEO metadata from Yoast SEO, Rank Math, and SEOPress.

</details>

<details>
<summary>Can I translate categories and tags?</summary>

Yes. You can translate categories, tags, and supported custom taxonomy terms from taxonomy list screens. TranslateSense can also translate supported taxonomy terms associated with posts and products during bulk translation.

</details>

<details>
<summary>How do I discover and register plugin and theme strings?</summary>

Open the Polylang Strings page, choose the plugin or theme you want to scan, and start string discovery. Review the results, select the strings you want, and register them with Polylang. You can then translate registered strings using the **Translate Strings** option.

</details>

<details>
<summary>Can I translate plugin and theme strings on the frontend and in the admin area?</summary>

Yes. TranslateSense provides separate settings for automatic translation of registered plugin and theme strings on the website frontend and in the WordPress admin area. You can enable either area or both.

</details>

<details>
<summary>How do I enable menu synchronization?</summary>

Open **Languages → TranslateSense**, find **Menu Synchronization**, enable the option, and save your settings. Supported menus and menu items are then synchronized across Polylang languages.

</details>

<details>
<summary>Can I review translations before saving?</summary>

Yes. Page Editor Translation lets you review and edit translated strings before applying them. Applying translations does not automatically save the post; save it from your editor. Bulk Translation follows the publishing workflow configured for the plugin.

</details>

<details>
<summary>Does browser-based AI work when I close the tab?</summary>

No. Browser-based translation requires the relevant browser tab to remain open while the translation is running.

</details>

<details>
<summary>How does Translation Memory work?</summary>

TranslateSense saves translated strings and package mappings in your WordPress database. When matching source text is encountered again, it can reuse a saved translation instead of sending another request to the AI provider.

</details>

<details>
<summary>Which WordPress and PHP versions are required?</summary>

TranslateSense requires WordPress 5.8 or later and PHP 7.4 or later. PHP `mbstring` and `DOMDocument` are recommended.

</details>

## External Services

TranslateSense connects to external services when you use a translation provider or voluntarily submit feedback. When you request a translation, selected source text and relevant language or prompt information are sent to the provider you choose.

### OpenAI API

- **Service:** [OpenAI API](https://api.openai.com)
- **Purpose:** Translate selected content using OpenAI models.
- **Data sent:** Text submitted for translation and related language and prompt information. This may include post content, titles, excerpts, supported custom fields, and selected strings.
- **When:** When you use OpenAI for translation.
- [Terms of Use](https://openai.com/policies/terms-of-use/) | [Privacy Policy](https://openai.com/policies/privacy-policy/)

### Google Gemini API

- **Service:** [Google Gemini API](https://generativelanguage.googleapis.com)
- **Purpose:** Translate selected content using Gemini models.
- **Data sent:** Text submitted for translation and related language and prompt information. This may include post content, titles, excerpts, supported custom fields, and selected strings.
- **When:** When you use Google Gemini for translation.
- [Terms](https://ai.google.dev/gemini-api/terms) | [Privacy Policy](https://policies.google.com/privacy)

### DeepSeek API

- **Service:** [DeepSeek](https://www.deepseek.com/)
- **Purpose:** Translate selected content using DeepSeek.
- **Data sent:** Text submitted for translation and related language and prompt information.
- **When:** When you use DeepSeek for translation.
- [DeepSeek Terms and Privacy](https://www.deepseek.com/)

### Google Translate

- **Service:** [Google Translate](https://translate.google.com/)
- **Purpose:** Translate selected page content or strings.
- **Data sent:** Text submitted through the Google Translate integration.
- **When:** When you use Google Translate for translation.
- [Terms](https://policies.google.com/terms) | [Privacy Policy](https://policies.google.com/privacy)

### Claude (Anthropic) through WordPress AI Connectors

- **Service:** Anthropic, accessed through the configured WordPress AI Connector.
- **Purpose:** Translate selected content using Claude.
- **Data sent:** Selected content submitted for translation and relevant language or prompt information.
- **When:** When you select Claude through a compatible WordPress AI Connector.
- **Requirement:** WordPress 7.0 or later and a compatible connector.
- [Terms](https://www.anthropic.com/legal/consumer-terms) | [Privacy Policy](https://www.anthropic.com/legal/privacy)

### Built-in Browser AI

- **Purpose:** Translate selected content using the supported browser's built-in AI capability.
- **Data handling:** Translation is performed using the browser feature.
- **External AI providers:** TranslateSense does not send that browser-based translation text to the OpenAI or Gemini APIs.

### Dragwyb Feedback Service

- **Service:** [Dragwyb Feedback Service](https://feedback.dragwyb.com)
- **Purpose:** Receive feedback submitted voluntarily through the plugin.
- **Data sent:** Information included in the feedback submission.
- **When:** When you choose to submit feedback through the plugin.
- [Privacy Policy](https://dragwyb.com/privacy-policy/?utm_source=wpplugin&utm_medium=readme&utm_campaign=translatesense) | [Terms](https://dragwyb.com/terms/?utm_source=wpplugin&utm_medium=readme&utm_campaign=translatesense)

## Special Thanks

Special thanks to the team behind [Polylang](https://wordpress.org/plugins/polylang/) for creating and maintaining a great multilingual foundation for WordPress.

## Source Code and Contributions

TranslateSense is open source under the GPLv2 or later license. Contributions, bug reports, and suggestions are welcome.

- **GitHub repository:** [Dragwyb/TranslateSense](https://github.com/Dragwyb/translatesense)
- **Bug reports and feature requests:** Open an issue in the GitHub repository.
- **Code contributions:** Submit a pull request with a clear description of the changes.

### Pull Request Guidelines

To keep contributions easy to review and integrate, please follow this workflow:

1. Create your feature or fix branch from the latest `main` branch.
2. Make your changes in that branch. Use a clear branch name, such as `feature/string-translation-fix` or `fix/menu-sync`.
3. Test your changes and check that they do not introduce regressions.
4. Push your branch to your fork or repository.
5. **If the `dev` branch is available, open your pull request against `dev` rather than `main`.** This allows the changes to be reviewed and tested before they are merged into the main development workflow.
6. If `dev` is not available or the maintainers request otherwise, open the pull request against the branch specified by the maintainers.
7. Include a clear summary, the reason for the change, relevant testing details, and screenshots where UI changes are involved.

**Important:** Always create your contribution branch from `main`. When opening a pull request, target `dev` whenever that branch is available and suitable for the change. Do not target `main` unless the maintainers ask you to or the repository workflow requires it.

## License

TranslateSense is licensed under the [GNU General Public License v2.0 or later](https://www.gnu.org/licenses/gpl-2.0.html).

## Changelog

For the latest TranslateSense updates, version history, release dates, new features, improvements, and bug fixes, see:

**[View TranslateSense Release History](https://docs.dragwyb.com/translatesense-release-history/?utm_source=github&utm_medium=readme&utm_campaign=translatesense)**

See what's new in every release and explore the complete changelog.
