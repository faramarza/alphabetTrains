<?php

declare(strict_types=1);

namespace AlphabetTrains\PurchaseOrder\Controller\Adminhtml\Submission;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\PageFactory;
use AlphabetTrains\PurchaseOrder\Model\SubmissionFactory;
use AlphabetTrains\PurchaseOrder\Model\ResourceModel\Submission as SubmissionResource;

class View extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'AlphabetTrains_PurchaseOrder::view';

    public function __construct(
        Context $context,
        private readonly PageFactory $pageFactory,
        private readonly SubmissionFactory $submissionFactory,
        private readonly SubmissionResource $submissionResource
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $id = (int) $this->getRequest()->getParam('id');
        $submission = $this->submissionFactory->create();
        $this->submissionResource->load($submission, $id);

        if (!$submission->getId()) {
            $this->messageManager->addErrorMessage(__('This submission no longer exists.'));
            return $this->resultRedirectFactory->create()->setPath('*/*/');
        }

        $page = $this->pageFactory->create();
        $page->setActiveMenu('AlphabetTrains_PurchaseOrder::purchase_orders');
        $page->getConfig()->getTitle()->prepend(
            __('PO Submission #%1', $submission->getId())
        );
        return $page;
    }
}
