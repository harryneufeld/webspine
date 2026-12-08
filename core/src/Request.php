<?php
declare(strict_types=1);
namespace Webspine;
/** Immutable HTTP input; route-specific validation and authorization remain explicit. */
final class Request {
    public const MAX_BODY = 65536;
    /** Highest allowed uploads.max_request_bytes. */
    public const MAX_UPLOAD_REQUEST = 104857600;
    private const MAX_FIELDS = 100;
    public readonly string $method;
    public readonly string $path;
    private readonly array $query;
    private readonly array $headers;
    /**
     * @param ?array $fields Fields PHP parsed from a multipart body; null for every other request.
     * @param array<string,list<UploadedFile>> $files Uploads of a multipart body by field name.
     */
    public function __construct(
        string $method, public readonly string $uri, array $headers = [],
        public readonly string $body = '', public readonly ?string $remoteAddress = null,
        private readonly ?array $fields = null, private readonly array $files = [],
    ) {
        $this->method = strtoupper($method);
        if (!preg_match('/^[A-Z]+$/D', $this->method) || !str_starts_with($uri, '/') || str_starts_with($uri, '//') || str_contains($uri, '#') || preg_match('/[\x00-\x20\x7f]/', $uri)) throw new HttpError(400, 'Invalid request URI or method.');
        $parts = parse_url($uri);
        if ($parts === false) throw new HttpError(400, 'Invalid request URI.');
        $rawPath = $parts['path'] ?? '/';
        if (preg_match('/%(?![a-f0-9]{2})/i', $rawPath)) throw new HttpError(400, 'Invalid path encoding.');
        $this->path = rawurldecode($rawPath);
        if (preg_match('/[\x00-\x1f\x7f]/', $this->path)) throw new HttpError(400, 'Invalid request path.');
        $query = $parts['query'] ?? '';
        if (strlen($query) > 8192) throw new HttpError(414, 'Query string too long.');
        $this->query = self::parameters($query);
        $normalized = [];
        foreach ($headers as $name => $value) {
            if (!is_string($name) || !is_string($value) || !preg_match("/^[!#$%&'*+.^_`|~0-9A-Za-z-]+$/D", $name) || preg_match('/[\x00-\x1f\x7f]/', $value)) throw new HttpError(400, 'Invalid request header.');
            $normalized[strtolower($name)] = trim($value);
        }
        $this->headers = $normalized;
        if (strlen($body) > self::MAX_BODY) throw new HttpError(413, 'Request body too large.');
        if ($fields !== null || $files) {
            if ($this->mediaType() !== 'multipart/form-data' || $body !== '') throw new \InvalidArgumentException('Parsed fields and files need a multipart request without a raw body.');
            if (self::leaves($fields ?? [], 0) > self::fieldLimit()) throw new HttpError(400, 'Too many parameters.');
            foreach ($files as $name => $list) {
                if (!is_string($name) || !is_array($list) || !$list || !array_is_list($list)) throw new \InvalidArgumentException('Files must map field names to lists of uploads.');
                foreach ($list as $file) if (!$file instanceof UploadedFile) throw new \InvalidArgumentException('Files must map field names to lists of uploads.');
            }
        }
    }
    /**
     * Read the current PHP request. With $maxUpload above 0, a multipart/form-data POST up to that
     * many bytes is accepted as PHP parsed it; every other body stays limited to MAX_BODY.
     */
    public static function fromGlobals(int $maxUpload = 0): self {
        if ($maxUpload !== 0 && ($maxUpload <= self::MAX_BODY || $maxUpload > self::MAX_UPLOAD_REQUEST)) throw new \InvalidArgumentException('Invalid upload request limit.');
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) $headers[str_replace('_', '-', substr($key, 5))] = (string) $value;
        }
        foreach (['CONTENT_TYPE','CONTENT_LENGTH'] as $key) if (isset($_SERVER[$key]) && $_SERVER[$key] !== '') $headers[str_replace('_', '-', $key)] = (string) $_SERVER[$key];
        $length = $_SERVER['CONTENT_LENGTH'] ?? null;
        if ($length === '') $length = null;
        if ($length !== null && !preg_match('/^[0-9]+$/D', (string) $length)) throw new HttpError(400, 'Invalid content length.');
        $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $type = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
        if ($maxUpload > 0 && $type === 'multipart/form-data' && strtoupper($method) === 'POST') {
            // PHP has already parsed this body into $_POST and $_FILES, and php://input is empty.
            if ($length === null) throw new HttpError(411, 'Content length required.');
            $postLimit = self::iniBytes((string) ini_get('post_max_size'));
            // Above post_max_size PHP leaves $_POST and $_FILES empty instead of failing.
            if ((float) $length > $maxUpload || ($postLimit > 0 && (float) $length > $postLimit)) throw new HttpError(413, 'Request body too large.');
            return new self($method, $_SERVER['REQUEST_URI'] ?? '/', $headers, '', $_SERVER['REMOTE_ADDR'] ?? null, $_POST, self::uploads($_FILES));
        }
        if ($length !== null && (float) $length > self::MAX_BODY) throw new HttpError(413, 'Request body too large.');
        $body = file_get_contents('php://input', false, null, 0, self::MAX_BODY + 1);
        if ($body === false) throw new HttpError(400, 'Cannot read request body.');
        return new self($method, $_SERVER['REQUEST_URI'] ?? '/', $headers, $body, $_SERVER['REMOTE_ADDR'] ?? null);
    }
    /** The configured multipart limit, uploads.max_request_bytes; 0 (the default) keeps uploads off. */
    public static function uploadLimit(array $config): int {
        $uploads = $config['uploads'] ?? [];
        $value = is_array($uploads) ? ($uploads['max_request_bytes'] ?? 0) : null;
        if (!is_int($value) || ($value !== 0 && ($value <= self::MAX_BODY || $value > self::MAX_UPLOAD_REQUEST))) throw new \InvalidArgumentException('Configure uploads.max_request_bytes as 0 or an integer above 65536 and at most 104857600.');
        return $value;
    }
    /** A PHP size setting such as 8M in bytes; 0 for unlimited or unreadable values. */
    public static function iniBytes(string $value): int {
        if (!preg_match('/^\s*([0-9]+)\s*([kmg]?)\s*$/iD', $value, $m)) return 0;
        return (int) $m[1] * match (strtolower($m[2])) { 'k' => 1024, 'm' => 1048576, 'g' => 1073741824, default => 1 };
    }
    public function query(?string $name = null, mixed $default = null): mixed { return $name === null ? $this->query : ($this->query[$name] ?? $default); }
    public function header(string $name, ?string $default = null): ?string { return $this->headers[strtolower($name)] ?? $default; }
    public function headers(): array { return $this->headers; }
    public function form(): array {
        if ($this->mediaType() === 'multipart/form-data') {
            if ($this->fields === null) throw new HttpError(415, 'Uploads are not enabled; use application/x-www-form-urlencoded.');
            return $this->fields;
        }
        if ($this->mediaType() !== 'application/x-www-form-urlencoded') throw new HttpError(415, 'Use application/x-www-form-urlencoded, or multipart/form-data when uploads are enabled.');
        return self::parameters($this->body);
    }
    /** @return array<string,list<UploadedFile>> Uploads by field name; empty file inputs are left out. */
    public function files(): array { return $this->files; }
    public function json(): array {
        if ($this->mediaType() !== 'application/json') throw new HttpError(415, 'Use application/json.');
        try { $value = json_decode($this->body, true, 16, JSON_THROW_ON_ERROR); }
        catch (\JsonException) { throw new HttpError(400, 'Invalid JSON body.'); }
        if (!is_array($value) || !str_starts_with(ltrim($this->body), '{')) throw new HttpError(400, 'JSON body must be an object.');
        return $value;
    }
    private function mediaType(): string { return strtolower(trim(explode(';', $this->header('Content-Type', ''))[0])); }
    private static function parameters(string $input): array {
        if (preg_match('/%(?![a-f0-9]{2})/i', $input)) throw new HttpError(400, 'Invalid parameter encoding.');
        // Reject before PHP can silently truncate at max_input_vars.
        if ($input !== '' && substr_count($input, '&') + 1 > self::fieldLimit()) throw new HttpError(400, 'Too many parameters.');
        $warning = false;
        set_error_handler(static function () use (&$warning): bool { $warning = true; return true; });
        try { parse_str($input, $values); } finally { restore_error_handler(); }
        if ($warning) throw new HttpError(400, 'Invalid or overly nested parameters.');
        return $values;
    }
    private static function fieldLimit(): int { return min(self::MAX_FIELDS, max(0, (int) ini_get('max_input_vars'))); }
    private static function leaves(array $values, int $depth): int {
        if ($depth > 8) throw new HttpError(400, 'Invalid or overly nested parameters.');
        $count = 0;
        foreach ($values as $value) {
            if (is_array($value)) $count += self::leaves($value, $depth + 1);
            elseif (is_string($value)) $count++;
            else throw new HttpError(400, 'Invalid parameter value.');
        }
        return $count;
    }
    /** @return array<string,list<UploadedFile>> */
    private static function uploads(array $files): array {
        $uploads = [];
        foreach ($files as $name => $entry) {
            if (!is_string($name) || !is_array($entry) || !isset($entry['error'], $entry['tmp_name'], $entry['name'], $entry['size'])) throw new HttpError(400, 'Invalid upload.');
            // A field is name="cv" (one file) or name="docs[]" (a list); deeper nesting is refused.
            $list = is_array($entry['error']);
            if ($list && !array_is_list($entry['error'])) throw new HttpError(400, 'Invalid upload field.');
            foreach ($list ? array_keys($entry['error']) : [null] as $key) {
                $part = [];
                foreach (['error','tmp_name','name','size','type'] as $property) $part[$property] = $key === null ? ($entry[$property] ?? '') : ($entry[$property][$key] ?? null);
                if (!is_int($part['error']) || !is_string($part['tmp_name']) || !is_string($part['name']) || !is_int($part['size'])) throw new HttpError(400, 'Invalid upload field.');
                if ($part['error'] === UPLOAD_ERR_NO_FILE) continue;
                if (in_array($part['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) throw new HttpError(413, 'Uploaded file too large.');
                if ($part['error'] === UPLOAD_ERR_PARTIAL) throw new HttpError(400, 'Upload incomplete.');
                if ($part['error'] !== UPLOAD_ERR_OK) throw new \RuntimeException('PHP could not store an upload (error ' . $part['error'] . ').');
                if (!is_uploaded_file($part['tmp_name'])) throw new HttpError(400, 'Invalid upload.');
                $uploads[$name][] = new UploadedFile($part['tmp_name'], $part['name'], $part['size'], is_string($part['type']) ? $part['type'] : '', true);
            }
        }
        return $uploads;
    }
}
