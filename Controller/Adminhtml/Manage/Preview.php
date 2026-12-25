<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Controller\Adminhtml\Manage;

use KramKit\Webhooks\Controller\Adminhtml\Manage;
use KramKit\Webhooks\Model\Design\Designer;
use KramKit\Webhooks\Model\Event\Catalog;
use KramKit\Webhooks\Model\Event\OrderSnapshot;
use KramKit\Webhooks\Model\Management;
use KramKit\Webhooks\Model\Router;
use KramKit\Webhooks\Model\Settings;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Store\Model\StoreManagerInterface;

class Preview extends Manage implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_Webhooks::manage';

    /**
     * Initialize the non-persistent preview action with sample, store and order services.
     *
     * @param Context $context
     * @param Management $management
     * @param Validator $formKeyValidator
     * @param Catalog $catalog
     * @param Router $router
     * @param Designer $designer
     * @param Settings $settings
     * @param StoreManagerInterface $stores
     * @param OrderRepositoryInterface $orders
     * @param OrderSnapshot $orderSnapshot
     */
    public function __construct(
        Context $context,
        Management $management,
        private readonly Validator $formKeyValidator,
        private readonly Catalog $catalog,
        private readonly Router $router,
        private readonly Designer $designer,
        private readonly Settings $settings,
        private readonly StoreManagerInterface $stores,
        private readonly OrderRepositoryInterface $orders,
        private readonly OrderSnapshot $orderSnapshot
    ) {
        parent::__construct($context, $management);
    }

    /**
     * Validate the form key and return a preview with private, non-cacheable headers.
     *
     * @return Json
     */
    public function execute(): Json
    {
        /** @var Json $result */
        $result = $this->resultFactory->create(ResultFactory::TYPE_JSON);
        $result->setHeader('Cache-Control', 'private, no-store, max-age=0', true);
        if (!$this->formKeyValidator->validate($this->getRequest())) {
            return $result->setHttpResponseCode(403)->setData([
                'error' => true, 'message' => (string)__('Invalid Form Key. Please refresh the page.'),
            ]);
        }

        $input = $this->postData();
        try {
            return $result->setData(match ($input['mode'] ?? '') {
                'draft' => $this->draft($input),
                'order' => $this->order($input),
                'synthetic' => $this->synthetic($input),
                default => throw new LocalizedException(__('Choose a sample source.')),
            });
        } catch (LocalizedException $exception) {
            return $result->setHttpResponseCode(400)->setData(['error' => true, 'message' => $exception->getMessage()]);
        } catch (\Throwable) {
            return $result->setHttpResponseCode(500)->setData([
                'error' => true, 'message' => (string)__('Webhook preview is unavailable.'),
            ]);
        }
    }

    /**
     * Preview a draft configuration against a synthetic event for one of its selected topics.
     *
     * @param array $input
     * @return array
     * @throws LocalizedException
     * @throws \JsonException
     */
    private function draft(array $input): array
    {
        $topic = $this->topic($input);
        $store = $this->store($input);
        $topics = $input['topics'] ?? [];
        if (!is_array($topics) || !$topics || count($topics) > 500 || !in_array($topic, $topics, true)) {
            throw new LocalizedException(__('Choose a subscribed event for preview.'));
        }
        $catalog = $this->catalog->topics();
        foreach ($topics as $selected) {
            if (!is_string($selected) || !isset($catalog[$selected])) {
                throw new LocalizedException(__('Choose a subscribed event for preview.'));
            }
        }
        $json = $input['design_json'] ?? '';
        try {
            $design = is_string($json) && strlen($json) <= 65536
                ? json_decode($json, true, 64, JSON_THROW_ON_ERROR)
                : null;
        } catch (\JsonException) {
            $design = null;
        }
        if (!is_array($design)) {
            throw new LocalizedException(__('The webhook design is invalid or too large.'));
        }

        $data = $this->catalog->sample($topic);
        $envelope = $this->router->envelope($topic, $store, $data, bin2hex(random_bytes(16)));
        $enabled = ($input['enabled'] ?? null) === '1';
        $scope = $input['scope'] ?? [];
        if (!is_array($scope)) {
            throw new LocalizedException(__('Check the endpoint scope.'));
        }
        $draft = [
            'enabled' => $enabled, 'topics' => implode(',', $topics), 'store_id' => $store,
            'policy' => json_encode($this->settings->normalize($scope, $store), JSON_THROW_ON_ERROR),
            'definition' => $this->designer->normalize($design, $topics),
        ];
        return ['items' => [['enabled' => $enabled] + $this->router->decision($draft, $envelope, false, true)]];
    }

    /**
     * Preview routing with an existing order when the current role can view sales orders.
     *
     * @param array $input
     * @return array
     * @throws LocalizedException
     */
    private function order(array $input): array
    {
        if (!$this->_authorization->isAllowed('Magento_Sales::actions_view')) {
            throw new LocalizedException(__('Your role requires permission to view sales orders.'));
        }
        $id = $this->readId($input['order_id'] ?? null);
        if ($id === null || $id === 0) {
            throw new LocalizedException(__('Enter a positive Magento order entity ID.'));
        }
        try {
            $order = $this->orders->get($id);
        } catch (NoSuchEntityException) {
            throw new LocalizedException(__('No order was found with that entity ID.'));
        }
        return ['items' => $this->router->preview(
            'order.created',
            (int)$order->getStoreId(),
            $this->orderSnapshot->data($order)
        )];
    }

    /**
     * Preview routing against a catalog sample for the selected store.
     *
     * @param array $input
     * @return array
     * @throws LocalizedException
     */
    private function synthetic(array $input): array
    {
        $topic = $this->topic($input);
        return ['items' => $this->router->preview($topic, $this->store($input), $this->catalog->sample($topic))];
    }

    /**
     * Validate that the submitted topic exists in the event catalog.
     *
     * @param array $input
     * @return string
     * @throws LocalizedException
     */
    private function topic(array $input): string
    {
        $topic = $input['topic'] ?? null;
        if (!is_string($topic) || !isset($this->catalog->topics()[$topic])) {
            throw new LocalizedException(__('Choose an event from the list.'));
        }
        return $topic;
    }

    /**
     * Validate that the submitted scope is an existing store view or the global scope.
     *
     * @param array $input
     * @return int
     * @throws LocalizedException
     */
    private function store(array $input): int
    {
        $store = $this->readId($input['store_id'] ?? null);
        if ($store === null || ($store > 0 && !isset($this->stores->getStores()[$store]))) {
            throw new LocalizedException(__('Choose an existing store view or global.'));
        }
        return $store;
    }
}
