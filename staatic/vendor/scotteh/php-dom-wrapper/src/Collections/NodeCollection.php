<?php

declare (strict_types=1);
namespace Staatic\Vendor\DOMWrap\Collections;

use Countable;
use ArrayAccess;
use RecursiveIterator;
use ReturnTypeWillChange;
use RecursiveIteratorIterator;

class NodeCollection implements Countable, ArrayAccess, RecursiveIterator
{
    /**
     * @var mixed[]
     */
    protected $nodes = [];
    public function __construct(?iterable $nodes = null)
    {
        if (!is_iterable($nodes)) {
            $nodes = [];
        }
        foreach ($nodes as $node) {
            $this->nodes[] = $node;
        }
    }
    public function count(): int
    {
        return count($this->nodes);
    }
    /**
     * @param mixed $offset
     */
    public function offsetExists($offset): bool
    {
        return isset($this->nodes[$offset]);
    }
    /**
     * @param mixed $offset
     * @return mixed
     */
    #[ReturnTypeWillChange]
    public function offsetGet($offset)
    {
        return isset($this->nodes[$offset]) ? $this->nodes[$offset] : null;
    }
    /**
     * @param mixed $offset
     * @param mixed $value
     */
    public function offsetSet($offset, $value): void
    {
        if (is_null($offset)) {
            $this->nodes[] = $value;
        } else {
            $this->nodes[$offset] = $value;
        }
    }
    /**
     * @param mixed $offset
     */
    public function offsetUnset($offset): void
    {
        unset($this->nodes[$offset]);
    }
    public function getRecursiveIterator(): RecursiveIteratorIterator
    {
        return new RecursiveIteratorIterator($this, RecursiveIteratorIterator::SELF_FIRST);
    }
    public function getChildren(): RecursiveIterator
    {
        $nodes = [];
        if ($this->valid()) {
            $nodes = $this->current()->childNodes;
        }
        return new static($nodes);
    }
    public function hasChildren(): bool
    {
        if ($this->valid()) {
            return $this->current()->hasChildNodes();
        }
        return \false;
    }
    /**
     * @return mixed
     */
    #[ReturnTypeWillChange]
    public function current()
    {
        return current($this->nodes);
    }
    /**
     * @return mixed
     */
    #[ReturnTypeWillChange]
    public function key()
    {
        return key($this->nodes);
    }
    public function next(): void
    {
        next($this->nodes);
    }
    public function rewind(): void
    {
        reset($this->nodes);
    }
    public function valid(): bool
    {
        return key($this->nodes) !== null;
    }
}
