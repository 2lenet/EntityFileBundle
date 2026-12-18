<?php

namespace Lle\EntityFileBundle\Tests\Fixtures;

/**
 * Parent entity of the files in the tests: the one a voter of the application knows about.
 */
class Report
{
    public function __construct(private int $id)
    {
    }

    public function getId(): int
    {
        return $this->id;
    }
}
