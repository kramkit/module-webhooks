<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Controller\Adminhtml\Manage;

use KramKit\Webhooks\Controller\Adminhtml\Manage;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;

class Test extends Manage implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_Webhooks::manage';

    public function execute(): Redirect
    {
        $id = $this->readId($this->postData()['endpoint_id'] ?? null) ?? 0;
        try {
            if ($id === 0) {
                throw new LocalizedException(__('Select a webhook endpoint to test.'));
            }

            $this->management->test($id, (string)($this->postData()['topic'] ?? 'webhook.test'));
            $this->messageManager->addSuccessMessage(__('A synthetic webhook test was queued.'));
        } catch (LocalizedException $exception) {
            $this->messageManager->addErrorMessage($exception->getMessage());
        } catch (\Throwable) {
            $this->messageManager->addErrorMessage(__('The webhook test could not be queued.'));
        }

        $redirect = $this->resultRedirectFactory->create();
        if ($id > 0 && !$this->_authorization->isAllowed(Index::ADMIN_RESOURCE)) {
            return $redirect->setPath('kkwebhooks/manage/edit', ['endpoint_id' => $id]);
        }

        return $redirect->setPath('kkwebhooks/manage/index', ['_query' => ['endpoint_id' => $id]]);
    }
}
