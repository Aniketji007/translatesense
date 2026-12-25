/**
 * TranslationGuide Component - Interactive Step-by-Step Translation Walkthrough
 */

import { useState, createInterpolateElement } from '@wordpress/element';
import { GuideMethodSelector } from './GuideMethodSelector';
import { GuideStep } from './GuideStep';
import { __, sprintf } from '@wordpress/i18n';

const hl = (text) =>
  createInterpolateElement(text, {
    strong: <strong className="ts-guide-highlight" />,
  });

export const GUIDES_DATA = {
  live: {
    id: 'live',
    title: __('Live Editor Translation', 'translatesense'),
    description: hl(
      sprintf(
        /* translators: 1: First editor, 2: Second editor, 3: Third editor. */
        __('Translate posts, pages, WooCommerce content, and custom post types directly inside <strong>%1$s</strong>, <strong>%2$s</strong>, or <strong>%3$s</strong> while preserving layout, blocks, and formatting.', 'translatesense'),
        'Gutenberg',
        __('Classic Editor', 'translatesense'),
        'Elementor'
      )
    ),
    importantNote: hl(
      __('The generated translation is not applied to the page until you click <strong>Apply To Page</strong>.', 'translatesense')
    ),
    steps: [
      {
        number: 1,
        title: __('Open Language Creation', 'translatesense'),
        description: hl(
          sprintf(
            /* translators: %s: Plugin brand name. */
            __('Navigate to <strong>Pages</strong>, <strong>Posts</strong>, <strong>Products</strong>, or any supported custom post type listing and click the <strong>+ (Add Language)</strong> icon in the <strong>%s</strong> columns.', 'translatesense'),
            'Polylang'
          )
        ),
        screenshot: sprintf(
          /* translators: %s: Plugin brand name. */
          __('WordPress content list showing the + (Add Language) icon in %s columns', 'translatesense'),
          'Polylang'
        ),
      },
      {
        number: 2,
        title: __('Use the Initial Automatic Translation Popup', 'translatesense'),
        description: hl(
          __('When the new translation editor opens, the <strong>Automatic Translation – Translate Page Content</strong> popup appears automatically. Click <strong>Continue to Translate</strong> to start right away.', 'translatesense')
        ),
        screenshot: __('Automatic Translation initial popup with Continue to Translate button', 'translatesense'),
      },
      {
        number: 3,
        title: __('Locate the Auto Translate Button in Your Editor', 'translatesense'),
        description: hl(
          __('If the initial popup does not appear or was closed, open the translated item in your editor and use the <strong>Auto Translate</strong> button:', 'translatesense')
        ),
        list: [
          {
            label: sprintf( /* translators: %s: Editor brand name. */ __('%s Block Editor', 'translatesense'), 'Gutenberg'),
            text: hl(
              sprintf( /* translators: 1: plugin name, 2: multilingual plugin name. */ __('Find the <strong>%1$s</strong> metabox in the <strong>right sidebar</strong>, above the <strong>%2$s</strong> language metabox.', 'translatesense'), 'TranslateSense', 'Polylang')
            ),
          },
          {
            label: __('Classic Editor', 'translatesense'),
            text: hl(
              sprintf( /* translators: %s: plugin name. */ __('Find the <strong>%s Auto Translate</strong> button above the <strong>Add Media</strong> button in the WYSIWYG editor.', 'translatesense'), 'TranslateSense')
            ),
          },
          {
            label: sprintf( /* translators: %s: Page builder brand name. */ __('%s Page Builder', 'translatesense'), 'Elementor'),
            text: hl(
              sprintf( /* translators: %s: Page builder brand name. */ __('Find the <strong>Auto Translate</strong> button in the <strong>%s</strong> editor header panel.', 'translatesense'), 'Elementor')
            ),
          },
        ],
        screenshot: sprintf(
          /* translators: 1: Gutenberg, 2: Elementor. */
          __('Auto Translate button locations across %1$s sidebar, Classic Editor toolbar, and %2$s header', 'translatesense'),
          'Gutenberg',
          'Elementor'
        ),
      },
      {
        number: 4,
        title: __('Click Auto Translate', 'translatesense'),
        description: hl(
          __('Click <strong>Auto Translate</strong> to extract all translatable blocks, widgets, text, and metadata from the page.', 'translatesense')
        ),
      },
      {
        number: 5,
        title: __('Select AI Provider & Start', 'translatesense'),
        description: hl(
          __('Choose your preferred <strong>AI translation provider</strong> in the modal and click <strong>Start Translation</strong>.', 'translatesense')
        ),
      },
      {
        number: 6,
        title: __('Wait for Translation to Complete', 'translatesense'),
        description: __('Monitor translation progress as content is processed. Previously translated strings are automatically reused from the database cache.', 'translatesense'),
      },
      {
        number: 7,
        title: __('Review & Apply Generated Translation', 'translatesense'),
        description: hl(
          __('Review or edit any translated strings if needed, then click <strong>Apply To Page</strong> to insert the translations into your editor.', 'translatesense')
        ),
        note: hl(
          __('The generated translation is not applied to the page until you click <strong>Apply To Page</strong>.', 'translatesense')
        ),
      },
    ],
  },
  bulk: {
    id: 'bulk',
    title: __('Bulk Translation (Batch Queue)', 'translatesense'),
    description: __('Translate multiple posts and pages in a single batch with real-time background progress monitoring.', 'translatesense'),
    importantNote: __('Translations are queued and processed safely in the background. You can monitor live progress and cancel or skip at any time.', 'translatesense'),
    steps: [
      {
        number: 1,
        title: __('Navigate to Content Listing', 'translatesense'),
        description: hl(
          __('Navigate to <strong>Pages → All Pages</strong> or <strong>Posts → All Posts</strong>.', 'translatesense')
        ),
      },
      {
        number: 2,
        title: __('Select Multiple Items', 'translatesense'),
        description: __('Select multiple pages or posts using the table checkboxes.', 'translatesense'),
      },
      {
        number: 3,
        title: __('Click Bulk Translation Button', 'translatesense'),
        description: hl(
          __('Click <strong>Bulk Translation</strong>, available above and below the list table after the page filter options.', 'translatesense')
        ),
        screenshot: __('List table navigation showing the Translate button', 'translatesense'),
      },
      {
        number: 4,
        title: __('Select Target Languages', 'translatesense'),
        description: __('Select one or more target languages.', 'translatesense'),
      },
      {
        number: 5,
        title: __('Choose Provider Step', 'translatesense'),
        description: hl(
          __('Click <strong>Next: Choose Provider</strong>.', 'translatesense')
        ),
      },
      {
        number: 6,
        title: __('Select AI Provider', 'translatesense'),
        description: hl(
          __('Select an <strong>AI provider</strong> in the provider modal.', 'translatesense')
        ),
      },
      {
        number: 7,
        title: __('Start Bulk Translation', 'translatesense'),
        description: hl(
          __('Click <strong>Start Bulk Translation</strong>.', 'translatesense')
        ),
      },
      {
        number: 8,
        title: __('Progress Modal Appears', 'translatesense'),
        description: __('The bulk translation progress modal appears.', 'translatesense'),
      },
      {
        number: 9,
        title: __('Monitor Live Progress', 'translatesense'),
        description: __('Monitor live translation progress in the modal.', 'translatesense'),
      },
      {
        number: 10,
        title: __('Review Summary Breakdown', 'translatesense'),
        description: __('Review successful, failed and incomplete translations after completion.', 'translatesense'),
        note: hl(
          sprintf( /* translators: %s: Plugin brand name. */ __('Translations are linked in <strong>%s</strong> automatically. Taxonomies, categories, and post meta are synchronized.', 'translatesense'), 'Polylang')
        ),
      },
    ],
  },
  strings: {
    id: 'strings',
    title: __('Plugin & Theme String Translation', 'translatesense'),
    description: hl(
      sprintf( /* translators: %s: Plugin brand name. */ __('Discover static translatable strings from installed plugins and themes, register them with <strong>%s</strong>, and translate them with AI.', 'translatesense'), 'Polylang')
    ),
    importantNote: hl(
      __('Disabling the master <strong>String Translation (Themes & Plugins)</strong> switch in <strong>General Settings</strong> completely turns off string hooks, buttons, modals, REST routes, and assets.', 'translatesense')
    ),
    steps: [
      {
        number: 1,
        title: __('Enable String Translation Settings', 'translatesense'),
        description: hl(
          __('Open <strong>TranslateSense → General Settings</strong> and locate the <strong>String Translation (Themes & Plugins)</strong> card. Keep the master switch enabled, then toggle <strong>Admin String Translation</strong> and <strong>Frontend String Translation</strong> as needed, and click <strong>Save Settings</strong>.', 'translatesense')
        ),
        note: hl(
          __('If you turn off the master switch, the <strong>Admin</strong> and <strong>Frontend</strong> options are hidden and no string translation scripts, hooks, or buttons will load.', 'translatesense')
        ),
      },
      {
        number: 2,
        title: __('Open Polylang String Translations', 'translatesense'),
        description: hl(
          sprintf( /* translators: %s: Plugin brand name. */ __('Navigate to <strong>Languages → Strings translations</strong> in your WordPress admin dashboard (<strong>%s</strong>).', 'translatesense'), 'Polylang')
        ),
      },
      {
        number: 3,
        title: __('Click Discover Strings', 'translatesense'),
        description: hl(
          __('Click the <strong>Discover Strings</strong> button above the strings table to scan installed plugins and themes for <strong>PHP</strong>, <strong>JavaScript</strong>, <strong>TypeScript</strong>, and root-level <strong>.pot</strong> template strings.', 'translatesense')
        ),
      },
      {
        number: 4,
        title: __('Select Sources & Run Scan', 'translatesense'),
        description: hl(
          __('Choose one or more plugins or themes in the modal and click <strong>Scan Selected</strong>. Wait for scanning to complete safely without executing source files.', 'translatesense')
        ),
      },
      {
        number: 5,
        title: __('Review & Register Discovered Strings', 'translatesense'),
        description: hl(
          __('Filter candidates by status (<strong>New</strong>, <strong>Already registered</strong>, <strong>Duplicates</strong>, <strong>Unsupported</strong>) or file type (<strong>PHP / JS</strong>), select the new strings you want, and click <strong>Register Selected</strong>. Reload the page to see them in <strong>Polylang</strong>.', 'translatesense')
        ),
      },
      {
        number: 6,
        title: __('Click Translate Strings', 'translatesense'),
        description: hl(
          __('Click the <strong>Translate Strings</strong> button above the Polylang strings table and choose whether to translate <strong>Missing Translations Only</strong> or <strong>All Strings</strong>.', 'translatesense')
        ),
      },
      {
        number: 7,
        title: __('Choose Target Languages & AI Provider', 'translatesense'),
        description: hl(
          __('Select your <strong>target languages</strong> and preferred <strong>AI provider</strong>, then click <strong>Start Translation</strong> and monitor live progress.', 'translatesense')
        ),
      },
      {
        number: 8,
        title: __('Review, Edit & Save Translations', 'translatesense'),
        description: hl(
          __('Inspect or edit the generated translations in the review modal, retry any failed strings if needed, and click <strong>Save</strong> to store them in <strong>Polylang</strong>.', 'translatesense')
        ),
        note: hl(
          __('Saved translations are applied automatically on your frontend and/or WordPress admin based on your <strong>String Translation (Themes & Plugins)</strong> settings.', 'translatesense')
        ),
      },
    ],
  },
};

