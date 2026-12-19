<?php

declare(strict_types=1);

namespace GraphQL\Language;

use GraphQL\Utils\Utils;
use function count;
use function is_string;
use function mb_strlen;
use function max;
use function ord;
use function strlen;

class Source
{
    /** @var string */
    public $body;

    /** @var int */
    public $length;

    /** @var string */
    public $name;

    /** @var SourceLocation */
    public $locationOffset;

    /**
     * A representation of source input to GraphQL.
     * `name` and `locationOffset` are optional. They are useful for clients who
     * store GraphQL documents in source files; for example, if the GraphQL input
     * starts at line 40 in a file named Foo.graphql, it might be useful for name to
     * be "Foo.graphql" and location to be `{ line: 40, column: 0 }`.
     * line and column in locationOffset are 1-indexed
     *
     * @param string      $body
     * @param string|null $name
     */
    public function __construct($body, $name = null, ?SourceLocation $location = null)
    {
        Utils::invariant(
            is_string($body),
            'GraphQL query body is expected to be string, but got ' . Utils::getVariableType($body)
        );

        $this->body           = $body;
        $this->length         = mb_strlen($body, 'UTF-8');
        $this->name           = $name === '' || $name === null ? 'GraphQL request' : $name;
        $this->locationOffset = $location ?? new SourceLocation(1, 1);

        Utils::invariant(
            $this->locationOffset->line > 0,
            'line in locationOffset is 1-indexed and must be positive'
        );
        Utils::invariant(
            $this->locationOffset->column > 0,
            'column in locationOffset is 1-indexed and must be positive'
        );
    }

    /**
     * @param int $position
     *
     * @return SourceLocation
     */
    public function getLocation($position)
    {
        $position = max(0, (int) $position);

        // Start from the closest checkpoint at or before the position, so that locating
        // many errors in a large document does not rescan the body from its start each time,
        // and no list of every line terminator is ever built.
        $checkpoint = $this->closestLocationCheckpoint($position);
        [$line, $lineStart] = $this->scanLocation($checkpoint, $position, true);

        return new SourceLocation($line, $position + 1 - $lineStart);
    }

    /**
     * Distance in characters between two location checkpoints.
     */
    private const LOCATION_CHECKPOINT_INTERVAL = 4096;

    /**
     * Scan states [character position, byte position, line, character position of the line start],
     * ordered by position, recorded every LOCATION_CHECKPOINT_INTERVAL characters while scanning.
     *
     * @var int[][]|null
     */
    private $locationCheckpoints;

    /**
     * @return int[]
     */
    private function closestLocationCheckpoint(int $position) : array
    {
        if ($this->locationCheckpoints === null) {
            $this->locationCheckpoints = [[0, 0, 1, 0]];
        }

        $low  = 0;
        $high = count($this->locationCheckpoints) - 1;
        while ($low < $high) {
            $middle = ($low + $high + 1) >> 1;
            if ($this->locationCheckpoints[$middle][0] <= $position) {
                $low = $middle;
            } else {
                $high = $middle - 1;
            }
        }

        return $this->locationCheckpoints[$low];
    }

    /**
     * Advances from a scan state to a character position. Line terminators are \r\n, \n, \r,
     * U+2028 and U+2029, as in the GraphQL specification. \r\n counts once only when both
     * characters lie before the position.
     *
     * @param int[] $state
     *
     * @return int[] [line, character position of the line start]
     */
    private function scanLocation(array $state, int $position, bool $record) : array
    {
        [$char, $byte, $line, $lineStart] = $state;
        $body                             = $this->body;
        $byteLength                       = strlen($body);
        $lastCheckpoint                   = $this->locationCheckpoints[count($this->locationCheckpoints) - 1][0];

        while ($char < $position && $byte < $byteLength) {
            if ($record && $char >= $lastCheckpoint + self::LOCATION_CHECKPOINT_INTERVAL) {
                $this->locationCheckpoints[] = [$char, $byte, $line, $lineStart];
                $lastCheckpoint              = $char;
            }

            $ord = ord($body[$byte]);
            if ($ord === 0x0D) {
                if ($char + 1 < $position && $byte + 1 < $byteLength && $body[$byte + 1] === "\n") {
                    $char += 2;
                    $byte += 2;
                } else {
                    $char += 1;
                    $byte += 1;
                }
                $line     += 1;
                $lineStart = $char;
                continue;
            }

            if ($ord === 0x0A) {
                $char     += 1;
                $byte     += 1;
                $line     += 1;
                $lineStart = $char;
                continue;
            }

            if ($ord === 0xE2 &&
                $byte + 2 < $byteLength &&
                ord($body[$byte + 1]) === 0x80 &&
                (ord($body[$byte + 2]) === 0xA8 || ord($body[$byte + 2]) === 0xA9)
            ) {
                $char     += 1;
                $byte     += 3;
                $line     += 1;
                $lineStart = $char;
                continue;
            }

            if ($ord < 0x80) {
                $byte += 1;
            } elseif ($ord < 0xE0) {
                $byte += 2;
            } elseif ($ord < 0xF0) {
                $byte += 3;
            } else {
                $byte += 4;
            }
            $char += 1;
        }

        return [$line, $lineStart];
    }
}
