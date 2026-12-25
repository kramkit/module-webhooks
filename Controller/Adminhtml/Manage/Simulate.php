<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Controller\Adminhtml\Manage;

use KramKit\Webhooks\Controller\Adminhtml\Manage;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;

class Simulate extends Manage implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_Webhooks::manage';

    /**
     * Open the event simulator so administrators can preview endpoint routing.
     *
     * @return Page
     */
    public function execute(): Page
    {
        return $this->createPage(__('Webhook Event Simulator'));
    }
}
