<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model\Resolver;

use KramKit\Webhooks\Api\ManagementInterface;
use KramKit\Webhooks\Model\Api\Access;
use KramKit\Webhooks\Model\Api\EndpointInput;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Exception\GraphQlNoSuchEntityException;
use Magento\Framework\GraphQl\Query\ResolverInterface;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use Magento\Framework\Phrase;
use SensitiveParameter;

class Management implements ResolverInterface
{
    /**
     * Initialize webhook management and the HTTPS and administrator checks.
     *
     * @param ManagementInterface $webhooks
     * @param Access $access
     * @param Http $request
     */
    public function __construct(
        private readonly ManagementInterface $webhooks,
        private readonly Access $access,
        private readonly Http $request
    ) {
    }

    /**
     * Resolve webhook queries and mutations for an authenticated administrator over HTTPS.
     *
     * @param Field $field
     * @param mixed $context
     * @param ResolveInfo $info
     * @param array<string,mixed>|null $value
     * @param array<string,mixed>|null $args
     * @return array|string|int|bool
     */
    public function resolve(
        Field $field,
        $context,
        ResolveInfo $info,
        ?array $value = null,
        #[SensitiveParameter] ?array $args = null
    ): array|string|int|bool {
        if (!$this->request->isSecure()) {
            throw new GraphQlAuthorizationException(__('Use HTTPS for webhook management.'));
        }
        try {
            $this->access->assertGraphQlAdmin($context);
            return $this->execute($field->getName(), $args ?? []);
        } catch (AuthorizationException) {
            throw new GraphQlAuthorizationException(
                __('An administrator with permission for this webhook operation is required.')
            );
        } catch (InputException $exception) {
            throw new GraphQlInputException(new Phrase($exception->getRawMessage()));
        } catch (NoSuchEntityException) {
            throw new GraphQlNoSuchEntityException(__('The webhook delivery could not be found.'));
        } catch (LocalizedException) {
            throw new GraphQlInputException(__('The webhook operation could not be completed.'));
        }
    }

    /**
     * Dispatch the requested GraphQL field and serialize its response.
     *
     * @param string $field
     * @param array<string,mixed> $args
     * @return array|string|int|bool
     */
    private function execute(string $field, #[SensitiveParameter] array $args): array|string|int|bool
    {
        return match ($field) {
            'kramkitWebhookEndpoints' => array_map(
                static fn($row): array => $row->__toArray(),
                $this->webhooks->endpoints()
            ),
            'kramkitWebhookTopics' => array_map(static fn($row): array => $row->__toArray(), $this->webhooks->topics()),
            'kramkitWebhookHistory' => $this->webhooks->history(
                $args['endpointId'] ?? 0,
                $args['status'] ?? '',
                $args['page'] ?? 1
            )->__toArray(),
            'kramkitWebhookDelivery' => $this->webhooks->delivery($args['id'])->__toArray(),
            'kramkitWebhookAttempts' => array_map(
                static fn($row): array => $row->__toArray(),
                $this->webhooks->attempts($args['id'])
            ),
            'kramkitWebhookSaveEndpoint' => $this->webhooks->save(new EndpointInput($args['input'])),
            'kramkitWebhookQueueTest' => $this->webhooks->test($args['endpointId'], $args['topic'] ?? 'webhook.test'),
            'kramkitWebhookRetryDelivery' => $this->webhooks->retry($args['id']),
            'kramkitWebhookCancelDelivery' => $this->webhooks->cancel($args['id']),
            default => throw new InputException(__('Choose a supported webhook operation.')),
        };
    }
}
