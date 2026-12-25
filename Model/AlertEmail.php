<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model;

use Magento\Framework\App\Area;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Mail\Template\TransportBuilderFactory;
use Magento\Store\Model\Store;
use Psr\Log\LoggerInterface;

class AlertEmail
{
    private const CONFIG = 'kramkit_webhooks/alerts/';
    private const TEMPLATE = 'kramkit_webhooks_health_alert';

    /**
     * Initialize the default-scope alert email service.
     *
     * @param ScopeConfigInterface $config Configuration reader.
     * @param TransportBuilderFactory $transportBuilders Transactional mail transport builder factory.
     * @param LoggerInterface $logger Magento logger.
     * @param AlertAddress $addresses Mailbox validator.
     */
    public function __construct(
        private readonly ScopeConfigInterface $config,
        private readonly TransportBuilderFactory $transportBuilders,
        private readonly LoggerInterface $logger,
        private readonly AlertAddress $addresses
    ) {
    }

    /**
     * Send a notification with only the endpoint identifier and monitor-generated issue summary.
     *
     * @param int $endpointId Endpoint identifier.
     * @param string $summary Monitor-generated health status.
     */
    public function send(int $endpointId, string $summary): void
    {
        try {
            if ((string)$this->config->getValue(self::CONFIG . 'email_enabled') !== '1') {
                return;
            }
            $recipient = $this->addresses->normalize($this->config->getValue(self::CONFIG . 'recipient_email'));
            $sender = $this->sender();
            if (!$recipient || !$sender) {
                $this->logger->warning('KramKit Webhooks health alert email has incomplete or invalid settings.', [
                    'endpoint_id' => $endpointId,
                ]);
                return;
            }
            $this->transportBuilders->create()
                ->setTemplateIdentifier(self::TEMPLATE)
                ->setTemplateOptions(['area' => Area::AREA_ADMINHTML, 'store' => Store::DEFAULT_STORE_ID])
                ->setTemplateVars(['endpoint_id' => $endpointId, 'summary' => $summary])
                ->setFromByScope($sender, Store::DEFAULT_STORE_ID)
                ->addTo($recipient)
                ->getTransport()
                ->sendMessage();
        } catch (\Throwable) {
            // Mail exceptions may contain addresses or transport credentials.
            $this->logger->warning('KramKit Webhooks could not send a health alert email.', [
                'endpoint_id' => $endpointId,
            ]);
        }
    }

    /**
     * Resolve the selected Magento sender identity from default-scope settings.
     *
     * @return array{email: string, name: string}|null
     */
    private function sender(): ?array
    {
        $identity = $this->config->getValue(self::CONFIG . 'sender_identity');
        if (!is_string($identity) || !preg_match('/\A[a-zA-Z][a-zA-Z0-9_]*\z/', $identity)) {
            return null;
        }
        $path = 'trans_email/ident_' . $identity . '/';
        $name = $this->config->getValue($path . 'name');
        $email = $this->addresses->normalize($this->config->getValue($path . 'email'));
        return is_string($name) && trim($name) !== '' && $email ? ['name' => $name, 'email' => $email] : null;
    }
}
