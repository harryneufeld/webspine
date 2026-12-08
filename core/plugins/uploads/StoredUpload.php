<?php
declare(strict_types=1);
namespace Webspine\Uploads;

/** A kept upload: its record and the absolute path of its private file. */
final class StoredUpload {
    public function __construct(
        public readonly string $id, public readonly string $form, public readonly string $ref,
        public readonly string $name, public readonly string $mediaType, public readonly int $size,
        public readonly string $sha256, public readonly int $createdAt, public readonly int $expiresAt,
        public readonly string $path,
    ) {}
    /** Metadata without the path, for listings and access requests. */
    public function toArray(): array {
        return ['id'=>$this->id, 'form'=>$this->form, 'ref'=>$this->ref, 'name'=>$this->name, 'media_type'=>$this->mediaType,
            'size'=>$this->size, 'sha256'=>$this->sha256, 'created_at'=>gmdate('c', $this->createdAt), 'expires_at'=>gmdate('c', $this->expiresAt)];
    }
}
