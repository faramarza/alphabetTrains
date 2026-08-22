<?php

declare(strict_types=1);

namespace AlphabetTrains\PurchaseOrder\Controller\Adminhtml\Submission;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\PageFactory;

class Index extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'AlphabetTrains_PurchaseOrder::view';

    public function __construct(
        Context $context,
        private readonly PageFactory $pageFactory
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $page = $this->pageFactory->create();
        $page->setActiveMenu('AlphabetTrains_PurchaseOrder::purchase_orders');
        $page->getConfig()->getTitle()->prepend(__('Purchase Order Submissions'));
        return $page;
    }
}
