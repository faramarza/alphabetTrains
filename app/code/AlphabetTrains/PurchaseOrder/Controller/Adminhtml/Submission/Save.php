<?php

declare(strict_types=1);

namespace AlphabetTrains\PurchaseOrder\Controller\Adminhtml\Submission;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use AlphabetTrains\PurchaseOrder\Model\SubmissionFactory;
use AlphabetTrains\PurchaseOrder\Model\ResourceModel\Submission as SubmissionResource;

class Save extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'AlphabetTrains_PurchaseOrder::manage';

    private const ALLOWED_STATUSES = [
        'New',
        'Under Review',
        'Approved',
        'Rejected',
        'Completed',
    ];

    public function __construct(
        Context $context,
        private readonly SubmissionFactory $submissionFactory,
        private readonly SubmissionResource $submissionResource
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $id = (int) $this->getRequest()->getParam('entity_id');
        $status = $this->getRequest()->getParam('status');

        if (!$id || !$status) {
            $this->messageManager->addErrorMessage(__('Invalid request.'));
            return $this->resultRedirectFactory->create()->setPath('*/*/');
        }

        if (!in_array($status, self::ALLOWED_STATUSES, true)) {
            $this->messageManager->addErrorMessage(__('Invalid status value.'));
            return $this->resultRedirectFactory->create()->setPath('*/*/view', ['id' => $id]);
        }

        try {
            $submission = $this->submissionFactory->create();
            $this->submissionResource->load($submission, $id);

            if (!$submission->getId()) {
                $this->messageManager->addErrorMessage(__('This submission no longer exists.'));
                return $this->resultRedirectFactory->create()->setPath('*/*/');
            }

            $submission->setData('status', $status);
            $this->submissionResource->save($submission);
            $this->messageManager->addSuccessMessage(__('Status updated successfully.'));
        } catch (\Exception $e) {
            $this->messageManager->addErrorMessage(__('Error updating status: %1', $e->getMessage()));
        }

        return $this->resultRedirectFactory->create()->setPath('*/*/view', ['id' => $id]);
    }
}
