<?php

declare(strict_types=1);

namespace AlphabetTrains\PurchaseOrder\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

class Config
{
    private const XML_PATH_ENABLED = 'purchase_order/general/enabled';
    private const XML_PATH_ADMIN_EMAIL = 'purchase_order/general/admin_email';
    private const XML_PATH_SENDER_IDENTITY = 'purchase_order/general/sender_identity';
    private const XML_PATH_CUSTOMER_CONFIRMATION = 'purchase_order/general/customer_confirmation_enabled';
    private const XML_PATH_ALLOWED_EXTENSIONS = 'purchase_order/file_upload/allowed_extensions';
    private const XML_PATH_MAX_FILE_SIZE = 'purchase_order/file_upload/max_file_size';

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_ENABLED, ScopeInterface::SCOPE_STORE);
    }

    public function getAdminEmail(): string
    {
        return (string) $this->scopeConfig->getValue(self::XML_PATH_ADMIN_EMAIL, ScopeInterface::SCOPE_STORE);
    }

    public function getSenderIdentity(): string
    {
        return (string) $this->scopeConfig->getValue(self::XML_PATH_SENDER_IDENTITY, ScopeInterface::SCOPE_STORE);
    }

    public function isCustomerConfirmationEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_CUSTOMER_CONFIRMATION, ScopeInterface::SCOPE_STORE);
    }

    public function getAllowedExtensions(): array
    {
        $value = (string) $this->scopeConfig->getValue(self::XML_PATH_ALLOWED_EXTENSIONS, ScopeInterface::SCOPE_STORE);
        return array_map('trim', explode(',', $value));
    }

    public function getMaxFileSizeBytes(): int
    {
        $mb = (int) $this->scopeConfig->getValue(self::XML_PATH_MAX_FILE_SIZE, ScopeInterface::SCOPE_STORE);
        return $mb * 1024 * 1024;
    }

    public function getMaxFileSizeMb(): int
    {
        return (int) $this->scopeConfig->getValue(self::XML_PATH_MAX_FILE_SIZE, ScopeInterface::SCOPE_STORE);
    }

    public function getSenderName(): string
    {
        $identity = $this->getSenderIdentity();
        return (string) $this->scopeConfig->getValue(
            'trans_email/ident_' . $identity . '/name',
            ScopeInterface::SCOPE_STORE
        );
    }

    public function getSenderEmail(): string
    {
        $identity = $this->getSenderIdentity();
        return (string) $this->scopeConfig->getValue(
            'trans_email/ident_' . $identity . '/email',
            ScopeInterface::SCOPE_STORE
        );
    }
}
