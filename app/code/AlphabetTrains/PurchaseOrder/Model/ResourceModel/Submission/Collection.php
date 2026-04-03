<?php

declare(strict_types=1);

namespace AlphabetTrains\PurchaseOrder\Model\ResourceModel\Submission;

use Magento\Framework\Model\ResourceModel\Db\Collection\AbstractCollection;
use AlphabetTrains\PurchaseOrder\Model\Submission;
use AlphabetTrains\PurchaseOrder\Model\ResourceModel\Submission as SubmissionResource;

class Collection extends AbstractCollection
{
    protected $_idFieldName = 'entity_id';

    protected function _construct(): void
    {
        $this->_init(Submission::class, SubmissionResource::class);
    }
}
