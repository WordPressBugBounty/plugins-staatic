<?php

namespace Staatic\Framework\ConfigGenerator;

use Staatic\Framework\Result;
use Staatic\Framework\Util\MimeTypes;
abstract class AbstractConfigGenerator implements ConfigGeneratorInterface
{
    /**
     * @param Result $result
     */
    protected function hasNonStandardMimeType($result): bool
    {
        if (!$result->mimeType()) {
            return \false;
        }
        $mimeTypes = MimeTypes::forPath($result->url()->getPath());
        if ($mimeTypes !== null) {
            return !in_array($result->mimeType(), $mimeTypes);
        }
        return $result->mimeType() !== 'text/html';
    }
    /**
     * @param Result $result
     */
    protected function hasNonUtf8Charset($result): bool
    {
        if (!$result->charset()) {
            return \false;
        }
        $charset = str_replace('-', '', strtolower($result->charset()));
        return $charset !== 'utf8';
    }
}
