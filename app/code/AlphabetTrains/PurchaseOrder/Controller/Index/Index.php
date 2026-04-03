<?php

declare(strict_types=1);

namespace AlphabetTrains\PurchaseOrder\Controller\Index;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\View\Result\PageFactory;
use AlphabetTrains\PurchaseOrder\Model\Config;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Message\ManagerInterface;

class Index implements HttpGetActionInterface
{
    public function __construct(
        private readonly PageFactory $pageFactory,
        private readonly Config $config,
        private readonly RedirectFactory $redirectFactory,
        private readonly ManagerInterface $messageManager
    ) {
    }

    public function execute()
    {
        if (!$this->config->isEnabled()) {
            $this->messageManager->addErrorMessage(__('Purchase order submission is currently unavailable.'));
            return $this->redirectFactory->create()->setPath('/');
        }

        $page = $this->pageFactory->create();
        $page->getConfig()->getTitle()->set(__('Submit a Purchase Order'));
        return $page;
    }
}
