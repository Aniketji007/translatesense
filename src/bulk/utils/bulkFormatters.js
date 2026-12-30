import { __, sprintf } from '@wordpress/i18n';

/**
 * Resolve item labels (posts vs taxonomy terms) from explicit metadata or localized config.
 */
export function getBulkItemLabels(itemMeta = {}) {
  const bulkData =
    (typeof window !== "undefined" && window.TranslateSenseBulkData) || {};
  const subtype =
    itemMeta.subtype !== undefined ? itemMeta.subtype : bulkData.subtype || "";
  const itemType = itemMeta.type || bulkData.type || "post";
  const isTaxonomy =
    typeof itemMeta.isTaxonomy === "boolean"
      ? itemMeta.isTaxonomy
      : itemType === "term";
  const isMedia =
    typeof itemMeta.isMedia === "boolean"
      ? itemMeta.isMedia
      : itemType === "media";
  const singular =
    itemMeta.itemSingular ||
    bulkData.itemSingular ||
    (isTaxonomy ? __("term", "translatesense") : isMedia ? __("media item", "translatesense") : __("post", "translatesense"));
  const plural =
    itemMeta.itemPlural ||
    bulkData.itemPlural ||
    (isTaxonomy ? __("terms", "translatesense") : isMedia ? __("media items", "translatesense") : __("posts", "translatesense"));
  const capitalize = (str) =>
    str ? str.charAt(0).toUpperCase() + str.slice(1) : "";
  const itemLabel =
    itemMeta.itemLabel || bulkData.itemLabel || capitalize(plural);

  return {
    type: isTaxonomy ? "term" : isMedia ? "media" : "post",
    isTaxonomy,
    isMedia,
    subtype,
    itemLabel,
    singular,
    plural,
    singularTitle: capitalize(singular),
    pluralTitle: itemLabel,
  };
}

/**
 * Safe title display for a translation
 */
export function getDisplayTitle(
  trans,
  postTitle,
  postId,
  isTaxonomyOrPrefix = false,
) {
  const prefix =
    typeof isTaxonomyOrPrefix === "string" && isTaxonomyOrPrefix
      ? isTaxonomyOrPrefix
      : isTaxonomyOrPrefix
        ? __("Term", "translatesense")
        : __("Post", "translatesense");
  if (trans.targetTitle) return trans.targetTitle;
  if (trans.status === "already_exists" || trans.status === "completed") {
    return postTitle || sprintf(/* translators: 1: Item type label, 2: Item ID. */ __("%1$s #%2$s", "translatesense"), prefix, postId);
  }
  if (trans.isRetrying) {
    if (trans.progressStatus) return trans.progressStatus;
    return trans.retryState === "running"
      ? __("Retry attempt in progress...", "translatesense")
      : __("Request failed. Retrying...", "translatesense");
  }
  if (trans.status === "failed") return sprintf(/* translators: 1: Item type label, 2: Item ID. */ __("%1$s #%2$s", "translatesense"), prefix, postId);
  if (trans.status === "running" || trans.status === "processing")
    return __("Translating content...", "translatesense");
  return __("Waiting in queue", "translatesense");
}
