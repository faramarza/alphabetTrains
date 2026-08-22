<?php

declare(strict_types=1);

namespace AlphabetTrains\PurchaseOrder\Controller\Submit;

use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Data\Form\FormKey\Validator as FormKeyValidator;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Filesystem;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\MediaStorage\Model\File\UploaderFactory;
use AlphabetTrains\PurchaseOrder\Model\SubmissionFactory;
use AlphabetTrains\PurchaseOrder\Model\ResourceModel\Submission as SubmissionResource;
use AlphabetTrains\PurchaseOrder\Model\Config;
use AlphabetTrains\PurchaseOrder\Helper\Email;
use Psr\Log\LoggerInterface;

class Index implements HttpPostActionInterface
{
    private const REQUIRED_FIELDS = [
        'organization_name',
        'contact_name',
        'email',
        'phone',
        'po_number',
        'billing_address',
        'shipping_address',
    ];

    private const FILE_FIELDS = [
        'po_file' => ['required' => true, 'label' => 'Purchase Order Document'],
        'tax_exempt_file' => ['required' => false, 'label' => 'Tax Exempt Certificate'],
        'supporting_file' => ['required' => false, 'label' => 'Supporting Document'],
    ];

    public function __construct(
        private readonly HttpRequest $request,
        private readonly RedirectFactory $redirectFactory,
        private readonly FormKeyValidator $formKeyValidator,
        private readonly ManagerInterface $messageManager,
        private readonly Filesystem $filesystem,
        private readonly UploaderFactory $uploaderFactory,
        private readonly SubmissionFactory $submissionFactory,
        private readonly SubmissionResource $submissionResource,
        private readonly Config $config,
        private readonly Email $emailHelper,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute()
    {
        $redirect = $this->redirectFactory->create();

        if (!$this->config->isEnabled()) {
            $this->messageManager->addErrorMessage(__('Purchase order submission is currently unavailable.'));
            return $redirect->setPath('/');
        }

        if (!$this->formKeyValidator->validate($this->request)) {
            $this->messageManager->addErrorMessage(__('Invalid form submission. Please try again.'));
            return $redirect->setPath('purchase-orders');
        }

        // Honeypot check
        $honeypot = $this->request->getParam('website_url');
        if (!empty($honeypot)) {
            // Bot detected — silently redirect with success message
            $this->messageManager->addSuccessMessage(
                __('Thank you. Your purchase order has been submitted successfully. Our team will review it and contact you if anything else is needed.')
            );
            return $redirect->setPath('purchase-orders');
        }

        $data = $this->request->getParams();

        // Validate required fields
        foreach (self::REQUIRED_FIELDS as $field) {
            if (empty(trim((string) ($data[$field] ?? '')))) {
                $this->messageManager->addErrorMessage(__('Please fill in all required fields.'));
                return $redirect->setPath('purchase-orders');
            }
        }

        // Validate email
        if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            $this->messageManager->addErrorMessage(__('Please enter a valid email address.'));
            return $redirect->setPath('purchase-orders');
        }

        // Process file uploads
        $fileData = [];
        $allowedExtensions = $this->config->getAllowedExtensions();
        $maxSize = $this->config->getMaxFileSizeBytes();
        $mediaDir = $this->filesystem->getDirectoryWrite(DirectoryList::MEDIA);
        $uploadPath = $mediaDir->getAbsolutePath('purchase_orders/');

        foreach (self::FILE_FIELDS as $fieldName => $fieldConfig) {
            $files = $this->request->getFiles();
            $fileInfo = $files[$fieldName] ?? null;

            if (!$fileInfo || empty($fileInfo['name']) || $fileInfo['error'] === UPLOAD_ERR_NO_FILE) {
                if ($fieldConfig['required']) {
                    $this->messageManager->addErrorMessage(
                        __('%1 is required.', $fieldConfig['label'])
                    );
                    return $redirect->setPath('purchase-orders');
                }
                continue;
            }

            if ($fileInfo['size'] > $maxSize) {
                $this->messageManager->addErrorMessage(
                    __('%1 exceeds the maximum file size of %2 MB.', $fieldConfig['label'], $this->config->getMaxFileSizeMb())
                );
                return $redirect->setPath('purchase-orders');
            }

            try {
                $uploader = $this->uploaderFactory->create(['fileId' => $fieldName]);
                $uploader->setAllowedExtensions($allowedExtensions);
                $uploader->setAllowRenameFiles(true);
                $uploader->setFilesDispersion(false);
                $uploader->setAllowCreateFolders(true);

                $result = $uploader->save($uploadPath);

                if (!$result || !isset($result['file'])) {
                    throw new \RuntimeException('File upload failed.');
                }

                $prefix = str_replace('_file', '', $fieldName);
                $fileData[$prefix . '_file_name'] = $result['name'];
                $fileData[$prefix . '_file_path'] = 'purchase_orders/' . $result['file'];
            } catch (\Exception $e) {
                $this->logger->error('PO file upload error: ' . $e->getMessage());
                $this->messageManager->addErrorMessage(
                    __('Error uploading %1. Please check the file type and size.', $fieldConfig['label'])
                );
                return $redirect->setPath('purchase-orders');
            }
        }

        // Save submission
        try {
            $submission = $this->submissionFactory->create();
            $submission->setData([
                'organization_name' => strip_tags(trim($data['organization_name'])),
                'contact_name' => strip_tags(trim($data['contact_name'])),
                'email' => trim($data['email']),
                'phone' => strip_tags(trim($data['phone'])),
                'department' => strip_tags(trim($data['department'] ?? '')),
                'po_number' => strip_tags(trim($data['po_number'])),
                'billing_address' => strip_tags(trim($data['billing_address'])),
                'shipping_address' => strip_tags(trim($data['shipping_address'])),
                'tax_exempt_id' => strip_tags(trim($data['tax_exempt_id'] ?? '')),
                'delivery_notify_before' => !empty($data['delivery_notify_before']) ? 1 : 0,
                'delivery_lift_gate' => !empty($data['delivery_lift_gate']) ? 1 : 0,
                'delivery_inside' => !empty($data['delivery_inside']) ? 1 : 0,
                'delivery_appointment_required' => !empty($data['delivery_appointment_required']) ? 1 : 0,
                'delivery_notes' => strip_tags(trim($data['delivery_notes'] ?? '')),
                'notes' => strip_tags(trim($data['notes'] ?? '')),
                'status' => 'New',
            ]);
            $submission->addData($fileData);

            $this->submissionResource->save($submission);

            // Send emails
            try {
                $this->emailHelper->sendAdminNotification($submission);
                if ($this->config->isCustomerConfirmationEnabled()) {
                    $this->emailHelper->sendCustomerConfirmation($submission);
                }
            } catch (\Exception $e) {
                $this->logger->error('PO email error: ' . $e->getMessage());
                // Don't fail the submission if email fails
            }

            $this->messageManager->addSuccessMessage(
                __('Thank you. Your purchase order has been submitted successfully. Our team will review it and contact you if anything else is needed.')
            );
        } catch (\Exception $e) {
            $this->logger->critical('PO submission save error: ' . $e->getMessage());
            $this->messageManager->addErrorMessage(
                __('An error occurred while submitting your purchase order. Please try again.')
            );
        }

        return $redirect->setPath('purchase-orders');
    }
}
