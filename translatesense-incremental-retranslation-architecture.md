# TranslateSense -- Incremental Re-Translation Integration

## 1. Purpose

Implement incremental re-translation in a separate source directory:

```text
includes/re-translate/
```

The integration detects changes in the source post, identifies only the
affected content occurrences, and updates the corresponding content in
each translated post.

The implementation must reuse the existing TranslateSense extraction,
package, translation, Polylang, and queue systems wherever possible. It
must not introduce a parallel translation engine or duplicate existing
package storage responsibilities.

### Core goals

- Detect source content updates, insertions, movements, and deletions.
- Re-translate only changed content occurrences.
- Preserve independently synchronized state for each translated
  post/language.
- Distinguish identical strings appearing in multiple widgets, blocks,
  or editor locations.
- Avoid relying on generated Elementor widget IDs or Gutenberg client
  IDs as permanent identities.
- Reuse existing translation cache and Action Scheduler
  infrastructure.
- Prevent stale background jobs from overwriting newer translations.
- Keep the manifest compact and versioned.

## 2. Proposed directory structure

```text
src/
└── re-translate/
    ├── class-re-translate.php
    ├── class-re-translate-manager.php
    ├── abstract-re-translate-task.php
    ├── class-re-translate-hash.php
    ├── class-re-translate-manifest.php
    ├── class-re-translate-change-detector.php
    ├── class-re-translate-matcher.php
    ├── class-re-translate-position.php
    ├── class-re-translate-target-resolver.php
    ├── class-re-translate-patcher.php
    ├── class-re-translate-job.php
    └── tasks/
        ├── abstract-re-translate-editor-task.php
        ├── class-re-translate-elementor-task.php
        ├── class-re-translate-gutenberg-task.php
        └── class-re-translate-classic-task.php
```

If the existing project uses a different naming/autoloading convention,
follow that convention rather than introducing a second one.

### File responsibilities

---

File Responsibility

---

`class-re-translate.php` Feature bootstrap and hook
registration

`class-re-translate-manager.php` Coordinates extraction, comparison,
change sets, and scheduling

`abstract-re-translate-task.php` Shared task contract and common
task lifecycle

`class-re-translate-hash.php` Generates normalized source and
target hashes

`class-re-translate-manifest.php` Reads, validates, migrates, and
writes target-post manifests

`class-re-translate-change-detector.php` Classifies insert, update, move,
delete, and unchanged occurrences

`class-re-translate-matcher.php` Matches previous and current source
occurrences

`class-re-translate-position.php` Normalizes and compares
editor-specific positions

`class-re-translate-target-resolver.php` Finds the corresponding occurrence
in the translated post

`class-re-translate-patcher.php` Applies insert, update, move, and
delete operations to target content

`class-re-translate-job.php` Validates and executes a queued
re-translation job

`tasks/abstract-re-translate-editor-task.php` Shared editor task methods

`tasks/class-re-translate-elementor-task.php` Elementor extraction, matching
hints, target resolution, and
patching

`tasks/class-re-translate-gutenberg-task.php` Gutenberg block-tree extraction,
matching hints, target resolution,
and patching

`tasks/class-re-translate-classic-task.php` Classic Editor content extraction,
matching hints, target resolution,
and patching

---

Do not force editor-specific logic into the base class. The base class
should define common contracts; each editor task should own its
editor-specific parsing and patching.

## 3. Manifest design

Store the manifest on each translated post using:

```php
_translatesense_translation_manifest
```

The translated post ID is the current post whose meta is being read or
written. Obtain the source post ID from the existing TranslateSense
source-post relationship meta. Obtain the language through the existing
Polylang integration.

### Recommended manifest shape

```php
$manifest = array(
    'version'  => 1,
    'packages' => array(
        'occurrence_a1' => array(
            'old_hash' => 'source_hash_last_synced',
            'new_hash' => 'source_hash_latest',

            'position' => array(
                'old' => 0,
                'new' => 2,
            ),

            'target' => array(
                'hash'  => 'translated_package_hash',
                'index' => 0,
            ),

            'translated' => false,
        ),
    ),
);
```

### Field meaning

---

Field Meaning

---

