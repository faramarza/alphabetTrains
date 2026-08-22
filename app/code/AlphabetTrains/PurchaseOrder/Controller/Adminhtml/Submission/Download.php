<?php

declare(strict_types=1);

namespace AlphabetTrains\PurchaseOrder\Controller\Adminhtml\Submission;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Response\Http\FileFactory;
use Magento\Framework\Filesystem;
use Magento\Framework\App\Filesystem\DirectoryList;
use AlphabetTrains\PurchaseOrder\Model\SubmissionFactory;
use AlphabetTrains\PurchaseOrder\Model\ResourceModel\Submission as SubmissionResource;

class Download extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'AlphabetTrains_PurchaseOrder::view';

    private const VALID_FILE_TYPES = ['po', 'tax_exempt', 'supporting'];

    public function __construct(
        Context $context,
        private readonly FileFactory $fileFactory,
        private readonly Filesystem $filesystem,
        private readonly SubmissionFactory $submissionFactory,
        private readonly SubmissionResource $submissionResource
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $id = (int) $this->getRequest()->getParam('id');
        $type = $this->getRequest()->getParam('type');

        if (!$id || !$type || !in_array($type, self::VALID_FILE_TYPES, true)) {
            $this->messageManager->addErrorMessage(__('Invalid request.'));
            return $this->resultRedirectFactory->create()->setPath('*/*/');
        }

        $submission = $this->submissionFactory->create();
        $this->submissionResource->load($submission, $id);

        if (!$submission->getId()) {
            $this->messageManager->addErrorMessage(__('This submission no longer exists.'));
            return $this->resultRedirectFactory->create()->setPath('*/*/');
        }

        $filePath = $submission->getData($type . '_file_path');
        $fileName = $submission->getData($type . '_file_name');

        if (empty($filePath) || empty($fileName)) {
            $this->messageManager->addErrorMessage(__('File not found.'));
            return $this->resultRedirectFactory->create()->setPath('*/*/view', ['id' => $id]);
        }

        $mediaDir = $this->filesystem->getDirectoryRead(DirectoryList::MEDIA);
        if (!$mediaDir->isFile($filePath)) {
            $this->messageManager->addErrorMessage(__('File not found on disk.'));
            return $this->resultRedirectFactory->create()->setPath('*/*/view', ['id' => $id]);
        }

        return $this->fileFactory->create(
            $fileName,
            ['type' => 'filename', 'value' => $filePath],
            DirectoryList::MEDIA
        );
    }
}
