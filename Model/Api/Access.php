<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Model\Api;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\LocalizedException;
use Magento\GraphQl\Model\Query\ContextInterface;

class Access
{
    public const VIEW = 'KramKit_Webhooks::view';
    public const MANAGE = 'KramKit_Webhooks::manage';
    public const RETRY = 'KramKit_Webhooks::retry';

    /**
     * Initialize the user context, authorization service and application state.
     *
     * @param UserContextInterface $user
     * @param AuthorizationInterface $authorization
     * @param State $state
     */
    public function __construct(
        private readonly UserContextInterface $user,
        private readonly AuthorizationInterface $authorization,
        private readonly State $state
    ) {
    }

    /**
     * Check the current API area, user type and permissions for a webhook operation.
     *
     * @param string $resource Magento ACL resource identifier.
     * @return void
     * @throws AuthorizationException
     */
    public function assertAllowed(string $resource): void
    {
        try {
            $area = $this->state->getAreaCode();
        } catch (LocalizedException) {
            throw new AuthorizationException(__('The webhook management service is unavailable in this area.'));
        }
        $type = (int)$this->user->getUserType();
        if (!in_array($area, [Area::AREA_WEBAPI_REST, Area::AREA_GRAPHQL], true)
            || !in_array($type, [
                UserContextInterface::USER_TYPE_ADMIN,
                UserContextInterface::USER_TYPE_INTEGRATION,
            ], true)
            || ($area === Area::AREA_GRAPHQL && $type !== UserContextInterface::USER_TYPE_ADMIN)
            || (int)$this->user->getUserId() < 1 || !$this->authorization->isAllowed($resource)
        ) {
            throw new AuthorizationException(__('You do not have permission to perform this webhook operation.'));
        }
    }

    /**
     * Verify the GraphQL context represents the authenticated administrator.
     *
     * @param mixed $context
     * @return void
     * @throws AuthorizationException
     */
    public function assertGraphQlAdmin(mixed $context): void
    {
        if (!$context instanceof ContextInterface
            || $context->getUserType() !== UserContextInterface::USER_TYPE_ADMIN
            || (int)$this->user->getUserType() !== UserContextInterface::USER_TYPE_ADMIN
            || $context->getUserId() < 1 || $context->getUserId() !== (int)$this->user->getUserId()
        ) {
            throw new AuthorizationException(__('An authenticated Magento administrator is required.'));
        }
    }
}
