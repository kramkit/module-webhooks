<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Controller\Adminhtml\Manage;

use KramKit\Webhooks\Block\Adminhtml\Delivery as DetailBlock;
use KramKit\Webhooks\Controller\Adminhtml\Manage;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;

class Delivery extends Manage implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_Webhooks::view';

    /**
     * Open the delivery detail page or return to the dashboard if the record is unavailable.
     *
     * @return Page|Redirect
     */
    public function execute(): Page|Redirect
    {
        $id = $this->readId($this->getRequest()->getParam('id')) ?? 0;
        $delivery = $id > 0 ? $this->management->delivery($id) : null;
        if ($delivery === null) {
            $this->messageManager->addErrorMessage(__('The delivery could not be found.'));
            return $this->resultRedirectFactory->create()->setPath('kkwebhooks/manage/index');
        }

        $page = $this->createPage(__('Webhook Delivery'));
        $block = $page->getLayout()->getBlock('kramkit.webhooks.delivery');
        if (!$block instanceof DetailBlock) {
            throw new LocalizedException(__('The webhook detail block is unavailable.'));
        }
        $block->setData('delivery', $delivery);
        return $page;
    }
}
