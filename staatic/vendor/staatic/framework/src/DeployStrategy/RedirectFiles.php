<?php

namespace Staatic\Framework\DeployStrategy;

use Staatic\Vendor\Psr\Log\LoggerInterface;
use Staatic\Framework\Result;
use Staatic\Framework\Util\MimeTypes;
final class RedirectFiles
{
    /**
     * @var int
     */
    private $numLeftOut = 0;
    /**
     * @var string|null
     */
    private $example;
    public static function isWritten(Result $result): bool
    {
        return $result->redirectUrl() === null || MimeTypes::isHtmlPath($result->url()->getPath());
    }
    public function leavesOut(Result $result): bool
    {
        if (self::isWritten($result)) {
            return \false;
        }
        $this->numLeftOut++;
        if ($this->example === null) {
            $this->example = sprintf("'%s' (redirects to '%s')", $result->url()->getPath(), $result->redirectUrl());
        }
        return \true;
    }
    public function log(LoggerInterface $logger, array $context): void
    {
        if ($this->numLeftOut === 0) {
            return;
        }
        $logger->info(sprintf('Left out %d %s under a path that is not an HTML page, for example %s: a file there would hold an HTML page instead of what its name says, so nothing is published under that path', $this->numLeftOut, $this->numLeftOut === 1 ? 'redirect' : 'redirects', $this->example), $context);
    }
}
