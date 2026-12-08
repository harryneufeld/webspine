<?php
declare(strict_types=1);
namespace Webspine;
/** One file a visitor uploaded. The name and client type are untrusted; use mediaType() for checks. */
final class UploadedFile {
    public readonly string $name;
    private bool $moved = false;
    /**
     * @param string $path Temporary file. Request::fromGlobals() passes only paths PHP confirmed as uploads.
     * @param bool $fromUpload True for PHP uploads, which are moved with move_uploaded_file().
     */
    public function __construct(
        private readonly string $path, string $name, public readonly int $size,
        public readonly string $clientType = '', private readonly bool $fromUpload = false,
    ) {
        if ($size < 0) throw new \InvalidArgumentException('Invalid upload size.');
        $this->name = self::displayName($name);
    }
    /** Media type detected from the content with fileinfo; never the browser's claim. */
    public function mediaType(): string {
        if (!class_exists(\finfo::class)) throw new \RuntimeException('Uploads need the PHP fileinfo extension.');
        $type = (new \finfo(FILEINFO_MIME_TYPE))->file($this->path());
        return is_string($type) && $type !== '' ? strtolower($type) : 'application/octet-stream';
    }
    public function sha256(): string {
        $hash = hash_file('sha256', $this->path());
        if ($hash === false) throw new \RuntimeException('Cannot read upload.');
        return $hash;
    }
    /** Move to an absolute target once. The caller chooses a private path; never one below public/. */
    public function moveTo(string $target): void {
        $path = $this->path();
        $ok = $this->fromUpload ? move_uploaded_file($path, $target) : rename($path, $target);
        if (!$ok) throw new \RuntimeException('Cannot move upload.');
        $this->moved = true;
    }
    private function path(): string {
        if ($this->moved) throw new \LogicException('The upload was already moved.');
        return $this->path;
    }
    /** File name for display or a mail attachment: no directories, controls or invalid UTF-8; at most 200 bytes. */
    private static function displayName(string $name): string {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[\x00-\x1f\x7f"\/\\\\]/', '', $name) ?? '';
        if (!preg_match('//u', $name)) $name = '';
        if (strlen($name) > 200) {
            $name = substr($name, 0, 200);
            while ($name !== '' && !preg_match('//u', $name)) $name = substr($name, 0, -1);
        }
        $name = trim($name, " .");
        return $name === '' ? 'upload' : $name;
    }
}
