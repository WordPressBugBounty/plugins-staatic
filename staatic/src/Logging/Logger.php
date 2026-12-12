<?php

declare(strict_types=1);

namespace Staatic\WordPress\Logging;

use Stringable;
use Staatic\Vendor\Psr\Log\LoggerInterface as PsrLoggerInterface;
use Staatic\Vendor\Psr\Log\LogLevel;
use Staatic\Framework\Logger\LoggerTrait;
use Staatic\WordPress\Bootstrap;
use Throwable;

final class Logger implements \Staatic\WordPress\Logging\LoggerInterface
{
    /**
     * @var PsrLoggerInterface
     */
    private $databaseLogger;

    /**
     * @var PsrLoggerInterface
     */
    private $consoleLogger;

    /**
     * @var bool
     */
    private $consoleLoggerEnabled = \false;

    /**
     * @var bool
     */
    private $databaseLoggerEnabled = \true;

    use LoggerTrait;

    private const LOG_LEVELS_ORDERED = [
        LogLevel::DEBUG,
        LogLevel::INFO,
        LogLevel::NOTICE,
        LogLevel::WARNING,
        LogLevel::ERROR,
        LogLevel::CRITICAL,
        LogLevel::ALERT,
        LogLevel::EMERGENCY
    ];

    /**
     * @var int
     */
    private $minimumLevelIndex;

    /**
     * @var mixed[]
     */
    private $context = [];

    public function __construct(
        PsrLoggerInterface $databaseLogger,
        PsrLoggerInterface $consoleLogger,
        string $minimumLevel = LogLevel::DEBUG,
        bool $consoleLoggerEnabled = \false,
        bool $databaseLoggerEnabled = \true
    )
    {
        $this->databaseLogger = $databaseLogger;
        $this->consoleLogger = $consoleLogger;
        $this->consoleLoggerEnabled = $consoleLoggerEnabled;
        $this->databaseLoggerEnabled = $databaseLoggerEnabled;
        $this->minimumLevelIndex = array_search($minimumLevel, self::LOG_LEVELS_ORDERED);
    }

    /**
     * @param string|Stringable $message
     * @param mixed[] $context
     */
    public function log($level, $message, $context = array()): void
    {
        if (!$this->shouldHandle($level)) {
            return;
        }
        $context = array_merge($this->context, $context);
        if (Bootstrap::instance()->isDebug()) {
            $context = array_merge($this->getSourceContext(), [
                'memory' => memory_get_usage()
            ], $context);
        }
        if (isset($context['failure'])) {
            $context['failure'] = $context['failure'] instanceof Throwable ? $this->describeFailure(
                $context['failure']
            ) : (string) $context['failure'];
        }
        if ($this->consoleLoggerEnabled) {
            $this->consoleLogger->log($level, $message, $context);
        }
        if ($this->databaseLoggerEnabled) {
            $this->databaseLogger->log($level, $message, $context);
        }
    }

    /**
     * Format the exception chain without the call arguments that PHP includes in its own traces.
     */
    private function describeFailure(Throwable $failure): string
    {
        $parts = [];
        for ($current = $failure; $current !== null; $current = $current->getPrevious()) {
            $lines = [
                sprintf(
                    '%s: %s in %s:%d',
                    get_class($current),
                    $current->getMessage(),
                    $current->getFile(),
                    $current->getLine()
                ),
                'Stack trace:'
            ];
            foreach ($current->getTrace() as $index => $frame) {
                $lines[] = sprintf(
                    '#%d %s: %s%s%s()',
                    $index,
                    isset($frame['file']) ? $frame['file'] . '(' . ($frame['line'] ?? 0) . ')' : '[internal function]',
                    $frame['class'] ?? '',
                    $frame['type'] ?? '',
                    $frame['function'] ?? ''
                );
            }
            $lines[] = sprintf('#%d {main}', count($current->getTrace()));
            $parts[] = implode("\n", $lines);
        }

        return implode("\n\nNext ", array_reverse($parts));
    }

    private function shouldHandle($level): bool
    {
        $levelIndex = array_search($level, self::LOG_LEVELS_ORDERED);

        return $levelIndex >= $this->minimumLevelIndex;
    }

    public function consoleLoggerEnabled(): bool
    {
        return $this->consoleLoggerEnabled;
    }

    public function enableConsoleLogger(): void
    {
        $this->consoleLoggerEnabled = \true;
    }

    public function disableConsoleLogger(): void
    {
        $this->consoleLoggerEnabled = \false;
    }

    public function databaseLoggerEnabled(): bool
    {
        return $this->databaseLoggerEnabled;
    }

    public function enableDatabaseLogger(): void
    {
        $this->databaseLoggerEnabled = \true;
    }

    public function disableDatabaseLogger(): void
    {
        $this->databaseLoggerEnabled = \false;
    }

    /**
     * @param mixed[] $context
     */
    public function changeContext($context): void
    {
        $this->context = $context;
    }
}