export function TranslationGuide() {
  const [activeMethod, setActiveMethod] = useState('live');
  const guide = GUIDES_DATA[activeMethod] || GUIDES_DATA.live;

  return (
    <section className="translatesense-guide" aria-label={__('Translation Workflow Guides', 'translatesense')}>
      <div className="ts-guide-section-header">
        <h3 className="ts-guide-main-heading">{__('How to Translate', 'translatesense')}</h3>
        <p className="ts-guide-main-desc">
          {__('Choose a translation method to view its step-by-step guide.', 'translatesense')}
        </p>
      </div>

      <GuideMethodSelector activeTab={activeMethod} onChange={setActiveMethod} />

      <div
        id={`ts-guide-panel-${guide.id}`}
        role="tabpanel"
        aria-labelledby={`ts-method-card-${guide.id}`}
        className="ts-guide-panel"
        tabIndex={0}
      >
        <div className="ts-guide-panel-header">
          <h4 className="ts-guide-panel-title">{guide.title}</h4>
          <p className="ts-guide-panel-desc">{guide.description}</p>
        </div>

        <div className="ts-timeline-container">
          {guide.steps.map((step) => (
            <GuideStep
              key={step.number}
              number={step.number}
              title={step.title}
              description={step.description}
              list={step.list}
              screenshot={step.screenshot}
              note={step.note}
            />
          ))}
        </div>

        {guide.importantNote && (
          <div className="ts-guide-footer-note">
            <span className="ts-footer-note-badge">{__('NOTE:', 'translatesense')} </span>
            <span className="ts-footer-note-text">{guide.importantNote}</span>
          </div>
        )}
      </div>
    </section>
  );
}

