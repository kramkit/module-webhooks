<?php

declare(strict_types=1);

namespace KramKit\Webhooks\Controller\Adminhtml\Manage;

use KramKit\Webhooks\Controller\Adminhtml\Manage;
use KramKit\Webhooks\Model\Audit;
use KramKit\Webhooks\Model\Management;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\View\Result\Page;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Exception\LocalizedException;

class Profiles extends Manage implements HttpGetActionInterface, HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'KramKit_Webhooks::manage';

    /**
     * Initialize the profile action with access to audit entries and saved revisions.
     *
     * @param Context $context
     * @param Management $management
     * @param Audit $audit
     */
    public function __construct(Context $context, Management $management, private readonly Audit $audit)
    {
        parent::__construct($context, $management);
    }

    /**
     * List profile revisions, export a JSON profile, or restore a confirmed revision.
     *
     * @return Page|Raw|Redirect
     */
    public function execute()
    {
        $post = $this->postData();
        if ($this->isSubmission()) {
            $id = $this->readId($post['endpoint_id'] ?? null);
            $revision = $this->readId($post['source_revision'] ?? null);
            try {
                if (!$id || $revision === null) {
                    throw new LocalizedException(__('Choose an endpoint and revision.'));
                }
                if (($post['operation'] ?? '') === 'export') {
                    $data = $this->audit->export($id, $revision);
                    $filename = 'webhook-' . $id . '-' . $revision . '.json';
                    $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
                    /** @var Raw $result */
                    $result = $this->resultFactory->create(ResultFactory::TYPE_RAW);
                    return $result
                        ->setHeader('Content-Type', 'application/json', true)
                        ->setHeader('Cache-Control', 'no-store', true)
                        ->setHeader('Content-Disposition', 'attachment; filename="' . $filename . '"', true)
                        ->setContents($json);
                }
                if (($post['operation'] ?? '') !== 'restore' || ($post['confirm'] ?? '') !== '1') {
                    throw new LocalizedException(__('Confirm the change before restoring a configuration.'));
                }
                $this->management->restore($id, $revision, $this->readId($post['revision'] ?? null) ?? 0);
                $this->messageManager->addSuccessMessage(
                    __('The restored endpoint is paused. Review it before enabling delivery.')
                );
            } catch (LocalizedException $error) {
                $this->messageManager->addErrorMessage($error->getMessage());
            } catch (\Throwable) {
                $this->messageManager->addErrorMessage(__('The profile operation could not be completed.'));
            }
            return $this->resultRedirectFactory->create()->setPath('*/*/profiles', ['endpoint_id' => $id]);
        }
        $id = $this->readId($this->getRequest()->getParam('endpoint_id')) ?? 0;
        $page = $this->createPage(__('Webhook Profiles and Audit'));
        $this->populate($page, 'profiles', [
            'endpoints' => $this->management->endpoints(), 'selected' => $id, 'entries' => $this->audit->recent($id),
            'versions' => $id ? $this->audit->versions($id) : [],
        ]);
        return $page;
    }
}
