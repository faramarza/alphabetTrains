<?php

declare(strict_types=1);

namespace AlphabetTrains\PurchaseOrder\Model\ResourceModel;

use Magento\Framework\Model\ResourceModel\Db\AbstractDb;

class Submission extends AbstractDb
{
    protected function _construct(): void
    {
        $this->_init('purchase_order_submission', 'entity_id');
    }
}
