<?php

namespace App\Http\Controllers;

use App\Services\CyberneticAdminAuth;
use App\Services\FirebaseStorageService;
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

        if (!$this->firebase->isConfigured()) {
            return redirect()->away($url);
        }

        $image = $this->firebase->fetchByPublicUrl($url);
        if (!$image) {
            return redirect()->away($url);
        }

        return response($image['body'], 200)
            ->header('Content-Type', $image['type'])
            ->header('Cache-Control', 'public, max-age=3600');
    }

    public function store(Request $request)
    {
        $signedIn = (bool) $request->user('sanctum');
        if (!$this->cyberneticAuth->checkRequest($request) && !$signedIn) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        if (!$this->firebase->isConfigured()) {
            return response()->json(['message' => 'Firebase is not configured on the server.'], 503);
        }

        $request->validate([
            'file' => 'required|file|max:20480',
            'folder' => 'nullable|string|max:120',
        ]);

        $folder = $request->input('folder') ?: 'hr';
        $folder = preg_replace('/[^a-zA-Z0-9_\/\-]/', '', $folder) ?: 'hr';

        try {
            $url = $this->firebase->upload($request->file('file'), $folder);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        return response()->json(['url' => $url]);
    }
}
