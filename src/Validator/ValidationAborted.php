<?php

declare(strict_types=1);

namespace GraphQL\Validator;

use Exception;

/**
 * Thrown by ValidationContext once validation exceeds its error, fragment work or comparison depth limit.
 * DocumentValidator catches it; the context already holds the error that explains the abort.
 */
class ValidationAborted extends Exception
{
}
