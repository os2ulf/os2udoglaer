# Image storage limits and cleanup

Image fields resize new uploads proportionally to fit **1920 × 1920** pixels,
limiting the longest edge to 1920 without cropping landscape, portrait or square images.
The educator image field retains its smaller **1584 × 700** limit. Small images
are not enlarged. Existing field minimum dimensions are retained to protect
images used in larger components. Drupal checks those minimums after resizing.
For example, a 4000 × 3000 photo becomes 1920 × 1440 and passes a 1920 × 1080
minimum; a portrait that becomes 1280 × 1920 does not pass that minimum. Fields
without minimum dimensions still accept smaller and portrait images.

Image fields accept uploads up to **10 MB**, with the existing **8 MB** limits
retained on user images and logos. Oversized uploads are rejected; the upload
size limit is not a guaranteed final encoded file size. JPEG quality is unchanged
and the cleanup command reads the current `system.image.gd.jpeg_quality` value.
These field settings apply to image fields, not images attached through generic
document fields. Rich-text image uploads are disabled in the exported editors.

In `config/sync`, the `*_flex_height` display styles scale to their configured width and let the
source aspect ratio determine the height. Portrait derivatives can exceed 1080
pixels in height. Other display styles fit within 1920 × 1080, with
component-specific crop sizes such as 1920 × 1080 for 16:9 heroes.
Generated dynamic styles disable upscaling. A targeted presave hook enforces the bounds
for generated dynamic styles, whose upstream generator otherwise writes an
unlimited height. The custom fixed-crop generators apply the same limits, and
hero/image generators use the pixel-density multiplier once. Existing responsive
image mappings have been updated to match their generated output sizes.

## Existing originals

Deploy the code and import configuration through the normal deployment first.
The module is already enabled; cleanup is deliberately not run during deployment
or cron. The command operates across the site's shared managed file table,
including images attached through generic file fields, in public/private storage.
It does not scan unmanaged disk files, remote storage or temporary file entities.

Start with a preview locally:

```sh
ddev drush os2uol:image-resize --limit=100
```

Before running the command on production, complete an environment backup in the
Upsun control panel that includes the database and uploaded files.
Inside the backend application's Upsun SSH shell, run:

```sh
# Read-only preview. --limit counts file records inspected.
/app/vendor/bin/drush os2uol:image-resize --limit=100

# Replace qualifying originals in a bounded batch.
/app/vendor/bin/drush os2uol:image-resize --apply --limit=100

# Continue using the last file ID printed by the previous batch.
/app/vendor/bin/drush os2uol:image-resize --apply --limit=100 --after=1234
```

Omit `--limit` to inspect all matching records in one run. The command defaults to
the same **1920 × 1920** bounding box as uploads. Use `--max-width` and
`--max-height` to override those defaults for a particular run. A preview reports
candidate dimensions and original bytes; exact savings are reported on apply.
Run during a quiet period, avoiding concurrent file replacement/content edits.

The command:

- Handles static JPEG, PNG and WebP files, preserving format and transparency.
- Only processes images exceeding the requested dimensions; rerunning with the
  same bounds does not repeatedly recompress successful images.
- Checks minimum dimensions on every image field using the original, including
  historical revisions. If resizing would break any minimum, both preview and
  apply report the reason and leave that file unchanged. These images need
  individual review or replacement; the command never stretches or crops them
  to force them under the cap.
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
- Leaves GIF, SVG, animated PNG/WebP, non-images, corrupt/missing files and
  JPEGs with EXIF rotation unchanged. Normalise EXIF orientation separately
  before retrying those JPEGs. JPEG processing requires GD and the PHP EXIF
  extension. Skips/errors are printed and produce exit status 1.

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
transparency, aspect ratios, minimum-size protection, animation/orientation skips,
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
