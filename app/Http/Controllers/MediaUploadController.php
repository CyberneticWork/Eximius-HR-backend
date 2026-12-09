<?php

namespace App\Http\Controllers;

use App\Services\CyberneticAdminAuth;
use App\Services\FirebaseStorageService;
use App\Support\SafeUpload;
use Illuminate\Http\Request;

class MediaUploadController extends Controller
{
    public function __construct(
        private FirebaseStorageService $firebase,
        private CyberneticAdminAuth $cyberneticAuth,
    ) {
    }

    public function status()
    {
        return response()->json(['configured' => $this->firebase->isConfigured()]);
    }

    /**
     * Public proxy for Firebase Storage files (logos / profile photos).
     * Browsers often get 402/CORS on direct firebasestorage.googleapis.com links.
     */
    public function proxy(Request $request)
    {
        $url = trim((string) $request->query('u', ''));
        if ($url === '' || !preg_match('#^https://(firebasestorage\.googleapis\.com|storage\.googleapis\.com)/#i', $url)) {
            return response()->json(['message' => 'Invalid media URL'], 422);
        }

        if ($this->firebase->isConfigured() && !$this->firebase->isOurFirebaseUrl($url)) {
            return response()->json(['message' => 'Invalid media URL'], 422);
        }

        if (!$this->firebase->isConfigured()) {
            return redirect()->away($url);
        }

        $image = $this->firebase->fetchByPublicUrl($url);
        if (!$image) {
            // Direct Firebase links often 402/CORS in the browser when billing/rules block
            // public reads — return a clear API error instead of a useless redirect.
            return response()->json([
                'message' => 'Could not retrieve this Firebase file via the service account. Check that GCP billing is active and the object exists.',
            ], 502);
        }

        if (SafeUpload::activeContentType($image['type'] ?? '')) {
            return response()->json(['message' => 'This file type cannot be displayed.'], 415);
        }

        return response($image['body'], 200)
            ->header('Content-Type', $image['type'])
            ->header('X-Content-Type-Options', 'nosniff')
            ->header('Cache-Control', 'public, max-age=3600');
    }

    public function store(Request $request)
    {
        $signedIn = (bool) $request->user();
        if (!$this->cyberneticAuth->checkRequest($request) && !$signedIn) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $request->validate([
            'file' => 'required|file|max:20480|mimes:'.SafeUpload::RULE,
            'folder' => 'nullable|string|max:120',
        ]);

        $upload = $request->file('file');
        $bytes = (string) file_get_contents($upload->getRealPath());
        if (!SafeUpload::accepts($upload->getMimeType(), $bytes)) {
            return response()->json(['message' => 'This file type is not allowed.'], 422);
        }

        if (!$this->firebase->isConfigured()) {
            return response()->json(['message' => 'Firebase is not configured on the server.'], 503);
        }

        $folder = $request->input('folder') ?: 'hr';
        $folder = preg_replace('/[^a-zA-Z0-9_\/\-]/', '', $folder) ?: 'hr';

        try {
            $url = $this->firebase->upload($request->file('file'), $folder);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        return response()->json(['url' => $url]);
    }

    /**
     * JSON/base64 upload fallback when browser multipart POST is dropped (Network Error).
     */
    public function storeBase64(Request $request)
    {
        $signedIn = (bool) $request->user();
        if (!$this->cyberneticAuth->checkRequest($request) && !$signedIn) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $request->validate([
            'file_base64' => 'required|string',
            'file_name' => 'nullable|string|max:255',
            'mime' => 'nullable|string|max:120',
            'folder' => 'nullable|string|max:120',
        ]);

        $raw = (string) $request->input('file_base64');
        if (preg_match('/^data:([^;]+);base64,(.+)$/s', $raw, $m)) {
            $mime = $m[1] ?: 'application/octet-stream';
            $raw = $m[2];
        } else {
            $mime = $request->input('mime') ?: 'application/octet-stream';
        }

        $binary = base64_decode($raw, true);
        if ($binary === false || $binary === '') {
            return response()->json(['message' => 'Invalid base64 file data.'], 422);
        }
        if (strlen($binary) > 20 * 1024 * 1024) {
            return response()->json(['message' => 'File too large (max 20MB).'], 422);
        }
        if (!SafeUpload::accepts($mime, $binary)) {
            return response()->json(['message' => 'This file type is not allowed.'], 422);
        }

        if (!$this->firebase->isConfigured()) {
            return response()->json(['message' => 'Firebase is not configured on the server.'], 503);
        }

        $folder = $request->input('folder') ?: 'hr';
        $folder = preg_replace('/[^a-zA-Z0-9_\/\-]/', '', $folder) ?: 'hr';
        $name = preg_replace('/[^\w.\-]+/', '_', (string) ($request->input('file_name') ?: 'upload.bin')) ?: 'upload.bin';

        $tmp = tempnam(sys_get_temp_dir(), 'fbup');
        if ($tmp === false) {
            return response()->json(['message' => 'Could not create temp file.'], 500);
        }
        file_put_contents($tmp, $binary);

        try {
            $uploaded = new \Illuminate\Http\UploadedFile(
                $tmp,
                $name,
                $mime,
                null,
                true
            );
            $url = $this->firebase->upload($uploaded, $folder);
        } catch (\Throwable $e) {
            @unlink($tmp);

            return response()->json(['message' => $e->getMessage()], 502);
        }
        @unlink($tmp);

        return response()->json(['url' => $url]);
    }
}
