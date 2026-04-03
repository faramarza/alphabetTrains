<?php

declare(strict_types=1);

namespace AlphabetTrains\PurchaseOrder\Block\Adminhtml\Submission;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use AlphabetTrains\PurchaseOrder\Model\SubmissionFactory;
use AlphabetTrains\PurchaseOrder\Model\ResourceModel\Submission as SubmissionResource;
use Magento\Store\Model\StoreManagerInterface;

class View extends Template
{
    private $submission = null;

    public function __construct(
        Context $context,
        private readonly SubmissionFactory $submissionFactory,
        private readonly SubmissionResource $submissionResource,
        private readonly StoreManagerInterface $storeManager,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function getSubmission()
    {
        if ($this->submission === null) {
            $id = (int) $this->getRequest()->getParam('id');
            $this->submission = $this->submissionFactory->create();
            $this->submissionResource->load($this->submission, $id);
        }
        return $this->submission;
    }

    public function getFileUrl(string $path): string
    {
        if (empty($path)) {
            return '';
        }
        return $this->storeManager->getStore()->getBaseUrl(\Magento\Framework\UrlInterface::URL_TYPE_MEDIA) . $path;
    }

    public function getSaveUrl(): string
    {
        return $this->getUrl('*/*/save');
    }

    public function getBackUrl(): string
    {
        return $this->getUrl('*/*/');
    }

    public function getStatusOptions(): array
    {
        return [
            'New' => __('New'),
            'Under Review' => __('Under Review'),
            'Approved' => __('Approved'),
            'Rejected' => __('Rejected'),
            'Completed' => __('Completed'),
        ];
    }
}
