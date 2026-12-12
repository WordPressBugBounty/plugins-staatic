<?php

declare(strict_types=1);

namespace Staatic\WordPress\Publication;

use Throwable;
use wpdb;

final class RunnerLock
{
    /**
     * @var wpdb
     */
    private $wpdb;

    /** The site name captured when the pass acquires its lock.
     * @var string|null */
    private $name;

    public function __construct(wpdb $wpdb)
    {
        $this->wpdb = $wpdb;
    }

    /** Null indicates that the connection could not use named locks. */
    public function acquire(int $wait): ?bool
    {
        if ($this->name !== null) {
            return \false;
        }
        $name = $this->siteLockName();
        $acquired = $this->query('SELECT GET_LOCK(%s, %d)', $name, $wait);
        if ($acquired === \true) {
            $this->name = $name;
        }

        return $acquired;
    }

    public function isHeldByThisConnection(): bool
    {
        return $this->name !== null && $this->query('SELECT IS_USED_LOCK(%s) = CONNECTION_ID()', $this->name) === \true;
    }

    public function release(): void
    {
        if ($this->name !== null) {
            // The server checks session ownership and releases in the same statement.
            $this->query('SELECT RELEASE_LOCK(%s)', $this->name);
            $this->name = null;
        }
    }

    public function isFree(): ?bool
    {
        return $this->query('SELECT IS_FREE_LOCK(%s)', $this->name ?? $this->siteLockName());
    }

    private function siteLockName(): string
    {
        return 'staatic_bp_' . substr(md5(\DB_NAME . '|' . $this->wpdb->prefix), 0, 32);
    }

    private function query(string $sql, ...$args): ?bool
    {
        $suppressed = $this->wpdb->suppress_errors(\true);

        try {
            $value = $this->wpdb->get_var($this->wpdb->prepare($sql, ...$args));
            if ($this->wpdb->last_error !== '') {
                return null;
            }
            if ($value === '1' || $value === 1) {
                return \true;
            }
            if ($value === '0' || $value === 0) {
                return \false;
            }

            return null;
        } catch (Throwable $e) {
            return null;
        } finally {
            $this->wpdb->suppress_errors($suppressed);
        }
    }
}