`version` Manifest schema version

`packages` Records keyed by a stable
TranslateSense occurrence reference

`old_hash` Source hash last successfully
synchronized to this target post

`new_hash` Latest source hash detected for
this occurrence

`position.old` Previous source occurrence position

`position.new` Current source occurrence position

`target.hash` Current translated package
hash/reference

`target.index` Current translated occurrence index

`translated` Whether the latest source state for
this occurrence has been
successfully synchronized

---

The manifest is per translated post. Do not store source post ID, target
post ID, or language inside it if those are already available from
existing post meta and Polylang.

### Deleted occurrence representation

When an occurrence disappears from the source, remove its `position` key
while retaining the record until target deletion succeeds:

```php
$manifest['packages']['occurrence_a1'] = array(
    'old_hash' => 'source_hash_last_synced',
    'new_hash' => '',
    'target'   => array(
        'hash'  => 'translated_package_hash',
        'index' => 0,
    ),
    'translated' => false,
);
```

Use `array_key_exists( 'position', $package )` to distinguish a missing
position key from a position whose value is `null`.

After the corresponding target occurrence has been successfully removed
and the target save has been verified, remove the deleted occurrence
record from the manifest.

### New occurrence representation

```php
$manifest['packages']['occurrence_new'] = array(
    'old_hash' => '',
    'new_hash' => 'new_source_hash',
    'position' => array(
        'old' => null,
        'new' => 3,
    ),
    'target' => array(
        'hash'  => '',
        'index' => null,
    ),
    'translated' => false,
);
```

## 4. Stable occurrence identity and duplicate content

A content hash identifies content, not an individual occurrence. The
same text can appear multiple times and have the same hash.

Use a stable internal occurrence reference as the manifest key, for
example:

```text
occurrence_a1
occurrence_a2
occurrence_a3
```

These are TranslateSense-managed references, not Elementor element IDs,
Gutenberg client IDs, or DOM IDs.

The matcher must preserve an occurrence reference when it confidently
matches a previous occurrence to a current occurrence. Use multiple
matching signals:

1.  Exact content hash.
2.  Editor type and structural node type.
3.  Parent/ancestor context.
4.  Field or attribute path.
5.  Previous and next sibling fingerprints.
6.  Previous and current hierarchical position.
7.  Similarity of surrounding structure.

Do not assume a flat index is a globally unique identity. It is a
position hint and can change after insertion, deletion, or movement.

### Matching stages

1.  Match exact unchanged occurrences with strong structural context.
2.  Match moved occurrences using content and structural evidence.
3.  Match updated occurrences using parent, field, sibling, and position
    evidence.
4.  Classify unmatched current occurrences as insertions.
5.  Classify unmatched previous occurrences as deletions.
6.  Mark ambiguous matches for safe fallback rather than guessing.

For more than two identical occurrences, maintain one occurrence record
per instance. A single duplicate key/value pair is not sufficient.

## 5. Hash service

`class-re-translate-hash.php` should centralize hash generation so every
editor task uses identical normalization rules.

Example interface:

```php
class TranslateSense_Re_Translate_Hash {

    /**
     * Generate a deterministic hash for source content.
     *
     * @param string $content Content to hash.
     * @return string
     */
    public function generate_source_hash( $content ) {
        $normalized = $this->normalize_content( $content );

        return hash( 'sha256', $normalized );
    }

    /**
     * Generate a deterministic hash for translated content.
     *
     * @param string $content Content to hash.
     * @return string
     */
    public function generate_target_hash( $content ) {
        $normalized = $this->normalize_content( $content );

        return hash( 'sha256', $normalized );
    }

    /**
     * Normalize content without changing its semantic meaning.
     *
     * @param string $content Content to normalize.
     * @return string
     */
    protected function normalize_content( $content ) {
        return trim( (string) $content );
    }
}
```

This is a starting contract, not a mandate to trim or otherwise
normalize all content identically. Define normalization according to the
existing package extraction rules. Do not normalize away meaningful
whitespace, HTML, shortcodes, placeholders, URLs, or attributes that
affect translation or rendering.

Use a cryptographic hash such as SHA-256. If the existing plugin already
has a canonical package-hash method, wrap or reuse it instead of
creating incompatible hashes.

