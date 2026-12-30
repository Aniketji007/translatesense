/**
 * Formatting utilities for TranslateSense
 */

/**
 * Format numbers with compact K/M notation or locale string
 * @param {number} num
 * @returns {string}
 */
export function formatNumber(num) {
  if (num === null || num === undefined || isNaN(num)) return '0';
  const n = Number(num);
  if (n >= 1000000) {
    return (n / 1000000).toFixed(1).replace(/\.0$/, '') + 'M';
  }
  if (n >= 1000) {
    return (n / 1000).toFixed(1).replace(/\.0$/, '') + 'k';
  }
  return n.toLocaleString();
}

/**
 * Format elapsed milliseconds into human time
 * @param {number} ms
 * @returns {string}
 */
export function formatMs(ms) {
  const value = Number(ms);
  if (!Number.isFinite(value) || value < 0) {
    return '0s';
  }
  if (value >= 60000) {
    const m = Math.floor(value / 60000);
    const s = Math.round((value % 60000) / 1000);
    return `${m}m ${s}s`;
  }
  return `${(value / 1000).toFixed(1)}s`;
}

