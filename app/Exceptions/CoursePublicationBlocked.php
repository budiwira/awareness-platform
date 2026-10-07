<?php

namespace App\Exceptions;

use RuntimeException;

class CoursePublicationBlocked extends RuntimeException
{
    /**
     * @param array{
     *   ready: bool,
     *   blocking_errors: list<array{code: string, message: string, context: array<string, int>}>,
     *   warnings: list<array{code: string, message: string, context: array<string, int>}>
     * } $readiness
     */
    public function __construct(public readonly array $readiness)
    {
        parent::__construct('Course belum memenuhi syarat publikasi.');
    }
}