Source hashes and target hashes serve different purposes:

- Source hash: detects changes to the original content.
- Target hash: locates or verifies the translated package according to
  the existing target package model.

Never assume source and translated hashes will be equal.

## 6. Abstract task design

The abstract base class should define the common workflow and require
editor-specific implementations.

```php
abstract class TranslateSense_Abstract_Re_Translate_Task {

    protected $hash;
    protected $manifest;
    protected $matcher;
    protected $position;

    public function __construct(
        $hash,
        $manifest,
        $matcher,
        $position
    ) {
        $this->hash     = $hash;
        $this->manifest = $manifest;
        $this->matcher = $matcher;
        $this->position = $position;
    }

    /**
     * Extract translatable occurrences from source content.
     *
     * @param int $post_id Source post ID.
     * @return array
     */
    abstract public function extract_source_occurrences( $post_id );

    /**
     * Extract corresponding occurrences from translated content.
     *
     * @param int $post_id Target post ID.
     * @return array
     */
    abstract public function extract_target_occurrences( $post_id );

    /**
     * Apply an update to one target occurrence.
     *
     * @param int   $target_post_id Target post ID.
     * @param array $occurrence     Matched occurrence data.
     * @param mixed $translation    Translation result.
     * @return bool|WP_Error
     */
    abstract public function update_target_occurrence(
        $target_post_id,
        $occurrence,
        $translation
    );

    /**
     * Insert a new target occurrence.
     *
     * @param int   $target_post_id Target post ID.
     * @param array $occurrence     Source occurrence data.
     * @param mixed $translation    Translation result.
     * @return bool|WP_Error
     */
    abstract public function insert_target_occurrence(
        $target_post_id,
        $occurrence,
        $translation
    );

    /**
     * Move a target occurrence.
     *
     * @param int   $target_post_id Target post ID.
     * @param array $occurrence     Matched occurrence data.
     * @return bool|WP_Error
     */
    abstract public function move_target_occurrence(
        $target_post_id,
        $occurrence
    );

    /**
     * Delete a target occurrence.
     *
     * @param int   $target_post_id Target post ID.
     * @param array $occurrence     Matched occurrence data.
     * @return bool|WP_Error
     */
    abstract public function delete_target_occurrence(
        $target_post_id,
        $occurrence
    );
}
```

The abstract class should also provide reusable protected helpers where
appropriate:

- Generate source and target hashes through the hash service.
- Validate occurrence records.
- Compare source hashes.
- Compare normalized positions.
- Build a change classification.
- Validate target post edit permissions before persistence.
- Return `WP_Error` for invalid or unsupported operations.

Avoid making the base class responsible for parsing Elementor JSON,
Gutenberg block trees, or Classic Editor HTML.

## 7. Change detection

Derive operations from manifest state; do not store a redundant `status`
or `operation` field.

```php
function get_change_type( $package ) {

    if ( ! array_key_exists( 'position', $package ) ) {
        return 'delete';
    }

    if ( '' === $package['old_hash'] ) {
        return 'insert';
    }

    $hash_changed = $package['old_hash'] !== $package['new_hash'];

    $position_changed =
        $package['position']['old'] !== $package['position']['new'];

    if ( $hash_changed && $position_changed ) {
        return 'update_move';
    }

    if ( $hash_changed ) {
        return 'update';
    }

    if ( $position_changed ) {
        return 'move';
    }

    return 'none';
}
```

Validate required keys and types before using this function. In
particular, distinguish a new occurrence, a deleted occurrence, and a
malformed record.

`translated` is a completion flag, not the sole change detector. If
hashes and positions are equal but `translated` is false, treat it as
pending recovery or inspect the failed job state; do not silently mark
it synchronized.

## 8. Source update workflow

Do not call AI providers from `save_post` or editor save hooks.

1.  Detect that the source post has been saved.
2.  Ignore autosaves, revisions, unsupported post types, and irrelevant
    updates.
3.  Extract the current source occurrences using the correct editor
    task.
4.  Load the previous source snapshot/manifest used by the existing
    plugin.
