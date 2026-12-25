/**
 * URL helper utilities.
 */

/**
 * Append UTM tracking parameters to a URL.
 *
 * @param {string} url      Base URL.
 * @param {string} source   UTM source (`utm_source`).
 * @param {string} medium   UTM medium (`utm_medium`).
 * @param {string} campaign UTM campaign (`utm_campaign`).
 * @return {string} URL with UTM parameters appended.
 */
export function addUtm(
  url,
  source = 'translatesense',
  medium = 'plugin',
  campaign = 'general'
) {
  const trimmed = typeof url === 'string' ? url.trim() : '';
  if (!trimmed) {
    return '';
  }

  try {
    const parsed = new URL(trimmed);
    const params = {
      utm_source: source,
      utm_medium: medium,
      utm_campaign: campaign,
    };

    Object.entries(params).forEach(([key, value]) => {
      const clean = typeof value === 'string' ? value.trim() : '';
      if (clean) {
        parsed.searchParams.set(key, clean);
      }
    });

    return parsed.toString();
  } catch {
    return trimmed;
  }
}
