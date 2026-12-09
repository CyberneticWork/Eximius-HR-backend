<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class FirebaseStorageService
{
    public function isConfigured(): bool
    {
        return $this->bucket() !== '' && $this->serviceAccount() !== null;
    }

    public function upload(UploadedFile $file, string $folder = 'hr'): string
    {
        if (!$this->isConfigured()) {
            throw new \RuntimeException('Firebase Storage is not configured.');
        }

        $safe = preg_replace('/[^\w.\-]+/', '_', $file->getClientOriginalName() ?: 'file') ?: 'file';
        $destination = trim($folder, '/') . '/' . time() . '-' . Str::uuid() . '-' . $safe;
        $token = (string) Str::uuid();
        $access = $this->accessToken();
        $bucket = $this->bucket();
        $mime = $file->getMimeType() ?: 'application/octet-stream';
        $path = $file->getRealPath();
        if (!$path || !is_readable($path)) {
            throw new \RuntimeException('Uploaded file could not be read on the server.');
        }

        $bytes = file_get_contents($path);
        if ($bytes === false) {
            throw new \RuntimeException('Uploaded file could not be read on the server.');
        }

        $errors = [];
        $usedBucket = $bucket;
        $uploaded = false;
        foreach ($this->bucketAliases() as $tryBucket) {
            // Prefer simple media upload (avoids loading huge multipart buffers).
            $response = $this->http()
                ->timeout(120)
                ->withToken($access)
                ->withHeaders([
                    'Content-Type' => $mime,
                    'x-goog-meta-firebaseStorageDownloadTokens' => $token,
                ])
                ->withBody($bytes, $mime)
                ->post(
                    'https://storage.googleapis.com/upload/storage/v1/b/'
                    . rawurlencode($tryBucket)
                    . '/o?uploadType=media&name=' . rawurlencode($destination)
                );

            if (!$response->successful()) {
                // Fallback to legacy multipart/related metadata upload.
                $boundary = 'hrfb' . bin2hex(random_bytes(6));
                $meta = json_encode([
                    'name' => $destination,
                    'contentType' => $mime,
                    'metadata' => [
                        'firebaseStorageDownloadTokens' => $token,
                    ],
                ]);
                $body = "--{$boundary}\r\n"
                    . "Content-Type: application/json; charset=UTF-8\r\n\r\n"
                    . $meta . "\r\n"
                    . "--{$boundary}\r\n"
                    . "Content-Type: {$mime}\r\n\r\n"
                    . $bytes . "\r\n"
                    . "--{$boundary}--";

                $response = $this->http()
                    ->timeout(120)
                    ->withToken($access)
                    ->withBody($body, "multipart/related; boundary={$boundary}")
                    ->post(
                        'https://storage.googleapis.com/upload/storage/v1/b/'
                        . rawurlencode($tryBucket)
                        . '/o?uploadType=multipart'
                    );
            }

            if ($response->successful()) {
                $usedBucket = $tryBucket;
                $uploaded = true;
                break;
            }

            $errors[] = $tryBucket . ': ' . $this->friendlyGcsError($response->body(), $response->status());
            // Billing / permission failures will not succeed on an alias — stop early.
            if (in_array($response->status(), [401, 402, 403], true)) {
                break;
            }
        }

        if (!$uploaded) {
            throw new \RuntimeException('Firebase upload failed: ' . implode(' | ', $errors));
        }

        $encoded = rawurlencode($destination);

        return "https://firebasestorage.googleapis.com/v0/b/{$usedBucket}/o/{$encoded}?alt=media&token={$token}";
    }

    public function storeFile(UploadedFile $file, string $folder = 'hr'): string
    {
        if (!$this->isConfigured()) {
            throw new \RuntimeException('Firebase Storage is not configured. All images and documents must be uploaded to Firebase.');
        }

        return $this->upload($file, $folder);
    }

    public function serviceAccountPayload(): ?array
    {
        return $this->serviceAccount();
    }

    /**
     * Download an object via the service account (bypasses public token / 402 browser failures).
     *
     * @return array{body:string,type:string}|null
     */
    public function fetchByPublicUrl(string $url): ?array
    {
        if (!$this->isConfigured()) {
            return null;
        }

        $object = $this->objectPathFromUrl($url);
        if ($object === null) {
            return null;
        }

        try {
            $access = $this->accessToken();
            foreach ($this->bucketAliasesFromUrl($url) as $tryBucket) {
                $response = $this->http()
                    ->timeout(60)
                    ->withToken($access)
                    ->get(
                        'https://storage.googleapis.com/storage/v1/b/'
                        . rawurlencode($tryBucket)
                        . '/o/'
                        . rawurlencode($object)
                        . '?alt=media'
                    );

                if ($response->successful()) {
                    $type = $response->header('Content-Type') ?: 'application/octet-stream';

                    return [
                        'body' => $response->body(),
                        'type' => $type,
                    ];
                }
            }

            return null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return list<string>
     */
    private function bucketAliasesFromUrl(string $url): array
    {
        $aliases = $this->bucketAliases();
        if (preg_match('#/b/([^/]+)/o/#i', $url, $m)) {
            $fromUrl = rawurldecode($m[1]);
            array_unshift($aliases, $fromUrl);
        }

        return array_values(array_unique(array_filter($aliases)));
    }

    public function isOurFirebaseUrl(string $url): bool
    {
        $value = strtolower(trim($url));
        $bucket = strtolower($this->bucket());
        if ($value === '' || $bucket === '') {
            return false;
        }

        if (!str_contains($value, 'firebasestorage.googleapis.com') && !str_contains($value, 'storage.googleapis.com')) {
            return false;
        }
        foreach ($this->bucketAliases() as $alias) {
            $a = strtolower($alias);
            if (str_contains($value, $a) || str_contains($value, strtolower(rawurlencode($alias)))) {
                return true;
            }
        }

        return str_contains($value, $bucket) || str_contains($value, strtolower(rawurlencode($this->bucket())));
    }

    private function objectPathFromUrl(string $url): ?string
    {
        $value = trim($url);
        if ($value === '') {
            return null;
        }

        // https://firebasestorage.googleapis.com/v0/b/{bucket}/o/{encodedObject}?alt=media&token=...
        if (preg_match('#/o/([^?]+)#', $value, $m)) {
            $object = rawurldecode($m[1]);
            $known = $this->bucketAliases();
            if ($known !== []) {
                $hay = strtolower($value);
                $match = false;
                foreach ($known as $alias) {
                    if (str_contains($hay, strtolower($alias))) {
                        $match = true;
                        break;
                    }
                }
                // Still allow URLs that name any bucket from this service account project.
                if (!$match && preg_match('#/b/([^/]+)/o/#i', $value, $bm)) {
                    $urlBucket = strtolower(rawurldecode($bm[1]));
                    foreach ($known as $alias) {
                        $project = explode('.', strtolower($alias))[0] ?? '';
                        if ($project !== '' && str_starts_with($urlBucket, $project)) {
                            $match = true;
                            break;
                        }
                    }
                }
                if (!$match) {
                    return null;
                }
            }

            return $object;
        }

        return null;
    }

    private function bucket(): string
    {
        $bucket = trim((string) config('services.firebase.storage_bucket'), " \t\n\r\0\x0B\"'");
        // New Firebase default bucket host; GCS upload API accepts both.
        return $bucket;
    }

    /**
     * Alternate bucket id used by older Firebase projects (gs://project.appspot.com).
     */
    private function bucketAliases(): array
    {
        $primary = $this->bucket();
        if ($primary === '') {
            return [];
        }
        $aliases = [$primary];
        if (str_ends_with($primary, '.firebasestorage.app')) {
            $project = substr($primary, 0, -strlen('.firebasestorage.app'));
            $aliases[] = $project . '.appspot.com';
        } elseif (str_ends_with($primary, '.appspot.com')) {
            $project = substr($primary, 0, -strlen('.appspot.com'));
            $aliases[] = $project . '.firebasestorage.app';
        }

        return array_values(array_unique($aliases));
    }

    private function serviceAccount(): ?array
    {
        $path = trim((string) config('services.firebase.service_account_path'));
        if ($path !== '') {
            $full = $this->resolveAccountPath($path);
            if ($full && is_readable($full)) {
                $data = json_decode((string) file_get_contents($full), true);
                if (is_array($data) && !empty($data['client_email']) && !empty($data['private_key'])) {
                    return $this->normalizeServiceAccount($data);
                }
            }
        }

        $raw = trim((string) config('services.firebase.service_account_json'));
        if ($raw === '') {
            return null;
        }
        $raw = trim($raw, "\"'");
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            $data = json_decode(str_replace('\\n', "\n", $raw), true);
        }
        if (!is_array($data) || empty($data['client_email']) || empty($data['private_key'])) {
            return null;
        }

        return $this->normalizeServiceAccount($data);
    }

    private function normalizeServiceAccount(array $data): array
    {
        // Single-quoted .env values keep literal \n — openssl_sign needs real newlines.
        if (!empty($data['private_key']) && is_string($data['private_key'])) {
            $data['private_key'] = str_replace(["\\n", "\r\n", "\r"], ["\n", "\n", "\n"], $data['private_key']);
        }

        return $data;
    }

    private function resolveAccountPath(string $path): ?string
    {
        if (preg_match('/^[A-Za-z]:[\\\\\/]/', $path) || str_starts_with($path, '/')) {
            return $path;
        }

        $fromBase = base_path($path);
        if (is_readable($fromBase)) {
            return $fromBase;
        }

        $fromStorage = storage_path($path);
        return is_readable($fromStorage) ? $fromStorage : $fromBase;
    }

    private function accessToken(): string
    {
        try {
            return Cache::remember('firebase_storage_access_token', 3000, fn () => $this->fetchAccessToken());
        } catch (\Throwable) {
            // DB/redis cache may be down locally — still allow uploads.
            return $this->fetchAccessToken();
        }
    }

    private function fetchAccessToken(): string
    {
        $sa = $this->serviceAccount();
        if (!$sa) {
            throw new \RuntimeException('Firebase service account is missing.');
        }
        $now = time();
        $header = $this->b64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claims = $this->b64url(json_encode([
            'iss' => $sa['client_email'],
            'scope' => 'https://www.googleapis.com/auth/devstorage.full_control',
            'aud' => 'https://oauth2.googleapis.com/token',
            'iat' => $now,
            'exp' => $now + 3600,
        ]));
        $unsigned = $header . '.' . $claims;
        $ok = openssl_sign($unsigned, $signature, $sa['private_key'], OPENSSL_ALGO_SHA256);
        if (!$ok) {
            throw new \RuntimeException('Could not sign Firebase JWT.');
        }
        $jwt = $unsigned . '.' . $this->b64url($signature);
        $response = $this->http()->asForm()->post('https://oauth2.googleapis.com/token', [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $jwt,
        ]);
        if (!$response->successful() || !$response->json('access_token')) {
            throw new \RuntimeException('Firebase token failed: ' . $response->body());
        }

        return (string) $response->json('access_token');
    }

    private function http()
    {
        $ca = storage_path('certs/cacert.pem');
        $options = is_readable($ca) ? ['verify' => $ca] : [];

        return Http::withOptions($options);
    }

    private function friendlyGcsError(string $body, int $status = 0): string
    {
        $json = json_decode($body, true);
        $message = is_array($json)
            ? (string) data_get($json, 'error.message', $body)
            : $body;
        $message = trim($message) !== '' ? trim($message) : ('HTTP ' . $status);

        if (stripos($message, 'billing') !== false || stripos($message, 'delinquent') !== false) {
            return $message
                . ' Re-enable billing for the Firebase/GCP project that owns this Storage bucket, then retry.';
        }

        return $message;
    }

    private function b64url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
