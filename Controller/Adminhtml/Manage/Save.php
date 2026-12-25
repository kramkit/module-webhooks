<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Controller\Adminhtml\Manage;

use KramKit\Webhooks\Model\Http\AuthConfig;
use KramKit\Webhooks\Controller\Adminhtml\Manage;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;

class Save extends Manage implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_Webhooks::manage';

    /**
     * Save supported POST fields and redirect to a page the current role can access.
     *
     * @return Redirect
     */
    public function execute(): Redirect
    {
        $input = array_intersect_key($this->postData(), array_flip([
            'endpoint_id', 'revision', 'name', 'store_id', 'topics', 'enabled',
            'url', 'secret', 'settings', 'design_json',
            ...AuthConfig::FIELDS,
        ]));
        $id = $this->readId($input['endpoint_id'] ?? null);
        $redirect = $this->resultRedirectFactory->create();

        if ($id === null) {
            $this->messageManager->addErrorMessage(__('The webhook endpoint ID is invalid.'));
            return $redirect->setPath('kkwebhooks/manage/index');
        }

        try {
            $savedId = $this->management->save($input);
            $this->messageManager->addSuccessMessage(__('The webhook endpoint was saved.'));

            if (!$this->_authorization->isAllowed(Index::ADMIN_RESOURCE)) {
                return $redirect->setPath('kkwebhooks/manage/edit', ['endpoint_id' => $savedId]);
            }

            return $redirect->setPath('kkwebhooks/manage/index');
        } catch (LocalizedException $exception) {
            $this->messageManager->addErrorMessage($exception->getMessage());
        } catch (\Throwable) {
            $this->messageManager->addErrorMessage(__('The webhook endpoint could not be saved.'));
        }

        return $redirect->setPath('kkwebhooks/manage/edit', $id > 0 ? ['endpoint_id' => $id] : []);
    }
}
