/**
 * Polylang Existing Strings Translation Entry Point
 */

import { createRoot } from '@wordpress/element';
import { PllStringsApp } from './PllStringsApp';
import './pll-strings.scss';

function initPllStrings() {
  if (!document.getElementById('string-translation')) {
    return;
  }

  let rootEl = document.getElementById('translatesense-pll-strings-root');
  if (!rootEl) {
    rootEl = document.createElement('div');
    rootEl.id = 'translatesense-pll-strings-root';
    document.body.appendChild(rootEl);
  }

  if (rootEl && !rootEl._tsReactRoot) {
    const root = createRoot(rootEl);
    rootEl._tsReactRoot = root;
    root.render(<PllStringsApp />);
  }
}

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', initPllStrings);
} else {
  initPllStrings();
}
