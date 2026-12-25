<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Controller\Adminhtml\Manage;

use KramKit\Webhooks\Controller\Adminhtml\Manage;
use KramKit\Webhooks\Model\Management;
use KramKit\Webhooks\Model\OrderExport;
use KramKit\Webhooks\Model\Recovery as Service;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;

class Recovery extends Manage implements HttpGetActionInterface, HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_Webhooks::retry';

    /**
     * Initialize the recovery action with the recovery and order export services.
     *
     * @param Context $context
     * @param Management $management
     * @param Service $recovery
     * @param OrderExport $export
     */
    public function __construct(
        Context $context,
        Management $management,
        private readonly Service $recovery,
        private readonly OrderExport $export
    ) {
        parent::__construct($context, $management);
    }

    /**
     * Show a recovery preview or apply a confirmed recovery or export for an authorized role.
     *
     * @return Page|Redirect
     */
    public function execute()
    {
        $canRead = $this->_authorization->isAllowed('KramKit_Webhooks::view');
        if (!$canRead) {
            return $this->resultRedirectFactory->create()->setPath('adminhtml/auth/denied');
        }
        $orders = $this->_authorization->isAllowed('KramKit_Webhooks::manage')
            && $this->_authorization->isAllowed('Magento_Sales::actions_view');
        $filters = [
            'endpoint_id' => $this->readId($this->getRequest()->getParam('endpoint_id')) ?? 0,
            'mode' => 'failed', 'store_id' => '', 'topic' => '', 'from' => gmdate('Y-m-d', time() - 6 * 86400),
            'to' => gmdate('Y-m-d'), 'ids' => '', 'received' => '', 'after' => 0,
        ];
        $result = [];
        $post = $this->postData();
        if ($this->isSubmission()) {
            try {
                foreach (array_intersect_key($post, $filters) as $key => $value) {
                    if (!is_string($value)) {
                        throw new LocalizedException(__('Check the recovery filters.'));
                    }
                    $filters[$key] = $value;
                }
                if (!$orders && $filters['mode'] !== 'failed') {
                    throw new LocalizedException(__('Order access is required.'));
                }
                $operation = $post['operation'] ?? 'preview';
                if ($operation === 'export') {
                    if ($filters['mode'] !== 'erp' || ($post['accept'] ?? '') !== '1') {
                        throw new LocalizedException(__('Confirm the selected order export.'));
                    }
                    $rows = $this->recovery->run($filters)['rows'];
                    $digest = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
                    if (!hash_equals($digest, (string)($post['digest'] ?? ''))) {
                        throw new LocalizedException(__('The order selection changed. Preview it again.'));
                    }
                    $job = $this->export->enqueue(
                        (int)$filters['endpoint_id'],
                        $this->readId($post['profile_id'] ?? null) ?? 0,
                        $this->readId($post['revision'] ?? null) ?? 0,
                        array_map('intval', array_column($rows, 'id'))
                    );
                    $this->messageManager->addSuccessMessage(__('Order Export job #%1 was queued.', $job));
                    return $this->resultRedirectFactory->create()->setPath('*/*/recovery');
                }
                $confirm = $operation === 'apply' ? ($post['confirm'] ?? '') : '';
                if (!is_string($confirm) || ($operation === 'apply' && !$confirm)) {
                    throw new LocalizedException(__('Preview a valid batch first.'));
                }
                $result = $this->recovery->run($filters, $confirm);
                if ($result['queued']) {
                    $this->messageManager->addSuccessMessage(__('%1 deliveries were queued.', $result['queued']));
                    return $this->resultRedirectFactory->create()->setPath('*/*/index', [
                        'endpoint_id' => $filters['endpoint_id'],
                    ]);
                }
            } catch (LocalizedException $error) {
                $this->messageManager->addErrorMessage($error->getMessage());
            } catch (\Throwable) {
                $this->messageManager->addErrorMessage(
                    __('Recovery could not be completed. Check the selection and order access.')
                );
            }
        }
        $page = $this->createPage(__('Webhook Recovery'));
        $this->populate($page, 'recovery', [
            'endpoints' => $this->management->endpoints(), 'filters' => $filters, 'batch' => $result,
            'orders' => $orders, 'can_export' => $orders && $this->export->available(),
            'topics' => ['webhook.test' => 'Synthetic test'] + $this->management->topics(),
        ]);
        return $page;
    }
}