5.  Match old occurrences to current occurrences.
6.  Preserve stable occurrence references for confident matches.
7.  Create records for new occurrences.
8.  Remove `position` from records for deleted occurrences, retaining
    their old target mapping until deletion succeeds.
9.  For each translated target post, compare its own manifest against
    the latest source occurrence state.
10. Schedule only the required package operations.

Important: each translated post has its own `old_hash`. Do not use one
language's successful synchronization to advance another language's
state.

## 9. Target synchronization workflow

For each package job:

1.  Load the target post's manifest.
2.  Confirm that the occurrence still exists in the job's expected
    state.
3.  Confirm that the source's current hash still equals the job's
    expected source hash.
4.  Resolve the corresponding target occurrence using `target.hash`,
    `target.index`, and editor-specific structural context.
5.  For `insert` or `update`, obtain the translation through the
    existing translation engine/cache.
6.  For `move`, reposition the existing target occurrence without AI
    translation.
7.  For `delete`, remove the corresponding target occurrence.
8.  Save the target post using the existing editor-specific persistence
    mechanism.
9.  Verify that the save succeeded and the expected target occurrence
    can be resolved.
10. Only after successful persistence, update the manifest's old values
    and `translated` flag.
11. Persist the updated manifest.

For successful update/insert:

```php
$package['old_hash']   = $package['new_hash'];
$package['position']['old'] = $package['position']['new'];
$package['target']['hash']  = $new_target_hash;
$package['target']['index'] = $new_target_index;
$package['translated'] = true;
```

For successful move:

```php
$package['position']['old'] = $package['position']['new'];
$package['target']['index'] = $new_target_index;
$package['translated'] = true;
```

For successful deletion, remove the occurrence record only after target
deletion and save verification.

Do not advance `old_hash` or the old position before the target save
succeeds.

## 10. Editor-specific responsibilities

### Elementor

- Parse Elementor document data recursively.
- Use nested element paths and settings/repeater paths as position
  information.
- Do not rely on `_id` as a permanent identity.
- Preserve unrelated element settings and metadata when patching.
- Rebuild and serialize the document using the existing Elementor
  integration conventions.
- Verify that the target document can be loaded after saving.

### Gutenberg

- Parse the block tree recursively.
- Track nested block paths and the relevant attribute/inner-content
  occurrence.
- Do not rely on `clientId` as a persistent identity.
- Preserve block names, attributes, inner blocks, and non-translatable
  data.
- Use WordPress block serialization/parsing APIs already supported by
  the plugin where appropriate.
- Verify the resulting block structure after saving.

### Classic Editor

- Parse HTML into a structured representation.
- Identify text and translatable attribute occurrences without
  translating URLs, shortcodes, placeholders, or protected markup.
- Use a structural path and sibling context for matching.
- Avoid treating byte offsets as permanent identity; offsets are valid
  only for a particular content snapshot.
- Patch the smallest safe node and preserve unrelated markup.

## 11. Position representation

A flat integer index is sufficient only if the existing package
extractor uses a flat, stable ordered list and the index has a clearly
defined meaning.

For nested editors, use a normalized path internally, for example:

```php
// Elementor example.
array(
    'element_path' => array( 0, 1, 2 ),
    'field_path'   => array( 'settings', 'title' ),
);

// Gutenberg example.
array(
    'block_path' => array( 0, 2, 1 ),
    'field_path'  => array( 'attrs', 'content' ),
);

// Classic Editor example.
array(
    'node_path' => array( 0, 1, 3 ),
    'field_path' => 'text',
);
```

If the compact manifest must store integer positions, keep the richer
path in the transient change set or derive it from the current editor
extraction. Do not confuse a flattened package index with an editor's
actual structural path.

## 12. Background job safety

Use the existing Action Scheduler integration.

Every job should carry enough information to verify that it is still
valid, such as:

- Target post ID.
- Stable occurrence reference.
- Expected source hash.
- Expected source revision or job generation.
- Target language/translation context, obtained from the target post
  as needed.

Before applying a job, reload the current source and target state. If
the source hash has changed since the job was created, discard or
reschedule the stale job instead of saving its old translation.

