<?php

namespace App\Support;

class SafeUpload
{
    public const RULE = 'jpg,jpeg,png,gif,webp,pdf,doc,docx,xls,xlsx';

    private const MIME_TYPES = [
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
        'application/pdf',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];

    public static function accepts(?string $mime, string $bytes): bool
    {
        $mime = strtolower(trim(explode(';', (string) $mime)[0]));
        if (!in_array($mime, self::MIME_TYPES, true)) {
            return false;
        }

        $head = ltrim(substr($bytes, 0, 512));
        if ($head !== '' && preg_match('/^(\x00)?\s*(<\?php|<\s*(!doctype|html|script|svg)|<svg)/i', $head)) {
            return false;
        }

        return true;
    }

    public static function activeContentType(?string $mime): bool
    {
        $mime = strtolower(trim(explode(';', (string) $mime)[0]));

        return (bool) preg_match(
            '#^(text/html|image/svg\+xml|application/javascript|text/javascript|application/xhtml\+xml|text/xml|application/xml)#',
            $mime
        );
    }
}
