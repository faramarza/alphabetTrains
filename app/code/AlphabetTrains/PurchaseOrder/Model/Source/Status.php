<?php

declare(strict_types=1);

namespace AlphabetTrains\PurchaseOrder\Model\Source;

use Magento\Framework\Data\OptionSourceInterface;

class Status implements OptionSourceInterface
{
    public const STATUS_NEW = 'New';
    public const STATUS_UNDER_REVIEW = 'Under Review';
    public const STATUS_APPROVED = 'Approved';
    public const STATUS_REJECTED = 'Rejected';
    public const STATUS_COMPLETED = 'Completed';

    public function toOptionArray(): array
    {
        return [
            ['value' => self::STATUS_NEW, 'label' => __('New')],
            ['value' => self::STATUS_UNDER_REVIEW, 'label' => __('Under Review')],
            ['value' => self::STATUS_APPROVED, 'label' => __('Approved')],
            ['value' => self::STATUS_REJECTED, 'label' => __('Rejected')],
            ['value' => self::STATUS_COMPLETED, 'label' => __('Completed')],
        ];
    }
}