Prevent two jobs from modifying the same target post concurrently. Use
the project's existing locking or queue-claim mechanism if available.

Do not assume a successful provider response means the target update
succeeded. Mark the manifest synchronized only after target persistence
and verification.

## 13. WordPress security and data integrity

- Verify capabilities before changing source or target posts.
- Use nonce checks for user-triggered admin actions and REST
  permission callbacks for REST endpoints.
- Validate post IDs and confirm the expected post type and
  source/target relationship.
- Use `sanitize_key()` only for keys that are genuinely key-like; do
  not use `sanitize_text_field()` to sanitize HTML content that must
  be preserved.
- Preserve allowed HTML with the plugin's established `wp_kses()`
  policy where HTML sanitization is required.
- Escape output at the point of rendering using the appropriate
  `esc_html()`, `esc_attr()`, `esc_url()`, or safe HTML output
  strategy.
- Use strict validation for manifest version, array shape, hashes,
  indexes, and occurrence references.
- Never trust queue payloads or manifest values as authorization.
- Avoid writing generated data into the plugin directory.
- Handle `update_post_meta()` failures and re-read critical state
  where necessary.
- Avoid overwriting concurrent manifest changes; serialize jobs per
  target post or use a compare-and-update strategy.

## 14. Manifest migration and recovery

The manifest must be versioned.

When reading a manifest:

1.  Check that it is an array.
2.  Validate `version`.
3.  Validate the `packages` array and each record.
4.  Migrate supported older versions.
5.  If the manifest is malformed or unsupported, do not guess at package
    identity.
6.  Use a safe full re-translation/rebuild flow or request manual
    recovery according to the plugin's existing UX.

Do not silently reset a valid manifest because one package record is
malformed. Log the issue and isolate the affected record where possible.

## 15. Recommended implementation order

1.  Add the feature bootstrap and register source-save detection hooks.
2.  Implement the hash service using existing hash normalization rules.
3.  Implement manifest read/write/validation and version migration.
4.  Implement the common abstract task contract.
5.  Implement editor-specific extraction for Elementor, Gutenberg, and
    Classic Editor.
6.  Implement occurrence matching and ambiguity handling.
7.  Implement change classification.
8.  Implement target resolution and patching.
9.  Integrate the existing translation cache and Action Scheduler.
10. Add stale-job checks, locking, persistence verification, and
    recovery.
11. Add tests for all editor types and synchronization edge cases.

## 16. Required test scenarios

---

Scenario Expected result

---

No source changes No translation job

One text value updated Only that occurrence is translated

One occurrence moved Target occurrence moves without AI

Text updated and moved Only that occurrence is translated
and moved

New widget/block/node Translate and insert it

Existing widget/block/node deleted Delete matching target occurrence

Same string appears twice Correct occurrence is updated
independently

Same string appears three or more All occurrences remain
times independently mapped

Source occurrence moves after Existing occurrence mappings remain
insertion correct

Target post has a different Resolve using target manifest and
structure structural context

Hindi succeeds, French fails Hindi advances; French remains
pending

Source changes while a job runs Stale job cannot overwrite newer
content

Target save fails Old hash and old position remain
unchanged

Translation provider fails Package remains unsynchronized and
retryable

Manifest is from an older version Migrate safely

Matching is ambiguous Do not patch the wrong occurrence;
use safe fallback

Target content was manually changed Detect conflict if target
verification is enabled

---

## 17. Final architecture principles

- Keep the manifest compact.
- Keep one manifest per translated post.
- Keep source synchronization state separate for every language.
- Use stable internal occurrence references, not content hashes or
  editor-generated IDs, as the manifest record identity.
- Use source hashes for change detection.
- Use target hashes and indexes for target lookup, not as permanent
  occurrence identity.
- Use position as a location hint, not as the only identity.
- Derive operations rather than storing redundant status fields.
- Retain deleted records until target deletion is confirmed.
- Reuse the existing translation engine, cache, Polylang integration,
  and Action Scheduler.
- Never mark a package synchronized before target persistence is
  verified.

The architecture should be introduced incrementally alongside the
existing translation flow. Keep full-page translation available as a
fallback for unsupported editor structures or ambiguous occurrence
matching.
