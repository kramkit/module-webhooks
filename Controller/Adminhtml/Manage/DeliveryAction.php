<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Controller\Adminhtml\Manage;

use KramKit\Webhooks\Controller\Adminhtml\Manage;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;

abstract class DeliveryAction extends Manage implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_Webhooks::retry';

    /**
     * Apply the delivery action and redirect with the originating history filters.
     *
     * @return Redirect
     */
    public function execute(): Redirect
    {
        $id = $this->readId($this->postData()['id'] ?? null) ?? 0;
        try {
            if ($id === 0) {
                throw new LocalizedException(__('Select a webhook delivery.'));
            }

            $this->messageManager->addSuccessMessage($this->updateDelivery($id));
        } catch (LocalizedException $exception) {
            $this->messageManager->addErrorMessage($exception->getMessage());
        } catch (\Throwable) {
            $this->messageManager->addErrorMessage(__('The webhook delivery could not be updated.'));
        }

        $redirect = $this->resultRedirectFactory->create();
        if ($id === 0) {
            return $redirect->setPath('kkwebhooks/manage/index');
        }

        $request = $this->getRequest();
        $status = $request->getParam('status', '');

        return $redirect->setPath('kkwebhooks/manage/delivery', [
            'id' => $id,
            '_query' => [
                'endpoint_id' => $this->readId($request->getParam('endpoint_id')) ?? 0,
                'status' => is_string($status) && preg_match('/\A[a-z]{1,16}\z/', $status) ? $status : '',
                'page' => $this->readId($request->getParam('page')) ?? 1,
            ],
        ]);
    }

    /**
     * Apply the action to the delivery and return its success message.
     *
     * @param int $id
     * @return Phrase
     */
    abstract protected function updateDelivery(int $id): Phrase;
}
