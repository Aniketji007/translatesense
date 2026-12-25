/**
 * Stats helper for Polylang existing string translation.
 */

/**
 * Compute progress and summary counts across all retrieved string-language pairs.
 *
 * @param {Object} results Keyed by { [stringKey]: { [langSlug]: entry } }
 * @param {string[]} targetLanguages
 * @param {number} totalPending Total pairs queued for the current translation run
 */
export function computeTranslationStats(results, targetLanguages, totalPending = 0) {
  const perLanguage = {};
  targetLanguages.forEach((slug) => {
    perLanguage[slug] = { translated: 0, existing: 0, failed: 0 };
  });

  let translated = 0;
  let existing = 0;
  let failed = 0;
  let runDone = 0;
  let totalStrings = 0;

  Object.values(results || {}).forEach((byLang) => {
    if (!byLang) {
      return;
    }
    totalStrings += 1;

    targetLanguages.forEach((slug) => {
      const entry = byLang[slug];
      if (!entry) {
        return;
      }
      if (!perLanguage[slug]) {
        perLanguage[slug] = { translated: 0, existing: 0, failed: 0 };
      }
      if (entry.status === 'success') {
        translated += 1;
        runDone += 1;
        perLanguage[slug].translated += 1;
      } else if (entry.status === 'existing') {
        existing += 1;
        perLanguage[slug].existing += 1;
      } else if (entry.status === 'failed') {
        failed += 1;
        runDone += 1;
        perLanguage[slug].failed += 1;
      }
    });
  });

  const total = Math.max(totalPending, runDone);
  const remaining = Math.max(0, total - runDone);
  const percent = total > 0 ? Math.min(100, Math.round((runDone / total) * 100)) : 100;

  return {
    totalStrings,
    total,
    translated,
    existing,
    failed,
    remaining,
    percent,
    perLanguage,
  };
}
