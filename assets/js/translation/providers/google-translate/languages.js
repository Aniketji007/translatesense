/**
 * TranslateSense - Google Translate Widget language support.
 * Based on the language codes supplied from the Google Translate widget.
 * Exposes window.TranslateSenseGoogleLanguages.
 */
(function (window) {
  'use strict';

  const GOOGLE_TRANSLATE_LANGUAGES = [
    'ab', 'ace', 'ach', 'aa', 'af', 'sq', 'alz', 'am', 'ar',
    'hy', 'as', 'av', 'awa', 'ay', 'az', 'ban', 'bal', 'bm', 'bci', 'ba',
    'eu', 'btx', 'bts', 'bbc', 'be', 'bem', 'bn', 'bew', 'bho', 'bik',
    'bs', 'br', 'bg', 'bua', 'yue', 'ca', 'ceb', 'ch', 'ce', 'ny',
    'zh-CN', 'zh-TW', 'chk', 'cv', 'co', 'crh', 'crh-Latn', 'hr', 'cs', 'da',
    'fa-AF', 'dv', 'din', 'doi', 'dov', 'nl', 'dyu', 'dz', 'en', 'eo',
    'et', 'ee', 'fo', 'fj', 'tl', 'fi', 'fon', 'fr', 'fr-CA', 'fy',
    'fur', 'ff', 'gaa', 'gl', 'ka', 'de', 'el', 'gn', 'gu', 'ht',
    'cnh', 'ha', 'haw', 'iw', 'hil', 'hi', 'hmn', 'hu', 'hrx', 'iba',
    'is', 'ig', 'ilo', 'id', 'iu-Latn', 'iu', 'ga', 'it', 'jam', 'ja',
    'jw', 'kac', 'kl', 'kn', 'kr', 'pam', 'kk', 'kha', 'km', 'cgg',
    'kg', 'rw', 'ktu', 'trp', 'kv', 'gom', 'ko', 'kri', 'ku', 'ckb',
    'ky', 'lo', 'ltg', 'la', 'lv', 'lij', 'li', 'ln', 'lt', 'lmo',
    'lg', 'luo', 'lb', 'mk', 'mad', 'mai', 'mak', 'mg', 'ms', 'ms-Arab',
    'ml', 'mt', 'mam', 'gv', 'mi', 'mr', 'mh', 'mwr', 'mfe', 'chm',
    'mni-Mtei', 'min', 'lus', 'mn', 'my', 'nhe', 'ndc-ZW', 'nr', 'new', 'ne',
    'bm-Nkoo', 'no', 'nus', 'oc', 'or', 'om', 'os', 'pag', 'pap', 'ps',
    'fa', 'pl', 'pt', 'pt-PT', 'pa', 'pa-Arab', 'qu', 'kek', 'rom', 'ro',
    'rn', 'ru', 'se', 'sm', 'sg', 'sa', 'sat-Latn', 'sat', 'gd', 'nso',
    'sr', 'st', 'crs', 'shn', 'sn', 'scn', 'szl', 'sd', 'si', 'sk',
    'sl', 'so', 'es', 'su', 'sus', 'sw', 'ss', 'sv', 'ty', 'tg',
    'ber-Latn', 'ber', 'ta', 'tt', 'te', 'tet', 'th', 'bo', 'ti', 'tiv',
    'tpi', 'to', 'lua', 'ts', 'tn', 'tcy', 'tum', 'tr', 'tk', 'tyv',
    'ak', 'udm', 'uk', 'ur', 'ug', 'uz', 've', 'vec', 'vi', 'war',
    'cy', 'wo', 'xh', 'sah', 'yi', 'yo', 'yua', 'zap', 'zu'
  ];

  const getAllLang = () => GOOGLE_TRANSLATE_LANGUAGES;

  const LANGUAGE_ALIASES = {
    zh: 'zh-CN',
    'zh-hans': 'zh-CN',
    'zh-hant': 'zh-TW',
    'zh-hk': 'zh-TW',
    'zh-mo': 'zh-TW',
    he: 'iw',
    jv: 'jw',
    nb: 'no',
    nn: 'no',
    fil: 'tl'
  };

  function formatCode(langCode) {
    if (typeof langCode !== 'string' || !langCode.trim()) return '';

    if (!langCode || typeof langCode !== 'string') return 'en';

    langCode = langCode.trim().toLowerCase();
    const clean = langCode.replace('_', '-');

    if (GOOGLE_TRANSLATE_LANGUAGES.includes(langCode)) return langCode;
    if (LANGUAGE_ALIASES[langCode]) return LANGUAGE_ALIASES[langCode];

    if (GOOGLE_TRANSLATE_LANGUAGES.includes(clean)) return clean;
    if (LANGUAGE_ALIASES[clean]) return LANGUAGE_ALIASES[clean];


    const base = langCode.split('-')[0];

    if (GOOGLE_TRANSLATE_LANGUAGES.includes(base)) return base;
    if (LANGUAGE_ALIASES[base]) return LANGUAGE_ALIASES[base];

    return langCode;
  }

  function isSupported(langCode) {
    if (!langCode) return false;
    const formatted = formatCode(langCode);

    if (LANGUAGE_ALIASES[formatted]) return true;

    return GOOGLE_TRANSLATE_LANGUAGES.includes(formatted);
  }

  window.TranslateSenseGoogleLanguages = {
    formatCode,
    isSupported,
    getAllLang
  };
})(window);
