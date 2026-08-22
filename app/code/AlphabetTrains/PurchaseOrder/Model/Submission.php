<?php

declare(strict_types=1);

namespace AlphabetTrains\PurchaseOrder\Model;

use Magento\Framework\Model\AbstractModel;
use AlphabetTrains\PurchaseOrder\Model\ResourceModel\Submission as SubmissionResource;

class Submission extends AbstractModel
{
    protected $_eventPrefix = 'purchase_order_submission';
    protected $_eventObject = 'submission';

    protected function _construct(): void
    {
        $this->_init(SubmissionResource::class);
    }

    public function getDeliveryServices(): array
    {
        $services = [];
        if ($this->getData('delivery_notify_before')) {
            $services[] = 'Notify before delivery';
        }
        if ($this->getData('delivery_lift_gate')) {
            $services[] = 'Lift gate service';
        }
        if ($this->getData('delivery_inside')) {
            $services[] = 'Inside delivery';
        }
        if ($this->getData('delivery_appointment_required')) {
            $services[] = 'Delivery appointment required';
        }
        return $services;
    }
}
