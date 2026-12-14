# Image storage limits and cleanup

Image fields resize new uploads proportionally to fit **1920 × 1080** pixels.
The educator image field retains its smaller **1584 × 700** limit. Drupal
checks each field's existing minimum dimensions after resizing. For a hero
field with a 1920 × 1080 minimum, a 3200 × 1800 image fits at 1920 × 1080.
A 4000 × 3000 photo becomes 1440 × 1080 and falls below the required width.
Fields without a minimum can accept square and portrait images up to 1080 px tall.

Image fields accept uploads up to **10 MB**, with the existing **8 MB** limits
retained on user images and logos. Oversized uploads are rejected; the upload
size limit is not a guaranteed final encoded file size. JPEG quality is unchanged
and the cleanup command reads the current `system.image.gd.jpeg_quality` value.
These field settings apply to image fields, not images attached through generic
document fields. Rich-text image uploads are disabled in the exported editors.

In `config/sync`, the `*_flex_height`, `wide` and `isg_image_scale_*` display
styles use the source aspect ratio to determine height. For example, the
1920-wide generated style serves a 1920 × 1440 source at its original dimensions.
The exported `wide` and generated scale styles disable upscaling. The generator
enables upscaling when it creates a new scale style. Set `upscale: false` on
new `isg_image_scale_*` styles before committing the export. The configuration
test checks this setting, the 1920-pixel width limit and the null height.
Fixed crops fit within 1920 × 1080, and the
hero/image generators use the pixel-density multiplier once. Existing responsive
image mappings have been updated to match their generated output sizes.

## Existing originals

Deploy the code and import configuration through the normal deployment first.
The module is already enabled; cleanup is deliberately not run during deployment
or cron. The command operates across the site's shared managed file table,
including images attached through generic file fields, in public/private storage.
It does not scan unmanaged disk files, remote storage or temporary file entities.

After deployment, complete an environment backup in the Upsun control panel
that includes the database and uploaded files. Then run the cleanup once in
the backend application's Upsun SSH shell.

```sh
/app/vendor/bin/drush os2uol:image-resize --apply
```

The command reads up to 50 records at a time and advances automatically until it
has inspected all matching records. It prints the totals at the end. For an
optional local preview, run `ddev drush os2uol:image-resize --limit=100`.

For existing originals the command selects files **wider than 1920 px, taller
than 1080 px, or larger than 10 MiB**. Use `--max-width` and `--max-height`
to change the preferred display box. Preview reports the initial target and
original byte count. Apply uses the encoded size to refine the dimensions
until the output fits the byte target or reaches a field minimum.
Run during a quiet period, avoiding concurrent file replacement/content edits.

The command:

- Handles JPEG, static PNG/WebP, and static or animated GIF. GIF processing uses
  `gifsicle` to preserve animation frames, timings, looping and transparency.
  JPEG processing retains the EXIF display orientation. Reported pixel sizes
  and Drupal field and crop coordinates use the encoded axes.
- Checks minimum dimensions on every referencing image field, including
  historical revisions. If the preferred size is too small, the command scales
  proportionally to satisfy the strictest width and height requirements. For
  example, a 16667 × 5333 banner with a 1584 × 700 field minimum becomes
  2188 × 700. If an oversized original is already at or below a required edge,
  the command keeps it at its current size and reports the field minimums.
- Replaces an original only if the verified output is smaller in bytes. Files
  that would grow are reported and left unchanged, even if oversized in pixels.
- Retains file IDs, URIs, references and access settings.
- Updates image-field dimensions in current content and all stored revisions,
  plus crop/focal-point coordinates, without resaving or publishing content.
- Updates the managed file size and invalidates caches and that image's style
  derivatives. Derivatives regenerate on demand.
- Uses one-image-at-a-time processing and checks PHP memory before decoding.
  A compressed 60 MB file may require far more memory to decode. Skipped images
  can be retried separately with a higher CLI PHP memory limit.
- Leaves SVG, animated PNG/WebP, non-images and corrupt/missing files unchanged.
  JPEG processing requires GD and the PHP EXIF extension. Processing errors
  are printed and produce exit status 1.

Allow free space on the uploads mount for one encoded output at a time. The
command writes it beside the original and verifies it before replacement. During
the database update, a temporary hard link keeps the original bytes available
for rollback without copying them. The command releases that link as soon as the
update commits. If the mount refuses the link, the command skips the image and
reports an error.

A failed metadata update rolls back the transaction and restores the original at
its URI. If the process is killed, inspect the affected file and its metadata
before resuming. A leftover `.os2uol-resize-*` contains temporary output and
`.os2uol-original-<file ID>` retains the original. Use the pre-run Upsun backup
if the database and files need to be restored together.

Replacements retain their URLs. Browser/CDN caches may continue serving an older
copy until expiry or a separate purge. The existing cron cleanup of style files
older than 30 days remains in place. Changing style configuration alone does not
resize originals; use this command to reclaim their disk space.

## Verification

Tests use PHPUnit 12, already declared in the project's `require-dev` dependencies.
From the project root, with Composer development dependencies installed, run:

```sh
ddev exec vendor/bin/phpunit -c webroot/modules/custom/os2uol_image/phpunit.xml.dist --testsuite unit
```

The unit suite checks actual JPEG/PNG/WebP processing, unchanged JPEG quality,
transparency, aspect ratios, minimum-size protection, EXIF orientation,
memory checks, upload/display configuration, generated style bounds and
responsive-style dependencies. It does not boot Drupal or access the database.

Run the PHPUnit application integration suite in DDEV:

```sh
ddev exec vendor/bin/phpunit -c webroot/modules/custom/os2uol_image/phpunit.xml.dist --testsuite integration
```

Or run both suites using `--testsuite unit,integration`. The default suite is
`unit`, so running without `--testsuite` does not boot the application.

The integration tests boot the locally installed Drupal application and require
its normal project database/configuration. They are PHPUnit `TestCase` tests,
not Drupal `KernelTestBase` tests, so no additional `drupal/core-dev` dependency
is needed. They skip outside DDEV (`IS_DDEV_PROJECT=true`). Each test uses
disposable files and a rolled-back database transaction. Coverage includes
preview/apply, metadata and focal points across revisions, historical minimums,
file sizes/URIs, permissions and database/filesystem recovery after a simulated
save failure, plus Drupal's actual dimension upload validator.

If the current vendor directory does not have PHPUnit installed, a temporary
runner can verify these suites without changing installed dependencies. Use the
PHPUnit version from `composer.lock` (currently 12.5.38):

```sh
ddev exec curl -fsSL https://phar.phpunit.de/phpunit-12.5.38.phar -o /tmp/os2uol-phpunit.phar
ddev exec php /tmp/os2uol-phpunit.phar -c webroot/modules/custom/os2uol_image/phpunit.xml.dist --testsuite unit,integration
```

Test against the Drupal/Drush versions in `composer.lock` before production
rollout if the local installed dependencies differ from that lock file.
