<?php

declare(strict_types=1);

namespace GraphQL\Utils;

use function array_slice;
use function count;
use function implode;
use function preg_split;
use function strlen;
use function strspn;
use function substr;
use function trim;

class BlockString
{
    /**
     * Produces the value of a block string from its parsed raw value, similar to
     * Coffeescript's block string, Python's docstring trim or Ruby's strip_heredoc.
     *
     * This implements the GraphQL spec's BlockStringValue() static algorithm.
     *
     * Runs in time linear in the length of the raw value: indentation is measured
     * on bytes (it only ever consists of ASCII spaces) and blank lines are removed
     * by slicing once instead of shifting the array line by line.
     */
    public static function value($rawString)
    {
        // Expand a block string's raw value into independent lines.
        $lines = preg_split("/\\r\\n|[\\n\\r]/", $rawString);

        // Remove common indentation from all lines but first.
        $commonIndent = null;
        $linesLength  = count($lines);

        for ($i = 1; $i < $linesLength; $i++) {
            $line   = $lines[$i];
            $indent = self::leadingWhitespace($line);

            if ($indent >= strlen($line) ||
                ($commonIndent !== null && $indent >= $commonIndent)
            ) {
                continue;
            }

            $commonIndent = $indent;
            if ($commonIndent === 0) {
                break;
            }
        }

        if ($commonIndent) {
            for ($i = 1; $i < $linesLength; $i++) {
                // The indentation is made of single-byte spaces, so a byte offset is a character offset here.
                $lines[$i] = (string) substr($lines[$i], $commonIndent);
            }
        }

        // Remove leading and trailing blank lines.
        $start = 0;
        while ($start < $linesLength && trim($lines[$start], " \t") === '') {
            $start++;
        }
        $end = $linesLength;
        while ($end > $start && trim($lines[$end - 1], " \t") === '') {
            $end--;
        }

        // Return a string of the lines joined with U+000A.
        return implode("\n", array_slice($lines, $start, $end - $start));
    }

    /**
     * Counts the leading spaces of a line in one pass.
     */
    private static function leadingWhitespace($str)
    {
        return strspn($str, ' ');
    }
}
