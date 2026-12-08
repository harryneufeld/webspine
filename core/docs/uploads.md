# Uploads plugin

`uploads` is an optional bundled API 1 plugin that keeps accepted files privately,
records each one with a deletion date, and deletes them again: after use, when they
expire, or for one submission on request. It builds on
[upload requests](requests.md#uploads) and the guard's
[file rules](forms.md#file-uploads).

## Setup

```php
// config/local.php
'plugins' => ['uploads'],
'uploads' => ['max_request_bytes' => 6 * 1024 * 1024],
```

```sh
php core/bin/console.php uploads:install
php core/bin/console.php uploads:health
```

Set PHP's `post_max_size` and `upload_max_filesize` to at least
`max_request_bytes`, and `max_file_uploads` above the number of files a form
allows; `uploads:health` warns when they are lower. Uploads also need the
`fileinfo` extension. Files live in `storage/uploads/files/` without extensions,
records in `storage/uploads/uploads.sqlite`. Both stay outside `public/` and are
never served.

## Keeping a file

In the form handler, after the guard accepted the submission:

```php
use Webspine\Uploads\Uploads;

$store = $app->services->get(Uploads::class);
$ref = bin2hex(random_bytes(8)); // Your reference for this submission.
foreach ($form->files['cv'] ?? [] as $file) {
    $upload = $store->store($file, 'application', $ref, keepDays: 180);
}
$queue->enqueue('application.notify', 1, ['ref' => $ref]);
```

`store()` moves the file into private storage and returns a `StoredUpload` with
`id`, `name`, `mediaType`, `size`, `sha256`, `createdAt`, `expiresAt` and the
absolute `path`. Queue jobs carry only the reference or ids; job payloads are
limited to 64 KiB.

The reference groups the files of one submission. Use your own id such as a
random value or a ticket number, never an e-mail address: references appear in
commands and listings. Allowed are letters, digits, `.`, `:`, `-` and `_`, at
most 100.

To send a file by mail and delete it afterwards, in the queue handler:

```php
use Webspine\Contracts\{Attachment, MailMessage};

$uploads = $store->forRef($job->payload['ref']);
$attachments = array_map(fn($u) => Attachment::fromFile($u->path, $u->name, $u->mediaType), $uploads);
$mail->sendMessage(new MailMessage(to: $owner, subject: 'New application', text: $text, attachments: $attachments));
foreach ($uploads as $upload) $store->delete($upload->id); // Reason "used".
```

Mail attachments are at most 10 MiB each and 20 MiB per message.

## Deletion

| When | How | Logged reason |
|---|---|---|
| The file was used | `$store->delete($id)` | `used` |
| Its date passed | `uploads:prune`, e.g. daily from cron | `expired` |
| Someone asks for erasure | `uploads:erase <ref>` or `$store->erase($ref)` | `erased` |

Schedule pruning with an absolute path, as the site's runtime user:

```cron
17 3 * * * /usr/bin/php /srv/example/core/bin/console.php uploads:prune
```

Each run deletes up to 1,000 expired uploads, files without a record that are
older than a day (left by an interrupted store), and deletion log rows older than
365 days. The log keeps only the upload id, form, reason and dates, never names,
references or content. The database uses `secure_delete`, so deleted records are
overwritten.

## Commands

| Command | Purpose |
|---|---|
| `uploads:install` | Create private storage explicitly |
| `uploads:status` | Counts, bytes, expired uploads, last prune, missing and stray files |
| `uploads:health` | Status plus warnings; exits 1 when any warning is present |
| `uploads:prune` | Delete expired uploads, stray files and old log rows |
| `uploads:list <ref>` | Show what is kept for a reference, for an access request |
| `uploads:erase <ref>` | Delete everything kept for a reference |

Health warnings: `overdue_uploads` (expired for over a day, so pruning is not
running), `missing_files`, `orphan_files`, `uploads_disabled`,
`php_file_uploads_off`, `php_post_max_size_below_limit`,
`php_upload_max_filesize_below_limit` and `php_fileinfo_missing`.

## Data protection

Uploaded documents such as CVs are personal data. Choose `keepDays` for the
purpose and name the period in the site's privacy policy; for job applications
in Germany, about six months after the decision is common. Delete files once they
are no longer needed rather than waiting for the date.

The plugin deletes only its own copies. Mail that carried a file stays in the
recipients' mailboxes, and backups of `storage/` keep their own copies until they
rotate. Those need their own retention. Responding to access or erasure requests
remains the operator's task; the commands above cover the files this plugin keeps.
