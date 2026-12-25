<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Controller\Adminhtml\Manage;

use KramKit\Webhooks\Controller\Adminhtml\Manage;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;

class Index extends Manage implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_Webhooks::view';

    /**
     * Open the Webhooks dashboard and delivery history.
     *
     * @return Page
     */
    public function execute(): Page
    {
        return $this->createPage(__('KramKit Webhooks'));
    }
}
