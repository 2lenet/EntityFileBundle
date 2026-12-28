<?php

namespace Lle\EntityFileBundle\Tests\Fixtures;

use Gedmo\Mapping\Annotation as Gedmo;

/**
 * A parent entity with Gedmo soft delete: remove() only marks it.
 */
#[Gedmo\SoftDeleteable(fieldName: 'deletedAt')]
class SoftDeletableReport extends Report
{
    public ?\DateTimeImmutable $deletedAt = null;
}
