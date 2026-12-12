<?php

namespace Staatic\Crawler\DomParser;

use DOMDocument;
use DOMNode;
use Staatic\Vendor\DOMWrap\Document;
final class DomWrapDocument extends Document
{
    public function __construct(string $version = '1.0', string $encoding = 'UTF-8')
    {
        parent::__construct($version, $encoding);
        $this->registerNodeClass('DOMDocument', self::class);
    }
    /**
     * @param DOMNode|null $node
     * @return string|false
     */
    public function saveHTML($node = null)
    {
        return DOMDocument::saveHTML($node);
    }
}
