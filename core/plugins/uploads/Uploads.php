<?php
declare(strict_types=1);
namespace Webspine\Uploads;
use Webspine\UploadedFile;

/** Private upload storage with deletion dates; the bundled implementation is UploadStore. */
interface Uploads {
    public function install(): void;
    public function store(UploadedFile $file, string $form, string $ref, int $keepDays, ?int $now = null): StoredUpload;
    public function find(string $id): ?StoredUpload;
    /** @return list<StoredUpload> */
    public function forRef(string $ref): array;
    public function delete(string $id, string $reason = 'used', ?int $now = null): bool;
    public function erase(string $ref, ?int $now = null): int;
    public function prune(?int $now = null, int $limit = 1000): array;
    public function diagnostics(?int $now = null): array;
    public function health(int $maxRequest, ?int $now = null): array;
}
