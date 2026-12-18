<?php

namespace Staatic\Framework\Util;

final class MimeTypes
{
    private const DEFAULT_MIME_TYPES = ['apng' => ['image/apng'], 'avif' => ['image/avif'], 'bmp' => ['image/bmp', 'image/x-ms-bmp'], 'gif' => ['image/gif'], 'ico' => ['image/x-icon', 'image/vnd.microsoft.icon'], 'cur' => ['image/x-icon', 'image/vnd.microsoft.icon'], 'jpg' => ['image/jpeg'], 'jpeg' => ['image/jpeg'], 'png' => ['image/png'], 'svg' => ['image/svg+xml'], 'tif' => ['image/tiff'], 'tiff' => ['image/tiff'], 'webp' => ['image/webp'], 'atom' => ['application/atom+xml'], 'rss' => ['application/rss+xml'], 'eot' => ['application/vnd.ms-fontobject'], 'otf' => ['font/otf'], 'ttf' => ['font/ttf'], 'woff' => ['font/woff', 'application/font-woff'], 'woff2' => ['font/woff2', 'application/font-woff2'], 'mp3' => ['audio/mpeg'], 'm4a' => ['audio/mp4', 'audio/x-m4a'], 'aac' => ['audio/aac', 'audio/x-aac'], 'ogg' => ['audio/ogg'], 'wav' => ['audio/wav', 'audio/x-wav', 'audio/wave'], 'flac' => ['audio/flac', 'audio/x-flac'], 'weba' => ['audio/webm'], 'mid' => ['audio/midi'], 'midi' => ['audio/midi'], 'aiff' => ['audio/aiff', 'audio/x-aiff'], 'ra' => ['audio/x-realaudio'], 'wma' => ['audio/x-ms-wma'], 'mp4' => ['video/mp4'], 'm4v' => ['video/x-m4v', 'video/mp4'], 'webm' => ['video/webm'], 'mov' => ['video/quicktime'], 'pdf' => ['application/pdf'], 'doc' => ['application/msword'], 'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'], 'xls' => ['application/vnd.ms-excel'], 'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'], 'ppt' => ['application/vnd.ms-powerpoint'], 'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation'], 'rtf' => ['application/rtf'], 'odt' => ['application/vnd.oasis.opendocument.text'], 'ods' => ['application/vnd.oasis.opendocument.spreadsheet'], 'odp' => ['application/vnd.oasis.opendocument.presentation'], 'odg' => ['application/vnd.oasis.opendocument.graphics'], 'epub' => ['application/epub+zip'], 'zip' => ['application/zip'], 'gz' => ['application/gzip', 'application/x-gzip'], 'tar' => ['application/x-tar'], '7z' => ['application/x-7z-compressed'], 'rar' => ['application/vnd.rar', 'application/x-rar-compressed'], 'css' => ['text/css'], 'js' => ['application/javascript', 'application/x-javascript', 'application/ecmascript', 'application/x-ecmascript', 'text/javascript', 'text/x-javascript', 'text/ecmascript', 'text/x-ecmascript'], 'txt' => ['text/plain'], 'xml' => ['application/xml', 'text/xml'], 'xsl' => ['application/xslt+xml'], 'json' => ['application/json'], 'csv' => ['text/csv'], 'yaml' => ['application/x-yaml', 'text/yaml', 'application/yaml'], 'wasm' => ['application/wasm']];
    public static function forPath(string $uriPath): ?array
    {
        $extension = strtolower(pathinfo($uriPath, \PATHINFO_EXTENSION));
        return $extension !== '' && isset(self::DEFAULT_MIME_TYPES[$extension]) ? self::DEFAULT_MIME_TYPES[$extension] : null;
    }
    public static function isHtmlPath(string $uriPath): bool
    {
        if ($uriPath === '' || substr($uriPath, -1) === '/') {
            return \true;
        }
        return self::forPath($uriPath) === null;
    }
}
