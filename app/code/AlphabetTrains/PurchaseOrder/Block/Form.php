<?php

declare(strict_types=1);

namespace AlphabetTrains\PurchaseOrder\Block;

use Magento\Framework\View\Element\Template;
use AlphabetTrains\PurchaseOrder\Model\Config;

class Form extends Template
{
    public function __construct(
        Template\Context $context,
        private readonly Config $config,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function getFormAction(): string
    {
        return $this->getUrl('purchase-orders/submit');
    }

    public function getAllowedExtensions(): string
    {
        return implode(', ', array_map('strtoupper', $this->config->getAllowedExtensions()));
    }

    public function getMaxFileSizeMb(): int
    {
        return $this->config->getMaxFileSizeMb();
    }
}
