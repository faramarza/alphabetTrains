<?php

declare(strict_types=1);

namespace AlphabetTrains\PurchaseOrder\Helper;

use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\App\Area;
use Magento\Store\Model\StoreManagerInterface;
use AlphabetTrains\PurchaseOrder\Model\Config;
use AlphabetTrains\PurchaseOrder\Model\Submission;
use Psr\Log\LoggerInterface;

class Email
{
    public function __construct(
        private readonly TransportBuilder $transportBuilder,
        private readonly StoreManagerInterface $storeManager,
        private readonly Config $config,
        private readonly LoggerInterface $logger
    ) {
    }

    public function sendAdminNotification(Submission $submission): void
    {
        $adminEmail = $this->config->getAdminEmail();
        if (empty($adminEmail)) {
            $this->logger->warning('PO module: Admin email not configured. Skipping notification.');
            return;
        }

        $storeId = $this->storeManager->getStore()->getId();

        $transport = $this->transportBuilder
            ->setTemplateIdentifier('purchase_order_admin_notification')
            ->setTemplateOptions([
                'area' => Area::AREA_FRONTEND,
                'store' => $storeId,
            ])
            ->setTemplateVars([
                'submission' => $submission,
                'organization_name' => $submission->getData('organization_name'),
                'contact_name' => $submission->getData('contact_name'),
                'email' => $submission->getData('email'),
                'phone' => $submission->getData('phone'),
                'department' => $submission->getData('department'),
                'po_number' => $submission->getData('po_number'),
                'billing_address' => $submission->getData('billing_address'),
                'shipping_address' => $submission->getData('shipping_address'),
                'tax_exempt_id' => $submission->getData('tax_exempt_id'),
                'delivery_services' => implode(', ', $submission->getDeliveryServices()),
                'delivery_notes' => $submission->getData('delivery_notes'),
                'po_file_name' => $submission->getData('po_file_name'),
                'tax_exempt_file_name' => $submission->getData('tax_exempt_file_name'),
                'supporting_file_name' => $submission->getData('supporting_file_name'),
                'notes' => $submission->getData('notes'),
            ])
            ->setFromByScope([
                'name' => $this->config->getSenderName(),
                'email' => $this->config->getSenderEmail(),
            ], $storeId)
            ->addTo($adminEmail)
            ->getTransport();

        $transport->sendMessage();
    }

    public function sendCustomerConfirmation(Submission $submission): void
    {
        $customerEmail = $submission->getData('email');
        if (empty($customerEmail)) {
            return;
        }

        $storeId = $this->storeManager->getStore()->getId();

        $transport = $this->transportBuilder
            ->setTemplateIdentifier('purchase_order_customer_confirmation')
            ->setTemplateOptions([
                'area' => Area::AREA_FRONTEND,
                'store' => $storeId,
            ])
            ->setTemplateVars([
                'contact_name' => $submission->getData('contact_name'),
                'po_number' => $submission->getData('po_number'),
                'organization_name' => $submission->getData('organization_name'),
            ])
            ->setFromByScope([
                'name' => $this->config->getSenderName(),
                'email' => $this->config->getSenderEmail(),
            ], $storeId)
            ->addTo($customerEmail, $submission->getData('contact_name'))
            ->getTransport();

        $transport->sendMessage();
    }
}
